<?php

namespace App\Services\Pagos;

use App\Models\OrdenPago;
use App\Models\Persona;
use App\Models\Seguro;
use App\Models\Suscripcion;
use App\Models\TokenPago;
use App\Models\TransaccionPago;
use App\Services\Pagos\PlacetoPay\PlacetoPayClient;
use App\Services\Pagos\PlacetoPay\PlacetoPayException;
use App\Services\Pagos\PlacetoPay\RespuestaPasarela;
use App\Services\Ventas\VentaPlanService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Lleva una orden de pago a su estado final. Es el único camino por el que
 * una orden se aprueba, sin importar quién lo dispare: el webhook, la página
 * de resultado o la sonda (cron).
 *
 * Principios:
 *  - Nunca confía en lo que diga el navegador ni el cuerpo del webhook:
 *    siempre consulta la sesión en la pasarela.
 *  - Idempotente: llamarlo varias veces, incluso al mismo tiempo, produce un
 *    solo plan / una sola suscripción.
 */
class ProcesadorPagos
{
    /** @var PlacetoPayClient */
    private $pasarela;

    /** @var RegistroTransacciones */
    private $transacciones;

    /** @var VentaPlanService */
    private $ventas;

    /** @var SuscripcionService */
    private $suscripciones;

    /** @var ClienteWebService */
    private $clientes;

    /** @var ElegibilidadService */
    private $elegibilidad;

    /** @var NotificadorPagos */
    private $notificador;

    public function __construct(
        PlacetoPayClient $pasarela,
        RegistroTransacciones $transacciones,
        VentaPlanService $ventas,
        SuscripcionService $suscripciones,
        ClienteWebService $clientes,
        ElegibilidadService $elegibilidad,
        NotificadorPagos $notificador
    ) {
        $this->pasarela = $pasarela;
        $this->transacciones = $transacciones;
        $this->ventas = $ventas;
        $this->suscripciones = $suscripciones;
        $this->clientes = $clientes;
        $this->elegibilidad = $elegibilidad;
        $this->notificador = $notificador;
    }

    /**
     * Consulta la pasarela y avanza la orden. Devuelve la orden actualizada.
     */
    public function resolverOrden(OrdenPago $orden): OrdenPago
    {
        if ($orden->esFinal()) {
            return $orden;
        }

        $candado = Cache::lock('pagos:orden:'.$orden->id, 120);

        if (! $candado->get()) {
            // Otro proceso (webhook / sonda / otra pestaña) ya la está resolviendo.
            return $orden->fresh();
        }

        try {
            $orden = OrdenPago::with('plan.tarifas', 'persona', 'token')->find($orden->id);

            if (! $orden || $orden->esFinal()) {
                return $orden;
            }

            if (! $orden->request_id) {
                return $this->expirarSiCorresponde($orden);
            }

            // Tokenización ya aprobada: lo pendiente es el primer cobro.
            if ($orden->esSuscripcion() && $orden->token_id) {
                return $this->continuarPrimerCobro($orden);
            }

            try {
                $respuesta = $this->pasarela->consultarSesion((int) $orden->request_id);
            } catch (PlacetoPayException $e) {
                $orden->forceFill(['ultima_consulta_at' => Carbon::now()])->save();

                return $orden;
            }

            $orden->forceFill([
                'ultima_consulta_at' => Carbon::now(),
                'estado_pasarela' => $respuesta->estado(),
            ])->save();

            $sesion = TransaccionPago::where('orden_id', $orden->id)
                ->whereIn('operacion', [TransaccionPago::OP_SESION_PAGO, TransaccionPago::OP_SESION_TOKEN])
                ->orderByDesc('id')
                ->first();

            // La sesión consultada debe ser la de esta orden: misma referencia.
            if ($sesion && ! $this->transacciones->referenciaCoincide($sesion, $respuesta, 'orden', (int) $orden->id)) {
                return $orden;
            }

            if ($sesion) {
                $this->transacciones->aplicarRespuesta($sesion, $respuesta);
            }

            if ($respuesta->estaRechazada()) {
                return $this->rechazar($orden, $respuesta->mensaje() ?: 'El pago no fue aprobado.');
            }

            if (! $respuesta->estaAprobada()) {
                return $this->marcarEnEspera($orden, $respuesta);
            }

            return $orden->esSuscripcion()
                ? $this->tokenizacionAprobada($orden, $respuesta)
                : $this->pagoUnicoAprobado($orden, $respuesta, $sesion);
        } finally {
            $candado->release();
        }
    }

    /* =====================================================================
     | Pago único
     | ================================================================== */

    private function pagoUnicoAprobado(OrdenPago $orden, RespuestaPasarela $respuesta, ?TransaccionPago $sesion): OrdenPago
    {
        // Integridad: lo aprobado debe cubrir lo que calculó el servidor.
        if ($respuesta->totalAprobado() + 0.5 < $orden->monto_total) {
            return $this->incidencia($orden, 'El valor aprobado ('.$respuesta->totalAprobado().') no coincide con el de la orden ('.$orden->monto_total.').', $sesion);
        }

        $bloqueo = $this->bloqueoAlAprobar($orden);

        if ($bloqueo) {
            return $this->incidencia($orden, 'Pago aprobado pero '.$bloqueo, $sesion, true);
        }

        $plan = $orden->plan;
        $personaCreada = false;
        $perPlan = null;

        DB::transaction(function () use ($orden, $plan, $sesion, &$personaCreada, &$perPlan) {
            [$persona, $personaCreada] = $this->clientes->asegurarPersona($orden);

            $perPlan = $this->ventas->venderPagoUnico($persona, $plan, (int) $orden->sede_id, $orden->fecha_inicio->toDateString(), 1, [
                'total_plan' => $orden->monto_plan,
                'observacion' => 'Compra web - pago único',
                'origen' => 'web',
                'orden_id' => $orden->id,
            ]);

            if ($orden->incluye_seguro && $orden->monto_seguro > 0) {
                Seguro::create([
                    'persona_id' => $persona->id,
                    'orden_id' => $orden->id,
                    'valor' => $orden->monto_seguro,
                    'vigente_desde' => $orden->fecha_inicio->toDateString(),
                    'vigente_hasta' => $orden->fecha_inicio->copy()->addMonthsNoOverflow(max(1, (int) $orden->condicion('seguro_vigencia_meses', $plan->seguro_vigencia_meses)))->toDateString(),
                    'estado' => 'vigente',
                ]);
            }

            if ($sesion) {
                $sesion->forceFill(['persona_id' => $persona->id, 'per_plan_id' => $perPlan->id])->save();
            }

            $orden->forceFill([
                'estado' => OrdenPago::ESTADO_APROBADA,
                'persona_id' => $persona->id,
                'per_plan_id' => $perPlan->id,
                'mensaje' => 'Pago aprobado',
                'resuelta_at' => Carbon::now(),
                'datos_cliente' => null, // ya viven en `personas`
            ])->save();
        });

        AuditoriaPagos::registrar('orden', $orden->id, 'aprobada', OrdenPago::ESTADO_PENDIENTE, OrdenPago::ESTADO_APROBADA, [
            'per_plan_id' => $perPlan->id, 'monto' => $orden->monto_total, 'autorizacion' => $sesion ? $sesion->autorizacion : null,
        ]);

        $this->despuesDeAprobar($orden, $perPlan, $personaCreada, [
            'lineas_extra' => $orden->monto_seguro > 0 ? [['descripcion' => 'Seguro', 'valor' => $orden->monto_seguro]] : [],
            'valor_unitario' => $orden->monto_plan,
        ]);

        return $orden;
    }

    /* =====================================================================
     | Débito automático
     | ================================================================== */

    /** La tarjeta quedó inscrita: se guarda el token cifrado y se cobra el mes 1. */
    private function tokenizacionAprobada(OrdenPago $orden, RespuestaPasarela $respuesta): OrdenPago
    {
        $instrumento = $respuesta->instrumento();

        if (! $instrumento) {
            // Aprobada pero todavía sin token visible: se reintenta en la próxima consulta.
            return $this->marcarEnEspera($orden, $respuesta);
        }

        $token = TokenPago::create([
            'pasarela_id' => $this->transacciones->pasarelaId(),
            'persona_id' => $orden->persona_id,
            'token' => $instrumento['token'],
            'subtoken' => $instrumento['subtoken'],
            'token_hash' => hash('sha256', $instrumento['token']),
            'franquicia' => $instrumento['franquicia'],
            'franquicia_nombre' => $instrumento['franquicia_nombre'],
            'banco' => $instrumento['banco'],
            'ultimos_digitos' => $instrumento['ultimos_digitos'],
            'valido_hasta' => $this->fechaValida($instrumento['valido_hasta']),
            'estado' => TokenPago::ESTADO_ACTIVO,
        ]);

        $anterior = $orden->estado;
        $orden->forceFill(['token_id' => $token->id, 'estado' => OrdenPago::ESTADO_PROCESANDO])->save();
        $orden->setRelation('token', $token);

        AuditoriaPagos::registrar('token', $token->id, 'creado', null, TokenPago::ESTADO_ACTIVO, [
            'orden_id' => $orden->id, 'franquicia' => $token->franquicia, 'ultimos_digitos' => $token->ultimos_digitos,
        ]);
        AuditoriaPagos::registrar('orden', $orden->id, 'tarjeta_inscrita', $anterior, OrdenPago::ESTADO_PROCESANDO);

        return $this->continuarPrimerCobro($orden);
    }

    /**
     * Primer cobro de la suscripción (mes 1) con el token recién creado.
     * Reentrante: si ya se envió, consulta o reenvía la misma referencia.
     */
    private function continuarPrimerCobro(OrdenPago $orden): OrdenPago
    {
        $token = $orden->token;

        if (! $token || ! $token->estaActivo()) {
            return $this->rechazar($orden, 'El medio de pago inscrito ya no está disponible.');
        }

        // Si el cobro ya se envió se conserva SU referencia (reenviar con
        // otra sería un cargo nuevo). Si no, la de la orden + "C1", sin
        // separadores: la pasarela exige una referencia alfanumérica.
        $previa = TransaccionPago::where('orden_id', $orden->id)
            ->where('operacion', TransaccionPago::OP_COLLECT)
            ->orderBy('id')
            ->first();

        $referencia = $previa ? $previa->referencia : preg_replace('/[^A-Za-z0-9]/', '', (string) $orden->referencia).'C1';

        // Mismo indicador MIT/CIT en el envío y en cualquier reenvío.
        $iniciador = $previa && isset($previa->request_data['initiatorIndicator'])
            ? $previa->request_data['initiatorIndicator']
            : $this->pasarela->indicador('primer_cobro');

        $transaccion = $this->transacciones->abrir($referencia, [
            'operacion' => TransaccionPago::OP_COLLECT,
            'orden_id' => $orden->id,
            'persona_id' => $orden->persona_id,
            'token_id' => $token->id,
            'monto' => $orden->monto_plan,
            'ip_address' => $orden->ip,
            'request_data' => array_filter([
                'reference' => $referencia, 'total' => $orden->monto_plan, 'concepto' => 'mensualidad 1',
                'initiatorIndicator' => $iniciador,
            ], function ($valor) {
                return $valor !== null;
            }),
        ]);

        // La pasarela devolvió antes una referencia distinta: no se reenvía
        // ni se consulta más hasta la revisión manual (ya se avisó).
        if ($transaccion->razon === RegistroTransacciones::RAZON_REFERENCIA) {
            return $orden;
        }

        try {
            if ($transaccion->estado === TransaccionPago::ESTADO_PENDIENTE && $transaccion->request_id) {
                $respuesta = $this->pasarela->consultarSesion((int) $transaccion->request_id);
            } elseif (in_array($transaccion->estado, [TransaccionPago::ESTADO_APROBADO, TransaccionPago::ESTADO_RECHAZADO], true)) {
                $respuesta = null;
            } else {
                $respuesta = $this->pasarela->cobrarConToken([
                    'token' => $token->token,
                    'referencia' => $referencia,
                    'descripcion' => 'VitalFut - '.$orden->plan->nombre_plan.' - mes 1',
                    'total' => $orden->monto_plan,
                    'pagador' => Pagador::desdeOrden($orden),
                    'ip' => $orden->ip,
                    'user_agent' => $orden->user_agent,
                    'iniciador' => $iniciador,
                ]);
            }
        } catch (PlacetoPayException $e) {
            // Resultado desconocido: se reintenta con la misma referencia.
            $this->transacciones->marcarSinRespuesta($transaccion, $e->getMessage());
            $orden->forceFill(['ultima_consulta_at' => Carbon::now()])->save();

            return $orden;
        }

        if ($respuesta && ! $this->transacciones->referenciaCoincide($transaccion, $respuesta, 'orden', (int) $orden->id)) {
            $orden->forceFill(['ultima_consulta_at' => Carbon::now()])->save();

            return $orden;
        }

        if ($respuesta) {
            $this->transacciones->aplicarRespuesta($transaccion, $respuesta);
        }

        $orden->forceFill(['ultima_consulta_at' => Carbon::now()])->save();

        if ($transaccion->estado === TransaccionPago::ESTADO_RECHAZADO) {
            $this->suscripciones->invalidarToken($token, 'Primer cobro rechazado');

            return $this->rechazar($orden, 'No pudimos realizar el primer cobro. Motivo: '.rtrim($transaccion->mensaje ?: 'el banco no autorizó el cobro', '.').'. No se hizo ningún cargo y los datos de la tarjeta fueron eliminados; puedes intentarlo de nuevo.');
        }

        if ($transaccion->estado !== TransaccionPago::ESTADO_APROBADO) {
            return $orden; // pendiente en la pasarela
        }

        return $this->primerCobroAprobado($orden, $token, $transaccion);
    }

    private function primerCobroAprobado(OrdenPago $orden, TokenPago $token, TransaccionPago $transaccion): OrdenPago
    {
        $bloqueo = $this->bloqueoAlAprobar($orden);

        if ($bloqueo) {
            $this->suscripciones->invalidarToken($token, 'Orden en conflicto');

            return $this->incidencia($orden, 'Cobro aprobado pero '.$bloqueo, $transaccion, true);
        }

        $personaCreada = false;
        $suscripcion = null;

        DB::transaction(function () use ($orden, $token, $transaccion, &$personaCreada, &$suscripcion) {
            [$persona, $personaCreada] = $this->clientes->asegurarPersona($orden);

            $suscripcion = $this->suscripciones->activar($orden, $persona, $token, $transaccion);
            $perPlan = $suscripcion->perPlanes()->where('estado', 1)->first();

            $orden->forceFill([
                'estado' => OrdenPago::ESTADO_APROBADA,
                'persona_id' => $persona->id,
                'suscripcion_id' => $suscripcion->id,
                'per_plan_id' => $perPlan ? $perPlan->id : null,
                'mensaje' => 'Débito automático activado',
                'resuelta_at' => Carbon::now(),
                'datos_cliente' => null,
            ])->save();
        });

        AuditoriaPagos::registrar('orden', $orden->id, 'aprobada', OrdenPago::ESTADO_PROCESANDO, OrdenPago::ESTADO_APROBADA, [
            'suscripcion_id' => $suscripcion->id, 'monto' => $orden->monto_plan, 'autorizacion' => $transaccion->autorizacion,
        ]);

        $this->despuesDeAprobar($orden, $orden->perPlan, $personaCreada, [
            'concepto' => $orden->plan->nombre_plan.' - mes 1 (débito automático)',
            'valor_unitario' => $orden->monto_plan,
        ]);

        return $orden;
    }

    /* =====================================================================
     | Estados no aprobados
     | ================================================================== */

    private function rechazar(OrdenPago $orden, string $mensaje): OrdenPago
    {
        $anterior = $orden->estado;
        // "procesando" = el cliente ya salió de la pasarela con el pago en
        // validación (típico de PSE) y se le prometió un aviso por correo.
        // El correo se toma ahora: al rechazar se borran los datos del cliente.
        $avisar = $anterior === OrdenPago::ESTADO_PROCESANDO ? $this->destinatario($orden) : null;
        $expirada = $orden->expira_en && $orden->expira_en->isPast() && ! $orden->token_id
            && ! TransaccionPago::where('orden_id', $orden->id)->whereNotNull('internal_reference')->exists();

        $orden->forceFill([
            'estado' => $expirada ? OrdenPago::ESTADO_EXPIRADA : OrdenPago::ESTADO_RECHAZADA,
            'mensaje' => mb_substr($mensaje, 0, 255),
            'resuelta_at' => Carbon::now(),
            'datos_cliente' => null, // no se conservan datos de quien no compró
        ])->save();

        AuditoriaPagos::registrar('orden', $orden->id, $orden->estado, $anterior, $orden->estado, ['mensaje' => $mensaje]);

        if ($avisar) {
            $this->notificador->avisarCorreo($avisar['correo'], $avisar['nombre'], 'Tu pago VitalFut no fue aprobado', ($avisar['nombre'] ?: 'Hola')
                .', tu pago con referencia '.$orden->referencia.' por '.NotificadorPagos::pesos($orden->monto_total).' '.$orden->moneda
                .' NO fue aprobado. '.rtrim($mensaje, '.').'. Si tu banco hizo algún descuento, lo reintegra de forma automática. '
                .'Puedes intentarlo de nuevo en '.config('pagos.front_url').'/planes.', $orden->documento);
        }

        return $orden;
    }

    /** Nombre y correo de quien compra: la persona si ya existe, o los datos de la orden. */
    private function destinatario(OrdenPago $orden): ?array
    {
        $persona = $orden->persona_id ? $orden->persona : null;
        $datos = (array) $orden->datos_cliente;
        $correo = $persona ? $persona->correo : ($datos['correo'] ?? null);

        if (! is_string($correo) || ! filter_var($correo, FILTER_VALIDATE_EMAIL)) {
            return null;
        }

        return ['correo' => $correo, 'nombre' => trim((string) ($persona ? $persona->nombres : ($datos['nombres'] ?? '')))];
    }

    /** La pasarela aún no da un estado final. */
    private function marcarEnEspera(OrdenPago $orden, RespuestaPasarela $respuesta): OrdenPago
    {
        // Con una transacción ya iniciada (p. ej. banco validando) la orden
        // pasa a "procesando" y bloquea nuevos intentos hasta resolverse.
        if ($orden->estado === OrdenPago::ESTADO_PENDIENTE && $respuesta->pagoPrincipal() !== null) {
            $orden->forceFill(['estado' => OrdenPago::ESTADO_PROCESANDO, 'mensaje' => 'Pago en validación'])->save();
            AuditoriaPagos::registrar('orden', $orden->id, 'en_validacion', OrdenPago::ESTADO_PENDIENTE, OrdenPago::ESTADO_PROCESANDO);
        }

        return $orden;
    }

    /** Orden creada cuya sesión nunca se abrió. */
    private function expirarSiCorresponde(OrdenPago $orden): OrdenPago
    {
        if ($orden->created_at && $orden->created_at->lt(Carbon::now()->subMinutes(30))) {
            $anterior = $orden->estado;
            $orden->forceFill(['estado' => OrdenPago::ESTADO_EXPIRADA, 'resuelta_at' => Carbon::now(), 'datos_cliente' => null])->save();
            AuditoriaPagos::registrar('orden', $orden->id, 'expirada', $anterior, OrdenPago::ESTADO_EXPIRADA);
        }

        return $orden;
    }

    /**
     * Dinero recibido que no se pudo convertir en un plan. Se intenta el
     * reverso automático y se avisa a administración.
     */
    private function incidencia(OrdenPago $orden, string $mensaje, ?TransaccionPago $transaccion, bool $reversar = true): OrdenPago
    {
        $reversado = false;

        if ($reversar && $transaccion && $transaccion->internal_reference) {
            $reverso = $this->transacciones->abrir('REV-'.$transaccion->id, [
                'operacion' => TransaccionPago::OP_REVERSE,
                'orden_id' => $orden->id,
                'persona_id' => $orden->persona_id,
                'monto' => $transaccion->monto,
                'request_data' => ['internalReference' => $transaccion->internal_reference],
            ]);

            try {
                $respuesta = $this->pasarela->reversar((int) $transaccion->internal_reference);
                $this->transacciones->aplicarRespuesta($reverso, $respuesta);
                $reversado = $reverso->estado === TransaccionPago::ESTADO_APROBADO;

                if ($reversado) {
                    $transaccion->forceFill(['estado' => TransaccionPago::ESTADO_REEMBOLSADO])->save();
                }
            } catch (PlacetoPayException $e) {
                $this->transacciones->marcarSinRespuesta($reverso, $e->getMessage());
            }
        }

        $anterior = $orden->estado;
        $orden->forceFill([
            'estado' => OrdenPago::ESTADO_ERROR,
            'mensaje' => mb_substr($mensaje.($reversado ? ' El cobro fue reversado.' : ' Requiere revisión manual.'), 0, 255),
            'resuelta_at' => Carbon::now(),
        ])->save();

        AuditoriaPagos::registrar('orden', $orden->id, 'incidencia', $anterior, OrdenPago::ESTADO_ERROR, [
            'mensaje' => $mensaje, 'reversado' => $reversado,
        ]);

        $this->notificador->avisarAdmin('Incidencia en pago web VitalFut', 'Orden '.$orden->referencia.' (documento '.$orden->documento.'): '.$mensaje
            .($reversado ? ' El cobro fue reversado automáticamente.' : ' NO se pudo reversar automáticamente: revisar en la consola de la pasarela.'));

        return $orden;
    }

    /* =====================================================================
     | Utilidades
     | ================================================================== */

    /**
     * Entre la creación de la orden y la aprobación pudo asignarse un plan
     * por el panel. Devuelve el motivo si ya no se puede activar.
     */
    private function bloqueoAlAprobar(OrdenPago $orden): ?string
    {
        $persona = $orden->persona_id
            ? Persona::find($orden->persona_id)
            : Persona::where('documento', $orden->documento)->first();

        if (! $persona) {
            return null;
        }

        $bloqueo = $this->elegibilidad->bloqueoPorPersona($persona->id);

        return $bloqueo ? 'el cliente ya tenía un plan vigente ('.$bloqueo['codigo'].').' : null;
    }

    /** Factura, correo y acceso al panel: nunca deben revertir el pago. */
    private function despuesDeAprobar(OrdenPago $orden, $perPlan, bool $personaCreada, array $opcionesFactura): void
    {
        if ($perPlan) {
            try {
                $this->ventas->emitirFactura($perPlan, array_filter($opcionesFactura));
            } catch (\Throwable $e) {
                Log::channel('pagos')->error('Pago aprobado sin factura', ['orden_id' => $orden->id, 'error' => $e->getMessage()]);
            }
        }

        if ($personaCreada && $orden->persona_id) {
            $persona = Persona::find($orden->persona_id);

            if ($persona) {
                $this->clientes->enviarAccesoPanel($persona);
            }
        }
    }

    private function fechaValida(?string $fecha): ?string
    {
        if (! $fecha) {
            return null;
        }

        try {
            return Carbon::parse($fecha)->toDateString();
        } catch (\Throwable $e) {
            return null;
        }
    }
}
