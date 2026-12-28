<?php

namespace App\Services\Pagos;

use App\Models\OrdenPago;
use App\Models\Persona;
use App\Models\Plan;
use App\Models\Seguro;
use App\Models\TransaccionPago;
use App\Services\Pagos\PlacetoPay\PlacetoPayClient;
use App\Services\Pagos\PlacetoPay\PlacetoPayException;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Inicio de una compra web: valida, calcula TODOS los valores en el servidor
 * a partir del plan, crea la orden y abre la sesión en la pasarela.
 *
 * Nada de lo que envía el navegador se usa como precio, fecha de fin ni URL
 * de retorno.
 */
class CheckoutService
{
    /** @var PlacetoPayClient */
    private $pasarela;

    /** @var RegistroTransacciones */
    private $transacciones;

    /** @var ElegibilidadService */
    private $elegibilidad;

    public function __construct(PlacetoPayClient $pasarela, RegistroTransacciones $transacciones, ElegibilidadService $elegibilidad)
    {
        $this->pasarela = $pasarela;
        $this->transacciones = $transacciones;
        $this->elegibilidad = $elegibilidad;
    }

    /**
     * Datos mínimos para el primer paso del checkout. Nunca devuelve datos
     * personales completos: el endpoint es alcanzable por cualquiera.
     */
    public function clientePorDocumento(string $documento): array
    {
        $persona = Persona::where('documento', $documento)->first();
        $bloqueo = $this->elegibilidad->bloqueoPorDocumento($documento);

        return [
            'existe' => (bool) $persona,
            'nombre' => $persona ? Redactor::enmascararNombre($persona->nombres, $persona->apellidos) : null,
            'correo' => $persona ? Redactor::enmascararCorreo($persona->correo) : null,
            'telefono' => $persona ? Redactor::enmascararTelefono($persona->telefono) : null,
            'puede_comprar' => $bloqueo === null,
            'motivo_bloqueo' => $bloqueo ? $bloqueo['codigo'] : null,
            'mensaje_bloqueo' => $bloqueo ? $bloqueo['mensaje'] : null,
            // Pago en curso: qué transacción es y a dónde acudir.
            'pago_pendiente' => $bloqueo['pago_pendiente'] ?? null,
            'contacto' => isset($bloqueo['pago_pendiente']) ? ComercioPresenter::contacto() : null,
        ];
    }

    /**
     * Planes que hoy se pueden comprar por la web.
     */
    public function planComprable(int $planId): ?Plan
    {
        return Plan::with('tarifas', 'sede', 'ciudad')
            ->where('id', $planId)
            ->where('status', 1)
            ->where('visible_web', 1)
            ->whereIn('tipo_plan', (array) config('pagos.tipos_web', []))
            ->first();
    }

    /**
     * Crea la orden y la sesión de pago.
     *
     * $datos: validados por CrearOrdenRequest.
     * $contexto: ip, user_agent, idempotency_key.
     *
     * @throws CheckoutException
     */
    public function crearOrden(array $datos, array $contexto): OrdenPago
    {
        $documento = (string) $datos['documento'];
        $llave = $contexto['idempotency_key'] ?? null;

        // Un solo checkout a la vez por documento: evita dos órdenes
        // simultáneas (doble clic, dos pestañas).
        $candado = Cache::lock('pagos:checkout:'.$documento, 30);

        if (! $candado->get()) {
            throw new CheckoutException('Ya estamos procesando una solicitud para este documento. Intenta de nuevo en unos segundos.', 409, ElegibilidadService::PAGO_PENDIENTE);
        }

        try {
            if ($llave) {
                $existente = OrdenPago::where('idempotency_key', $llave)->first();

                if ($existente) {
                    return $this->reutilizar($existente, $documento, (int) $datos['plan_id']);
                }
            }

            $plan = $this->planComprable((int) $datos['plan_id']);

            if (! $plan) {
                throw new CheckoutException('El plan seleccionado no está disponible para compra en línea.', 422, 'plan_no_disponible');
            }

            $bloqueo = $this->elegibilidad->bloqueoPorDocumento($documento);

            if ($bloqueo) {
                throw new CheckoutException($bloqueo['mensaje'], 409, $bloqueo['codigo'], [], isset($bloqueo['pago_pendiente']) ? [
                    'pago_pendiente' => $bloqueo['pago_pendiente'],
                    'contacto' => ComercioPresenter::contacto(),
                ] : []);
            }

            $persona = Persona::where('documento', $documento)->first();
            $cliente = $persona ? null : $this->datosClienteNuevo($datos);
            $esSuscripcion = $plan->esSuscripcion();

            $this->exigirConsentimientos($datos, $esSuscripcion);

            // Indicador MIT/CIT de la sesión. Se resuelve antes de crear la
            // orden: un valor mal configurado no debe dejar una orden a medias.
            $iniciador = $this->pasarela->indicador($esSuscripcion ? 'sesion_suscripcion' : 'sesion_pago');

            $incluyeSeguro = $this->incluyeSeguro($plan, $persona, ! empty($datos['incluir_seguro']));
            $montoPlan = $esSuscripcion ? $plan->valorMes(1) : (int) round($plan->precio_final);
            // En débito automático el seguro se cobra aparte con el token
            // (plan.seguro_dias_cobro); en pago único va en el pago inicial.
            $montoSeguro = (! $esSuscripcion && $incluyeSeguro) ? (int) $plan->seguro_valor : 0;

            if ($montoPlan <= 0) {
                throw new CheckoutException('El plan no tiene un valor de cobro configurado.', 422, 'plan_no_disponible');
            }

            $ahora = Carbon::now();

            $orden = DB::transaction(function () use ($datos, $contexto, $plan, $persona, $cliente, $esSuscripcion, $incluyeSeguro, $montoPlan, $montoSeguro, $documento, $llave, $ahora) {
                $orden = OrdenPago::create([
                    'uuid' => (string) Str::uuid(),
                    'pasarela_id' => $this->transacciones->pasarelaId(),
                    'plan_id' => $plan->id,
                    'sede_id' => $plan->sede_id,
                    'persona_id' => $persona ? $persona->id : null,
                    'tipo' => $esSuscripcion ? OrdenPago::TIPO_SUSCRIPCION : OrdenPago::TIPO_PAGO_UNICO,
                    'tipo_doc' => $persona ? $persona->tipo_doc : $datos['tipo_doc'],
                    'documento' => $documento,
                    'datos_cliente' => $cliente,
                    'cliente_existia' => (bool) $persona,
                    'fecha_inicio' => $esSuscripcion ? null : ($datos['fecha_inicio'] ?? $ahora->toDateString()),
                    'monto_plan' => $montoPlan,
                    'monto_seguro' => $montoSeguro,
                    'monto_total' => $montoPlan + $montoSeguro,
                    'incluye_seguro' => $incluyeSeguro,
                    'moneda' => config('placetopay.moneda', 'COP'),
                    // Foto de lo que el cliente vio al comprar: si el plan se edita
                    // con la orden abierta, el débito se activa con estas condiciones.
                    'condiciones' => [
                        'tarifas' => [
                            'tramos' => $plan->tarifasNormalizadas(),
                            'valor_base' => (int) round($plan->precio_final),
                        ],
                        'duracion_meses' => $plan->duracion_meses,
                        'permanencia_meses' => (int) $plan->permanencia_meses,
                        'preaviso_cancelacion_dias' => (int) $plan->preaviso_cancelacion_dias,
                        'multa_cancelacion_valor' => (int) $plan->multa_cancelacion_valor,
                        'seguro_valor' => $incluyeSeguro ? (int) $plan->seguro_valor : 0,
                        'seguro_dias_cobro' => (int) $plan->seguro_dias_cobro,
                        'seguro_vigencia_meses' => (int) $plan->seguro_vigencia_meses,
                    ],
                    'estado' => OrdenPago::ESTADO_CREADA,
                    'idempotency_key' => $llave,
                    'acepta_terminos_at' => $ahora,
                    'acepta_datos_at' => $ahora,
                    'acepta_debito_at' => $esSuscripcion ? $ahora : null,
                    'version_textos' => config('pagos.version_textos_legales'),
                    'ip' => $contexto['ip'] ?? null,
                    'user_agent' => isset($contexto['user_agent']) ? mb_substr((string) $contexto['user_agent'], 0, 255) : null,
                ]);

                $orden->referencia = self::referenciaOrden((int) $orden->id);
                $orden->save();

                return $orden;
            });

            AuditoriaPagos::registrar('orden', $orden->id, 'creada', null, OrdenPago::ESTADO_CREADA, [
                'plan_id' => $plan->id, 'tipo' => $orden->tipo, 'monto_total' => $orden->monto_total,
                'incluye_seguro' => $incluyeSeguro, 'cliente_existia' => (bool) $persona,
            ]);

            return $this->abrirSesion($orden, $plan, $iniciador);
        } finally {
            $candado->release();
        }
    }

    /**
     * Referencia de la orden: "VFO" + id + 4 letras. Solo letras y números
     * (la certificación exige una referencia alfanumérica de máximo 32). El
     * sufijo no lleva dígitos para que el id se distinga sin separador y la
     * referencia del primer cobro ("...C1") nunca coincida con la de otra
     * orden.
     */
    public static function referenciaOrden(int $ordenId): string
    {
        $letras = 'ABCDEFGHJKLMNPQRSTUVWXYZ';
        $sufijo = '';

        for ($i = 0; $i < 4; $i++) {
            $sufijo .= $letras[random_int(0, strlen($letras) - 1)];
        }

        return 'VFO'.$ordenId.$sufijo;
    }

    /** Abre la sesión en la pasarela y deja la orden lista para redirigir. */
    private function abrirSesion(OrdenPago $orden, Plan $plan, ?string $iniciador = null): OrdenPago
    {
        $expira = Carbon::now()->addMinutes((int) config('placetopay.expiracion_minutos', 20));
        $retorno = $this->urlResultado($orden);

        $peticion = [
            'referencia' => $orden->referencia,
            'descripcion' => $orden->esSuscripcion()
                ? $this->descripcionDebito($orden, $plan)
                : 'VitalFut - '.$plan->nombre_plan,
            'total' => $orden->monto_total,
            'pagador' => Pagador::desdeOrden($orden),
            'return_url' => $retorno,
            'cancel_url' => $retorno,
            'ip' => $orden->ip,
            'user_agent' => $orden->user_agent ?: 'Desconocido',
            'expira' => $expira,
            'iniciador' => $iniciador,
        ];

        $transaccion = $this->transacciones->abrir($orden->referencia, [
            'operacion' => $orden->esSuscripcion() ? TransaccionPago::OP_SESION_TOKEN : TransaccionPago::OP_SESION_PAGO,
            'orden_id' => $orden->id,
            'persona_id' => $orden->persona_id,
            'monto' => $orden->esSuscripcion() ? 0 : $orden->monto_total,
            'ip_address' => $orden->ip,
            'request_data' => array_filter([
                'reference' => $orden->referencia, 'total' => $orden->monto_total, 'tipo' => $orden->tipo,
                // Evidencia del indicador enviado (certificación).
                'initiatorIndicator' => $iniciador,
            ], function ($valor) {
                return $valor !== null;
            }),
        ]);

        try {
            $respuesta = $orden->esSuscripcion()
                ? $this->pasarela->crearSesionSuscripcion($peticion)
                : $this->pasarela->crearSesionPago($peticion);
        } catch (PlacetoPayException $e) {
            $this->transacciones->marcarSinRespuesta($transaccion, $e->getMessage());
            $this->fallar($orden, 'No fue posible conectar con la pasarela de pagos.');

            throw new CheckoutException('En este momento no podemos iniciar el pago. Intenta de nuevo en unos minutos.', 503, 'pasarela_no_disponible');
        }

        if (! $respuesta->esOk() || ! $respuesta->requestId() || ! $this->pasarela->processUrlPermitida($respuesta->processUrl())) {
            $this->transacciones->aplicarRespuesta($transaccion, $respuesta);
            $transaccion->forceFill(['estado' => TransaccionPago::ESTADO_ERROR])->save();
            $this->fallar($orden, 'La pasarela no aceptó la solicitud: '.$respuesta->mensaje());

            throw new CheckoutException('En este momento no podemos iniciar el pago. Intenta de nuevo en unos minutos.', 503, 'pasarela_no_disponible');
        }

        $transaccion->forceFill([
            'request_id' => $respuesta->requestId(),
            'referencia_externa' => (string) $respuesta->requestId(),
            'estado_pasarela' => 'PENDING',
        ])->save();

        $orden->forceFill([
            'estado' => OrdenPago::ESTADO_PENDIENTE,
            'request_id' => $respuesta->requestId(),
            'process_url' => $respuesta->processUrl(),
            'estado_pasarela' => 'PENDING',
            'expira_en' => $expira,
        ])->save();

        AuditoriaPagos::registrar('orden', $orden->id, 'sesion_creada', OrdenPago::ESTADO_CREADA, OrdenPago::ESTADO_PENDIENTE, [
            'request_id' => $respuesta->requestId(),
        ]);

        return $orden;
    }

    /**
     * Texto que la pasarela muestra al inscribir la tarjeta. En una sesión de
     * tokenización la pasarela no muestra ningún valor, así que aquí se le
     * dice al cliente cuánto se le cobra hoy y cuánto después.
     *
     * Ej.: "VitalFut - Plan premium Vital. Al inscribir tu tarjeta se cobran
     *       $ 75.000 hoy y luego: mes 2 a $ 75.000; desde el mes 3, $ 119.900
     *       cada mes. Seguro: $ 59.000 a los 15 días."
     */
    public function descripcionDebito(OrdenPago $orden, Plan $plan): string
    {
        $tarifas = (array) $orden->condicion('tarifas', []);
        $duracion = $orden->condicion('duracion_meses', $plan->duracion_meses);
        $duracion = $duracion === null ? null : (int) $duracion;

        $segmentos = TarifaCalculator::segmentosDesde(
            (array) ($tarifas['tramos'] ?? []),
            (int) ($tarifas['valor_base'] ?? $orden->monto_plan),
            2,
            $duracion
        );

        $pesos = function ($valor) {
            return '$ '.number_format((int) $valor, 0, ',', '.');
        };

        $texto = 'VitalFut - '.mb_substr($plan->nombre_plan, 0, 60)
            .'. Al inscribir tu tarjeta se cobran '.$pesos($orden->monto_plan).' hoy';

        if (empty($segmentos)) {
            $texto .= ' (único cobro).';
        } elseif (count($segmentos) === 1) {
            $segmento = $segmentos[0];

            if ($segmento['hasta'] === null) {
                $texto .= ' y luego '.$pesos($segmento['valor']).' cada mes.';
            } elseif ($segmento['hasta'] === $segmento['desde']) {
                $texto .= ' y '.$pesos($segmento['valor']).' el mes '.$segmento['desde'].' (último cobro).';
            } else {
                $texto .= ' y luego '.$pesos($segmento['valor']).' cada mes hasta el mes '.$segmento['hasta'].'.';
            }
        } else {
            $partes = array_map(function ($segmento) use ($pesos) {
                if ($segmento['hasta'] === null) {
                    return 'desde el mes '.$segmento['desde'].', '.$pesos($segmento['valor']).' cada mes';
                }

                if ($segmento['hasta'] === $segmento['desde']) {
                    return 'mes '.$segmento['desde'].' a '.$pesos($segmento['valor']);
                }

                return 'meses '.$segmento['desde'].' al '.$segmento['hasta'].' a '.$pesos($segmento['valor']).' cada mes';
            }, $segmentos);

            $texto .= ' y luego: '.implode('; ', $partes).'.';
        }

        if ($orden->incluye_seguro) {
            $valorSeguro = (int) $orden->condicion('seguro_valor', $plan->seguro_valor);
            $dias = (int) $orden->condicion('seguro_dias_cobro', $plan->seguro_dias_cobro);

            if ($valorSeguro > 0) {
                $texto .= ' Seguro: '.$pesos($valorSeguro).($dias > 0 ? ' a los '.$dias.' días.' : ' hoy.');
            }
        }

        // La pasarela admite hasta 250 caracteres.
        return mb_substr($texto, 0, 250);
    }

    /** Misma llave de idempotencia: se devuelve la orden original si aún sirve. */
    private function reutilizar(OrdenPago $orden, string $documento, int $planId): OrdenPago
    {
        if ($orden->documento !== $documento || (int) $orden->plan_id !== $planId) {
            throw new CheckoutException('La llave de idempotencia ya fue usada con otros datos.', 409, 'idempotencia_en_conflicto');
        }

        $vigente = $orden->estado === OrdenPago::ESTADO_PENDIENTE
            && $orden->process_url
            && $orden->expira_en
            && $orden->expira_en->isFuture();

        if (! $vigente) {
            throw new CheckoutException('Esta solicitud de pago ya fue procesada. Inicia una nueva compra.', 409, 'orden_ya_procesada');
        }

        return $orden;
    }

    private function fallar(OrdenPago $orden, string $mensaje): void
    {
        $anterior = $orden->estado;
        $orden->forceFill([
            'estado' => OrdenPago::ESTADO_ERROR,
            'mensaje' => mb_substr($mensaje, 0, 255),
            'resuelta_at' => Carbon::now(),
        ])->save();

        AuditoriaPagos::registrar('orden', $orden->id, 'error_al_crear_sesion', $anterior, OrdenPago::ESTADO_ERROR, ['mensaje' => $mensaje]);
    }

    /** URL de la landing a la que vuelve el pagador. Siempre se arma aquí. */
    public function urlResultado(OrdenPago $orden): string
    {
        return config('pagos.front_url').str_replace('{uuid}', $orden->uuid, (string) config('pagos.ruta_resultado'));
    }

    /** @throws CheckoutException si es cliente nuevo y faltan sus datos */
    private function datosClienteNuevo(array $datos): array
    {
        $cliente = (array) ($datos['cliente'] ?? []);
        $faltantes = [];

        foreach (['nombres', 'apellidos', 'correo', 'telefono', 'fecha_nacimiento'] as $campo) {
            if (! isset($cliente[$campo]) || trim((string) $cliente[$campo]) === '') {
                $faltantes['cliente.'.$campo] = ['Este dato es obligatorio para clientes nuevos.'];
            }
        }

        if (empty($datos['tipo_doc'])) {
            $faltantes['tipo_doc'] = ['El tipo de documento es obligatorio para clientes nuevos.'];
        }

        if (! empty($faltantes)) {
            throw new CheckoutException('Faltan los datos del cliente.', 422, 'datos_cliente_requeridos', $faltantes);
        }

        // No se valida aquí si el correo ya existe: varias personas pueden
        // compartirlo (acudiente con varios hijos) y revelarlo permitiría
        // enumerar correos. Si ya hay un usuario con ese correo, la persona
        // se crea sin usuario nuevo (ver ClienteWebService).
        return [
            'nombres' => trim((string) $cliente['nombres']),
            'apellidos' => trim((string) $cliente['apellidos']),
            'correo' => mb_strtolower(trim((string) $cliente['correo'])),
            'telefono' => preg_replace('/\D+/', '', (string) $cliente['telefono']),
            'fecha_nacimiento' => $cliente['fecha_nacimiento'],
            'direccion' => isset($cliente['direccion']) ? trim((string) $cliente['direccion']) : null,
        ];
    }

    private function exigirConsentimientos(array $datos, bool $esSuscripcion): void
    {
        $errores = [];

        if (empty($datos['acepta_terminos'])) {
            $errores['acepta_terminos'] = ['Debes aceptar los términos y condiciones.'];
        }
        if (empty($datos['acepta_tratamiento_datos'])) {
            $errores['acepta_tratamiento_datos'] = ['Debes autorizar el tratamiento de tus datos personales.'];
        }
        if ($esSuscripcion && empty($datos['acepta_debito_automatico'])) {
            $errores['acepta_debito_automatico'] = ['Debes autorizar el débito automático mensual.'];
        }

        if (! empty($errores)) {
            throw new CheckoutException('Faltan autorizaciones para continuar.', 422, 'consentimientos_requeridos', $errores);
        }
    }

    /** Aplica el modo de seguro del plan; no se cobra si ya hay uno vigente. */
    private function incluyeSeguro(Plan $plan, ?Persona $persona, bool $solicitado): bool
    {
        if (! $plan->tieneSeguro()) {
            return false;
        }

        if ($plan->seguro_modo === Plan::SEGURO_OPCIONAL && ! $solicitado) {
            return false;
        }

        if ($persona && Seguro::where('persona_id', $persona->id)->vigentes()->exists()) {
            return false;
        }

        return true;
    }
}
