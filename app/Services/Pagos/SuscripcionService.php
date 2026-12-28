<?php

namespace App\Services\Pagos;

use App\Models\OrdenPago;
use App\Models\PerPLanes;
use App\Models\Persona;
use App\Models\Seguro;
use App\Models\Suscripcion;
use App\Models\SuscripcionCobro;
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
use Illuminate\Support\Str;

/**
 * Motor del débito automático: alta de la suscripción, cobro de cada ciclo
 * con la tarjeta tokenizada, reintentos, mora, pagos recibidos en sede,
 * descuentos, cancelación y baja del token.
 *
 * Modelo: cada mensualidad pagada cierra el per_plan del periodo anterior
 * y abre uno nuevo (de la fecha de cobro a la siguiente).
 *
 * Rechazos (reglas de la certificación de la pasarela):
 *  - Máximo `pagos.reintentos_max` (3) intentos por cobro, uno cada
 *    `pagos.reintento_intervalo_dias`; el "cobrar ahora" del panel cuenta.
 *  - Al primer rechazo de una mensualidad el plan se suspende (sin pago no
 *    hay servicio) y el débito queda en mora mientras dura el reintento.
 *  - Al agotar los intentos, o al PRIMER rechazo no recuperable (tarjeta
 *    robada, perdida, vencida, bloqueada...: CodigosRechazo::esNoRecuperable),
 *    el cobro queda "fallido" (estado final) y la tarjeta se invalida en la
 *    pasarela: la mensualidad da de baja el débito; el seguro o la multa
 *    dejan el plan hasta el final del periodo ya pagado.
 */
class SuscripcionService
{
    /** @var PlacetoPayClient */
    private $pasarela;

    /** @var RegistroTransacciones */
    private $transacciones;

    /** @var VentaPlanService */
    private $ventas;

    /** @var NotificadorPagos */
    private $notificador;

    /** @var PoliticaCancelacion */
    private $politica;

    public function __construct(
        PlacetoPayClient $pasarela,
        RegistroTransacciones $transacciones,
        VentaPlanService $ventas,
        NotificadorPagos $notificador,
        PoliticaCancelacion $politica
    ) {
        $this->pasarela = $pasarela;
        $this->transacciones = $transacciones;
        $this->ventas = $ventas;
        $this->notificador = $notificador;
        $this->politica = $politica;
    }

    /* =====================================================================
     | Alta
     | ================================================================== */

    /**
     * Crea la suscripción cuando el primer cobro ya fue aprobado.
     * Debe llamarse dentro de una transacción de BD.
     */
    public function activar(OrdenPago $orden, Persona $persona, TokenPago $token, TransaccionPago $transaccion): Suscripcion
    {
        $plan = $orden->plan;
        $hoy = Carbon::today();
        $finPeriodo = $this->sumarMes($hoy, $hoy->day);

        // Condiciones con las que el cliente compró (guardadas en la orden al
        // crearla). El plan actual solo se usa si la orden no las trae.
        $permanenciaMeses = (int) $orden->condicion('permanencia_meses', $plan->permanencia_meses);
        $tarifas = $orden->condicion('tarifas', [
            'tramos' => $plan->tarifasNormalizadas(),
            'valor_base' => (int) round($plan->precio_final),
        ]);

        $suscripcion = Suscripcion::create([
            'uuid' => (string) Str::uuid(),
            'persona_id' => $persona->id,
            'plan_id' => $plan->id,
            'sede_id' => $orden->sede_id,
            'orden_id' => $orden->id,
            'token_id' => $token->id,
            'estado' => Suscripcion::ESTADO_ACTIVA,
            'fecha_inicio' => $hoy->toDateString(),
            'dia_cobro' => $hoy->day,
            'proximo_cobro' => $finPeriodo->toDateString(),
            'ciclo_actual' => 1,
            'duracion_meses' => $orden->condicion('duracion_meses', $plan->duracion_meses),
            'permanencia_hasta' => $permanenciaMeses > 0
                ? $hoy->copy()->addMonthsNoOverflow($permanenciaMeses)->toDateString()
                : null,
            'preaviso_cancelacion_dias' => (int) $orden->condicion('preaviso_cancelacion_dias', $plan->preaviso_cancelacion_dias),
            'multa_cancelacion_valor' => (int) $orden->condicion('multa_cancelacion_valor', $plan->multa_cancelacion_valor),
            // Precios por mes pactados: cambios posteriores al plan no afectan
            // a quien ya contrató.
            'tarifas' => $tarifas,
            'seguro_incluido' => (bool) $orden->incluye_seguro,
            'seguro_valor' => $orden->incluye_seguro ? (int) $orden->condicion('seguro_valor', $plan->seguro_valor) : 0,
            'seguro_dias_cobro' => (int) $orden->condicion('seguro_dias_cobro', $plan->seguro_dias_cobro),
            'seguro_vigencia_meses' => (int) $orden->condicion('seguro_vigencia_meses', $plan->seguro_vigencia_meses),
        ]);

        $perPlan = $this->ventas->registrar([
            'persona_id' => $persona->id,
            'plan_id' => $plan->id,
            'sede_id' => $orden->sede_id,
            'fecha_inicio' => $hoy->toDateString(),
            'fecha_fin' => $finPeriodo->toDateString(),
            'numero_clase' => $plan->numero_clases,
            'cantidad_plan' => 1,
            'total_plan' => $orden->monto_plan,
            'observacion' => 'Débito automático - mes 1',
            'origen' => 'web',
            'suscripcion_id' => $suscripcion->id,
            'orden_id' => $orden->id,
        ]);

        $cobro = SuscripcionCobro::create([
            'suscripcion_id' => $suscripcion->id,
            'concepto' => SuscripcionCobro::CONCEPTO_MENSUALIDAD,
            'numero_ciclo' => 1,
            'periodo_desde' => $hoy->toDateString(),
            'periodo_hasta' => $finPeriodo->toDateString(),
            'monto' => $orden->monto_plan,
            'fecha_programada' => $hoy->toDateString(),
            'estado' => SuscripcionCobro::ESTADO_APROBADO,
            'intentos' => 1,
            'ultimo_intento_at' => Carbon::now(),
            'aprobado_at' => Carbon::now(),
            'per_plan_id' => $perPlan->id,
            'transaccion_id' => $transaccion->id,
        ]);

        $transaccion->forceFill([
            'suscripcion_id' => $suscripcion->id,
            'suscripcion_cobro_id' => $cobro->id,
            'per_plan_id' => $perPlan->id,
            'persona_id' => $persona->id,
        ])->save();

        if ($token->persona_id !== $persona->id) {
            $token->persona_id = $persona->id;
            $token->save();
        }

        if ($suscripcion->seguro_incluido && $suscripcion->seguro_valor > 0) {
            $this->programarSeguro($suscripcion, 1, $hoy->copy()->addDays((int) $suscripcion->seguro_dias_cobro));
        }

        if (! $this->programarSiguienteMensualidad($suscripcion)) {
            $this->cerrarCobros($suscripcion, $finPeriodo);
        }

        AuditoriaPagos::registrar('suscripcion', $suscripcion->id, 'activada', null, Suscripcion::ESTADO_ACTIVA, [
            'orden_id' => $orden->id,
            'per_plan_id' => $perPlan->id,
            'monto' => $orden->monto_plan,
            'proximo_cobro' => optional($suscripcion->proximo_cobro)->toDateString(),
        ]);

        return $suscripcion;
    }

    /* =====================================================================
     | Cobros
     | ================================================================== */

    /** Cobros que deben intentarse en la fecha dada (por defecto hoy). */
    public function cobrosExigibles(?Carbon $fecha = null)
    {
        return SuscripcionCobro::exigibles(($fecha ?: Carbon::today())->toDateString())
            ->orderBy('fecha_programada')
            ->orderBy('id')
            ->get();
    }

    /**
     * Ejecuta un intento de cobro contra la pasarela.
     * Seguro frente a ejecuciones simultáneas y a repeticiones.
     *
     * Solo cobra un cobro "programado" y nunca más allá del máximo de
     * intentos, lo dispare el cron o el panel. $manual (panel) solo se usa
     * para la auditoría: ese intento cuenta igual que uno automático.
     */
    public function procesarCobro(SuscripcionCobro $cobro, bool $manual = false): SuscripcionCobro
    {
        $candado = Cache::lock('pagos:cobro:'.$cobro->id, 180);

        if (! $candado->get()) {
            return $cobro->fresh();
        }

        try {
            $cobro = SuscripcionCobro::with(['suscripcion.token', 'suscripcion.persona', 'suscripcion.plan'])->find($cobro->id);

            if (! $cobro || $cobro->estado !== SuscripcionCobro::ESTADO_PROGRAMADO) {
                return $cobro;
            }

            $anterior = $cobro->estado;
            $suscripcion = $cobro->suscripcion;
            $motivo = $this->motivoNoCobrable($cobro, $suscripcion);

            if ($motivo !== null) {
                $this->cambiarEstadoCobro($cobro, SuscripcionCobro::ESTADO_CANCELADO, $motivo);

                return $cobro;
            }

            // Guarda dura: jamás se envía a la pasarela un intento más allá
            // del máximo (las marcas sancionan los reintentos de más).
            $maximo = (int) config('pagos.reintentos_max', 3);

            if ($cobro->intentos >= $maximo) {
                return $this->cobroFallido($cobro, false, null, 'Se alcanzó el máximo de '.$maximo.' intentos de cobro');
            }

            // Indicador MIT/CIT: se resuelve antes de tocar el cobro (un
            // valor mal configurado no debe consumir un intento).
            $iniciador = $this->pasarela->indicador('cobro_recurrente');

            $intento = $cobro->intentos + 1;
            $referencia = $this->referenciaCobro($cobro, $intento);

            $cobro->forceFill([
                'estado' => SuscripcionCobro::ESTADO_EN_PROCESO,
                'intentos' => $intento,
                'ultimo_intento_at' => Carbon::now(),
            ])->save();

            $transaccion = $this->transacciones->abrir($referencia, [
                'operacion' => TransaccionPago::OP_COLLECT,
                'persona_id' => $suscripcion->persona_id,
                'suscripcion_id' => $suscripcion->id,
                'suscripcion_cobro_id' => $cobro->id,
                'token_id' => $suscripcion->token_id,
                'monto' => $cobro->monto,
                'intento' => $intento,
                'request_data' => array_filter([
                    'reference' => $referencia, 'total' => $cobro->monto, 'concepto' => $cobro->concepto,
                    // Evidencia del indicador enviado (certificación).
                    'initiatorIndicator' => $iniciador,
                ], function ($valor) {
                    return $valor !== null;
                }),
            ]);

            AuditoriaPagos::registrar('cobro', $cobro->id, 'intento_enviado', $anterior, SuscripcionCobro::ESTADO_EN_PROCESO, [
                'intento' => $intento, 'referencia' => $referencia, 'monto' => $cobro->monto,
                'concepto' => $cobro->concepto, 'ciclo' => $cobro->numero_ciclo, 'manual' => $manual,
            ]);

            return $this->enviarCobro($cobro, $transaccion);
        } finally {
            $candado->release();
        }
    }

    /**
     * Cierra un cobro que quedó "en proceso": consulta el resultado si la
     * pasarela lo dejó pendiente, o reenvía la MISMA referencia si nunca
     * hubo respuesta (la pasarela no duplica el cargo).
     */
    public function resolverCobroEnProceso(SuscripcionCobro $cobro): SuscripcionCobro
    {
        $candado = Cache::lock('pagos:cobro:'.$cobro->id, 180);

        if (! $candado->get()) {
            return $cobro->fresh();
        }

        try {
            $cobro = SuscripcionCobro::with(['suscripcion.token', 'suscripcion.persona', 'suscripcion.plan'])->find($cobro->id);

            if (! $cobro || $cobro->estado !== SuscripcionCobro::ESTADO_EN_PROCESO) {
                return $cobro;
            }

            $transaccion = TransaccionPago::where('suscripcion_cobro_id', $cobro->id)
                ->where('operacion', TransaccionPago::OP_COLLECT)
                ->orderByDesc('id')
                ->first();

            if (! $transaccion) {
                // Estado inconsistente (caída antes de registrar la transacción):
                // se devuelve a la cola sin contar el intento.
                $cobro->forceFill(['estado' => SuscripcionCobro::ESTADO_PROGRAMADO, 'intentos' => max(0, $cobro->intentos - 1)])->save();

                return $cobro;
            }

            // La pasarela devolvió una referencia distinta: no se reenvía ni
            // se consulta más hasta la revisión manual (ya se avisó).
            if ($transaccion->razon === RegistroTransacciones::RAZON_REFERENCIA) {
                return $cobro;
            }

            if ($transaccion->estado === TransaccionPago::ESTADO_PENDIENTE && $transaccion->request_id) {
                try {
                    $respuesta = $this->pasarela->consultarSesion((int) $transaccion->request_id);
                } catch (PlacetoPayException $e) {
                    return $cobro;
                }

                return $this->aplicarResultado($cobro, $transaccion, $respuesta);
            }

            return $this->enviarCobro($cobro, $transaccion);
        } finally {
            $candado->release();
        }
    }

    /**
     * Envía el cobro con token y aplica el resultado. En un reenvío (misma
     * transacción) van la misma referencia y el mismo indicador MIT/CIT.
     *
     * No hay navegador del pagador: se informan la IP y el agente con los
     * que el cliente inscribió la tarjeta; el cliente HTTP usa los del
     * servidor si la orden no los tiene.
     */
    private function enviarCobro(SuscripcionCobro $cobro, TransaccionPago $transaccion): SuscripcionCobro
    {
        $suscripcion = $cobro->suscripcion;
        $orden = $suscripcion->orden;
        $guardado = (array) $transaccion->request_data;
        $iniciador = array_key_exists('initiatorIndicator', $guardado)
            ? $guardado['initiatorIndicator']
            : $this->pasarela->indicador('cobro_recurrente');

        try {
            $respuesta = $this->pasarela->cobrarConToken([
                'token' => $suscripcion->token->token,
                'referencia' => $transaccion->referencia,
                'descripcion' => $this->descripcionCobro($cobro),
                'total' => $cobro->monto,
                'pagador' => Pagador::desdePersona($suscripcion->persona),
                'ip' => $orden ? $orden->ip : null,
                'user_agent' => $orden ? $orden->user_agent : null,
                'iniciador' => $iniciador,
            ]);
        } catch (PlacetoPayException $e) {
            // Resultado desconocido: el cargo pudo hacerse. Queda en proceso
            // y la sonda repite la misma referencia.
            $this->transacciones->marcarSinRespuesta($transaccion, $e->getMessage());
            AuditoriaPagos::registrar('cobro', $cobro->id, 'sin_respuesta_pasarela', null, null, ['referencia' => $transaccion->referencia]);

            return $cobro;
        }

        return $this->aplicarResultado($cobro, $transaccion, $respuesta);
    }

    /** Aplica al cobro el resultado devuelto por la pasarela. */
    public function aplicarResultado(SuscripcionCobro $cobro, TransaccionPago $transaccion, RespuestaPasarela $respuesta): SuscripcionCobro
    {
        // El resultado debe ser el de ESTE cobro: misma referencia que se
        // envió y se guardó. Si no, no se aplica y el cobro sigue en proceso.
        if (! $this->transacciones->referenciaCoincide($transaccion, $respuesta, 'cobro', (int) $cobro->id)) {
            return $cobro;
        }

        // La clasificación usa el motivo tal como lo envía la pasarela, antes
        // de que aplicarRespuesta lo traduzca a un texto para el cliente.
        $motivo = $respuesta->motivoCrudo();
        $noRecuperable = $respuesta->estaRechazada() && CodigosRechazo::esNoRecuperable($motivo['razon'], $motivo['mensaje']);

        $this->transacciones->aplicarRespuesta($transaccion, $respuesta);

        if ($transaccion->estado === TransaccionPago::ESTADO_APROBADO) {
            return $this->cobroAprobado($cobro, $transaccion);
        }

        if ($transaccion->estado === TransaccionPago::ESTADO_RECHAZADO) {
            return $this->cobroRechazado($cobro, $transaccion, $noRecuperable);
        }

        // Pendiente en la pasarela: se consulta de nuevo con la sonda.
        AuditoriaPagos::registrar('cobro', $cobro->id, 'pendiente_en_pasarela', null, null, ['request_id' => $transaccion->request_id]);

        return $cobro;
    }

    /**
     * El cobro quedó pagado: con la tarjeta inscrita ($transaccion) o con un
     * pago recibido en sede ($pagoManual: medio, referencia, observacion,
     * user_id). En los dos casos abre el periodo, factura y sigue el ciclo.
     */
    private function cobroAprobado(SuscripcionCobro $cobro, ?TransaccionPago $transaccion, array $pagoManual = []): SuscripcionCobro
    {
        $suscripcion = $cobro->suscripcion;
        $anterior = $cobro->estado;
        $esManual = $transaccion === null;
        $perPlan = null;

        DB::transaction(function () use ($cobro, $transaccion, $pagoManual, $esManual, $suscripcion, &$perPlan) {
            $cobro->forceFill([
                'estado' => SuscripcionCobro::ESTADO_APROBADO,
                'aprobado_at' => Carbon::now(),
                'transaccion_id' => $esManual ? null : $transaccion->id,
                'proximo_intento' => null,
                'mensaje' => null,
                'medio_pago' => $esManual ? $pagoManual['medio'] : SuscripcionCobro::MEDIO_TARJETA,
                'pago_referencia' => $esManual ? ($pagoManual['referencia'] ?? null) : null,
                'pago_observacion' => $esManual ? ($pagoManual['observacion'] ?? null) : null,
                'pago_registrado_por' => $esManual ? ($pagoManual['user_id'] ?? null) : null,
            ])->save();

            if ($cobro->concepto === SuscripcionCobro::CONCEPTO_MENSUALIDAD) {
                $perPlan = $this->abrirNuevoPeriodo($suscripcion, $cobro);

                if (! $esManual) {
                    $transaccion->forceFill(['per_plan_id' => $perPlan->id])->save();
                }
            } elseif ($cobro->concepto === SuscripcionCobro::CONCEPTO_SEGURO) {
                $this->registrarCobertura($suscripcion, $cobro);
            }
        });

        if ($esManual) {
            AuditoriaPagos::registrar('cobro', $cobro->id, 'pago_manual', $anterior, SuscripcionCobro::ESTADO_APROBADO, [
                'concepto' => $cobro->concepto, 'ciclo' => $cobro->numero_ciclo, 'monto' => $cobro->monto,
                'medio' => $cobro->medio_pago, 'referencia' => $cobro->pago_referencia,
                'observacion' => $cobro->pago_observacion, 'per_plan_id' => $perPlan ? $perPlan->id : null,
            ]);
        } else {
            AuditoriaPagos::registrar('cobro', $cobro->id, 'aprobado', $anterior, SuscripcionCobro::ESTADO_APROBADO, [
                'concepto' => $cobro->concepto, 'ciclo' => $cobro->numero_ciclo, 'monto' => $cobro->monto,
                'intento' => $cobro->intentos, 'autorizacion' => $transaccion->autorizacion,
            ]);
        }

        $persona = $suscripcion->persona;
        $plan = $suscripcion->plan;
        $forma = $esManual ? 'recibido en la sede ('.mb_strtolower($cobro->nombreMedioPago()).')' : 'con tu tarjeta inscrita';

        if ($perPlan) {
            try {
                $this->ventas->emitirFactura($perPlan, [
                    'concepto' => $plan->nombre_plan.' - mes '.$cobro->numero_ciclo.($esManual ? ' (pago en sede)' : ' (débito automático)'),
                    'valor_unitario' => $cobro->monto,
                ]);
            } catch (\Throwable $e) {
                Log::channel('pagos')->error('Cobro aprobado sin factura', ['per_plan_id' => $perPlan->id, 'error' => $e->getMessage()]);
            }
        } elseif ($cobro->concepto === SuscripcionCobro::CONCEPTO_SEGURO) {
            $this->notificador->avisar($persona, 'Pago de seguro VitalFut', $persona->nombres.', registramos el pago de tu seguro por '
                .NotificadorPagos::pesos($cobro->monto).' '.$forma.'. Vigencia hasta '.optional($cobro->periodo_hasta)->toDateString().'.');
        } else {
            $this->notificador->avisar($persona, 'Pago registrado VitalFut', $persona->nombres.', registramos un pago por '
                .NotificadorPagos::pesos($cobro->monto).' ('.$cobro->concepto.') '.$forma.'.');
        }

        $this->liberarTokenSiTermino($suscripcion->fresh());

        return $cobro;
    }

    /**
     * Cobro rechazado por el banco.
     *
     * Con intentos disponibles y un motivo recuperable (p. ej. fondos
     * insuficientes) se programa el siguiente; en una mensualidad el plan se
     * suspende desde el PRIMER rechazo. Al agotar los intentos, o si el
     * motivo no admite reintento, el rechazo es definitivo (cobroFallido).
     */
    private function cobroRechazado(SuscripcionCobro $cobro, TransaccionPago $transaccion, bool $noRecuperable = false): SuscripcionCobro
    {
        $maximo = (int) config('pagos.reintentos_max', 3);

        if ($noRecuperable || $cobro->intentos >= $maximo) {
            return $this->cobroFallido($cobro, $noRecuperable, $transaccion->razon, $transaccion->mensaje);
        }

        $suscripcion = $cobro->suscripcion;
        $persona = $suscripcion->persona;
        $plan = $suscripcion->plan;
        $proximo = Carbon::today()->addDays((int) config('pagos.reintento_intervalo_dias', 3));

        DB::transaction(function () use ($cobro, $transaccion, $suscripcion, $proximo) {
            $cobro->forceFill([
                'estado' => SuscripcionCobro::ESTADO_PROGRAMADO,
                'proximo_intento' => $proximo->toDateString(),
                'mensaje' => $transaccion->mensaje ? mb_substr($transaccion->mensaje, 0, 255) : null,
            ])->save();

            if ($cobro->esMensualidad()) {
                $this->suspenderPlan($suscripcion, $cobro);
            }
        });

        AuditoriaPagos::registrar('cobro', $cobro->id, 'rechazado_reintento', SuscripcionCobro::ESTADO_EN_PROCESO, SuscripcionCobro::ESTADO_PROGRAMADO, [
            'intento' => $cobro->intentos, 'maximo' => $maximo, 'razon' => $transaccion->razon,
            'mensaje' => $transaccion->mensaje, 'proximo_intento' => $proximo->toDateString(),
        ]);

        $motivo = rtrim($transaccion->mensaje ?: 'el banco no autorizó el cobro', '.');
        $intentos = '(intento '.$cobro->intentos.' de '.$maximo.')';

        if ($cobro->esMensualidad()) {
            $this->notificador->avisar($persona, 'No pudimos cobrar tu plan VitalFut', $persona->nombres.', no fue posible realizar el cobro de tu plan '
                .strtoupper($plan->nombre_plan).' por '.NotificadorPagos::pesos($cobro->monto).' '.$intentos.'. Motivo: '.$motivo.'. '
                .'Tu plan queda suspendido hasta que se registre el pago. Volveremos a intentarlo el '.$proximo->toDateString().'. '
                .'Si los '.$maximo.' intentos fallan daremos de baja el plan y eliminaremos los datos de tu tarjeta. Revisa tu '
                .$this->textoTarjeta($suscripcion).' o acércate a la sede para pagar por otro medio.');
        } else {
            // Una multa puede seguir en reintento con el débito ya terminado:
            // ahí no queda ningún periodo por respetar.
            $consecuencia = $suscripcion->esVigente()
                ? 'eliminaremos los datos de tu tarjeta y tu plan terminará al final del periodo que ya pagaste'
                : 'eliminaremos los datos de tu tarjeta y no haremos más intentos de cobro';

            $this->notificador->avisar($persona, 'No pudimos realizar un cobro de tu plan VitalFut', $persona->nombres.', no fue posible cobrar '
                .$this->nombreConcepto($cobro).' de tu plan '.strtoupper($plan->nombre_plan).' por '.NotificadorPagos::pesos($cobro->monto).' '
                .$intentos.'. Motivo: '.$motivo.'. Volveremos a intentarlo el '.$proximo->toDateString().'. Si los '.$maximo
                .' intentos fallan '.$consecuencia.'. Revisa tu '
                .$this->textoTarjeta($suscripcion).' o acércate a la sede para pagar por otro medio.');
        }

        return $cobro;
    }

    /**
     * Rechazo definitivo: se agotaron los intentos o la tarjeta no admite
     * reintento. El cobro queda "fallido" (estado final) y la tarjeta se
     * invalida en la pasarela:
     *
     *  - mensualidad, o cualquier concepto con el débito ya en mora: baja
     *    total del débito (el cliente se reinscribe por la web);
     *  - seguro o multa con el mes pagado: sin más cobros y el plan sigue
     *    hasta el final del periodo que ya está pago.
     */
    private function cobroFallido(SuscripcionCobro $cobro, bool $noRecuperable, ?string $razon, ?string $mensaje): SuscripcionCobro
    {
        $suscripcion = $cobro->suscripcion;
        $anterior = $cobro->estado;
        $maximo = (int) config('pagos.reintentos_max', 3);

        $cobro->forceFill([
            'estado' => SuscripcionCobro::ESTADO_FALLIDO,
            'proximo_intento' => null,
            'mensaje' => $mensaje ? mb_substr($mensaje, 0, 255) : $cobro->mensaje,
        ])->save();

        AuditoriaPagos::registrar('cobro', $cobro->id, 'fallido', $anterior, SuscripcionCobro::ESTADO_FALLIDO, [
            'concepto' => $cobro->concepto, 'ciclo' => $cobro->numero_ciclo,
            'intento' => $cobro->intentos, 'maximo' => $maximo, 'razon' => $razon,
            'no_recuperable' => $noRecuperable, 'mensaje' => $mensaje,
        ]);

        $motivoBaja = $noRecuperable ? Suscripcion::BAJA_TARJETA : Suscripcion::BAJA_MORA;
        $detalle = 'Cobro de '.$cobro->concepto.' '.$cobro->numero_ciclo.' rechazado'
            .($noRecuperable ? ' sin posibilidad de reintento' : ' (intento '.$cobro->intentos.' de '.$maximo.')')
            .($mensaje ? ': '.rtrim($mensaje, '.') : '');

        // Multa de un débito que ya terminó: solo queda eliminar la tarjeta.
        if (! $suscripcion->esVigente()) {
            if ($suscripcion->token) {
                $this->invalidarToken($suscripcion->token, 'Cobro de '.$cobro->concepto.' rechazado sin más intentos');
            }

            $persona = $suscripcion->persona;
            $this->notificador->avisar($persona, 'No pudimos realizar un cobro VitalFut', $persona->nombres.', no fue posible cobrar '
                .$this->nombreConcepto($cobro).' por '.NotificadorPagos::pesos($cobro->monto).' con tu tarjeta. Eliminamos los datos de la tarjeta '
                .'y no haremos más intentos; para ponerte al día comunícate con nosotros.');

            return $cobro;
        }

        if ($cobro->esMensualidad() || $suscripcion->estado === Suscripcion::ESTADO_EN_MORA) {
            $this->darDeBaja($suscripcion, $motivoBaja, $detalle);

            return $cobro;
        }

        $this->terminarAlFinDelPeriodo($suscripcion, $cobro, $motivoBaja, $detalle);

        return $cobro;
    }

    /**
     * El seguro (o la multa) no se pudo cobrar y la tarjeta ya no sirve, pero
     * la mensualidad está al día: se invalida la tarjeta, no se cobra nada
     * más y el plan sigue hasta el final del periodo ya pagado. Lo cierran
     * finalizarVencidas y control:diario cuando vence.
     */
    private function terminarAlFinDelPeriodo(Suscripcion $suscripcion, SuscripcionCobro $cobro, string $motivo, string $detalle): void
    {
        $anterior = $suscripcion->estado;
        $finServicio = Carbon::parse($suscripcion->proximo_cobro ?: ($suscripcion->fecha_fin ?: Carbon::today()))->startOfDay();

        DB::transaction(function () use ($suscripcion, $motivo, $detalle, $finServicio) {
            // Sin tarjeta no queda nada cobrable (los "en proceso" se resuelven solos).
            SuscripcionCobro::where('suscripcion_id', $suscripcion->id)
                ->where('estado', SuscripcionCobro::ESTADO_PROGRAMADO)
                ->update(['estado' => SuscripcionCobro::ESTADO_CANCELADO, 'proximo_intento' => null, 'mensaje' => 'La tarjeta inscrita fue eliminada']);

            // Si ya había una cancelación registrada se conserva su motivo.
            if ($suscripcion->estado !== Suscripcion::ESTADO_CANCELACION_PROGRAMADA) {
                $suscripcion->forceFill([
                    'estado' => Suscripcion::ESTADO_CANCELACION_PROGRAMADA,
                    'motivo_baja' => $motivo,
                    'cancelacion_solicitada_at' => Carbon::now(),
                    'cancelacion_efectiva' => $finServicio->toDateString(),
                    'cancelacion_multa' => 0,
                    'observacion' => mb_substr($detalle, 0, 255),
                ])->save();
            }

            if ($suscripcion->proximo_cobro !== null) {
                $this->cerrarCobros($suscripcion, $finServicio);
            }
        });

        AuditoriaPagos::registrar('suscripcion', $suscripcion->id, 'fin_por_tarjeta', $anterior, $suscripcion->estado, [
            'cobro_id' => $cobro->id, 'concepto' => $cobro->concepto, 'motivo' => $motivo,
            'fecha_fin' => $finServicio->toDateString(), 'detalle' => $detalle,
        ]);

        if ($suscripcion->token) {
            $this->invalidarToken($suscripcion->token, 'Cobro de '.$cobro->concepto.' rechazado sin más intentos');
        }

        $persona = $suscripcion->persona;
        $causa = $motivo === Suscripcion::BAJA_TARJETA
            ? 'el banco nos indica que la tarjeta inscrita ya no puede usarse para estos cobros'
            : 'la tarjeta fue rechazada en los '.(int) config('pagos.reintentos_max', 3).' intentos';

        $this->notificador->avisar($persona, 'Tu débito automático VitalFut termina', $persona->nombres.', no fue posible cobrar '
            .$this->nombreConcepto($cobro).' de tu plan '.strtoupper($suscripcion->plan->nombre_plan).' por '.NotificadorPagos::pesos($cobro->monto)
            .': '.$causa.'. Eliminamos los datos de tu tarjeta y no se harán más cobros. Puedes seguir entrenando hasta el '
            .$finServicio->toDateString().', cuando termina el periodo que ya pagaste. Para continuar después, inscríbete de nuevo en '
            .config('pagos.front_url').'/planes.');
    }

    /**
     * Sin pago no hay servicio: desactiva el periodo vigente y marca la mora
     * mientras duran los reintentos. El plan vuelve cuando el cobro se paga
     * (abrirNuevoPeriodo).
     */
    private function suspenderPlan(Suscripcion $suscripcion, SuscripcionCobro $cobro): void
    {
        $suspendidos = PerPLanes::where('suscripcion_id', $suscripcion->id)
            ->where('estado', PerPLanes::ESTADO_ACTIVO)
            ->update(['estado' => 0]);

        if ($suspendidos > 0) {
            AuditoriaPagos::registrar('suscripcion', $suscripcion->id, 'plan_suspendido', null, null, [
                'cobro_id' => $cobro->id, 'ciclo' => $cobro->numero_ciclo, 'intento' => $cobro->intentos,
            ]);
        }

        if ($suscripcion->estado === Suscripcion::ESTADO_ACTIVA) {
            $suscripcion->forceFill(['estado' => Suscripcion::ESTADO_EN_MORA])->save();
            AuditoriaPagos::registrar('suscripcion', $suscripcion->id, 'en_mora', Suscripcion::ESTADO_ACTIVA, Suscripcion::ESTADO_EN_MORA, ['cobro_id' => $cobro->id]);
        }
    }

    /* =====================================================================
     | Gestión desde el panel: pago en sede y descuento
     | ================================================================== */

    /**
     * Motivo por el que un cobro NO se puede gestionar desde el panel
     * (cobrar con la tarjeta, recibir el pago o cambiarle el valor), o null
     * si se puede.
     *
     * $exigirVencido: cobrar y recibir el pago solo aplican cuando la fecha
     * ya llegó (no se adelantan cobros); el descuento sí se puede dejar listo
     * antes.
     */
    public function motivoNoGestionable(?SuscripcionCobro $cobro, bool $exigirVencido = true): ?string
    {
        if (! $cobro || ! $cobro->suscripcion) {
            return 'El cobro no existe.';
        }

        if ($cobro->estado === SuscripcionCobro::ESTADO_EN_PROCESO) {
            return 'Hay un cobro enviado a la pasarela que aún no tiene respuesta. Espera a que se resuelva (unos minutos) para no cobrar dos veces.';
        }

        if (! $cobro->estaPendiente()) {
            return 'Este cobro ya no está pendiente.';
        }

        if ($cobro->concepto !== SuscripcionCobro::CONCEPTO_MULTA && ! $cobro->suscripcion->esVigente()) {
            return 'El débito automático ya no está vigente.';
        }

        if ($exigirVencido && ! $cobro->estaVencido()) {
            return 'El cobro aún no está vencido: no se adelantan cobros.';
        }

        return null;
    }

    /**
     * El cliente pagó por otro medio (efectivo, transferencia, datáfono): el
     * cobro se da por pagado SIN pasar por la tarjeta y el ciclo continúa
     * igual que con un cobro aprobado (periodo nuevo, factura y siguiente
     * mensualidad programada).
     *
     * @throws \DomainException si el cobro no se puede pagar ahora
     */
    public function registrarPagoManual(SuscripcionCobro $cobro, string $medio, ?string $referencia, ?string $observacion, ?int $userId): SuscripcionCobro
    {
        if (! isset(SuscripcionCobro::MEDIOS_MANUALES[$medio])) {
            throw new \DomainException('El medio de pago no es válido.');
        }

        // Mismo candado que el cobro con tarjeta: nunca los dos a la vez.
        $candado = Cache::lock('pagos:cobro:'.$cobro->id, 180);

        if (! $candado->get()) {
            throw new \DomainException('Este cobro se está procesando en este momento. Inténtalo de nuevo en un minuto.');
        }

        try {
            $cobro = SuscripcionCobro::with(['suscripcion.token', 'suscripcion.persona', 'suscripcion.plan'])->find($cobro->id);
            $motivo = $this->motivoNoGestionable($cobro);

            if ($motivo !== null) {
                throw new \DomainException($motivo);
            }

            return $this->cobroAprobado($cobro, null, [
                'medio' => $medio,
                'referencia' => $referencia !== null && trim($referencia) !== '' ? mb_substr(trim($referencia), 0, 60) : null,
                'observacion' => $observacion !== null && trim($observacion) !== '' ? mb_substr(trim($observacion), 0, 255) : null,
                'user_id' => $userId,
            ]);
        } finally {
            $candado->release();
        }
    }

    /**
     * Descuento sobre la mensualidad pendiente: cambia el valor de ESE cobro
     * (el mes siguiente vuelve a su tarifa). Solo se puede bajar el valor;
     * subirlo exigiría una nueva autorización del cliente. Pasar el valor
     * original retira el descuento.
     *
     * @throws \DomainException si no se puede aplicar
     */
    public function aplicarDescuento(SuscripcionCobro $cobro, int $nuevoValor, ?string $motivo, ?int $userId): SuscripcionCobro
    {
        $candado = Cache::lock('pagos:cobro:'.$cobro->id, 180);

        if (! $candado->get()) {
            throw new \DomainException('Este cobro se está procesando en este momento. Inténtalo de nuevo en un minuto.');
        }

        try {
            $cobro = SuscripcionCobro::with(['suscripcion.token', 'suscripcion.persona', 'suscripcion.plan'])->find($cobro->id);
            $bloqueo = $this->motivoNoGestionable($cobro, false);

            if ($bloqueo !== null) {
                throw new \DomainException($bloqueo);
            }

            if (! $cobro->esMensualidad()) {
                throw new \DomainException('El descuento solo aplica a mensualidades.');
            }

            $original = $cobro->valorSinDescuento();
            $actual = (int) $cobro->monto;
            $minimo = (int) config('pagos.cobro_minimo', 1000);

            if ($nuevoValor > $original) {
                throw new \DomainException('El valor no puede superar el de la mensualidad ('.NotificadorPagos::pesos($original).').');
            }

            if ($nuevoValor < $minimo) {
                throw new \DomainException('El valor a cobrar no puede ser menor a '.NotificadorPagos::pesos($minimo).'.');
            }

            if ($nuevoValor === $actual) {
                throw new \DomainException('El cobro ya tiene ese valor.');
            }

            $retira = $nuevoValor === $original;

            $cobro->forceFill($retira ? [
                'monto' => $original,
                'monto_original' => null,
                'descuento_motivo' => null,
                'descuento_por' => null,
                'descuento_at' => null,
            ] : [
                'monto' => $nuevoValor,
                'monto_original' => $original,
                'descuento_motivo' => $motivo !== null ? mb_substr(trim($motivo), 0, 255) : null,
                'descuento_por' => $userId,
                'descuento_at' => Carbon::now(),
            ])->save();

            AuditoriaPagos::registrar('cobro', $cobro->id, $retira ? 'descuento_retirado' : 'descuento_aplicado', null, null, [
                'ciclo' => $cobro->numero_ciclo,
                'valor_original' => $original,
                'valor_anterior' => $actual,
                'valor_nuevo' => $nuevoValor,
                'descuento' => $original - $nuevoValor,
                'porcentaje' => round(($original - $nuevoValor) * 100 / $original, 1),
                'motivo' => $motivo,
            ]);

            if (! $retira) {
                $persona = $cobro->suscripcion->persona;
                $this->notificador->avisar($persona, 'Descuento en tu próximo cobro VitalFut', $persona->nombres.', aplicamos un descuento a la mensualidad '
                    .'de tu plan '.strtoupper($cobro->suscripcion->plan->nombre_plan).' del '.$cobro->fecha_programada->toDateString().': pagarás '
                    .NotificadorPagos::pesos($nuevoValor).' en vez de '.NotificadorPagos::pesos($original).'. Los meses siguientes vuelven a su valor habitual.');
            }

            return $cobro;
        } finally {
            $candado->release();
        }
    }

    /**
     * Cierra el periodo anterior y abre el per_plan del ciclo recién pagado.
     *
     * El periodo conserva sus fechas originales aunque se pague tarde (los
     * días de mora no se reponen). Excepción: si se paga cuando ese mes ya
     * pasó completo, el periodo arranca el día del pago y el día de cobro se
     * mueve a esa fecha; de otro modo se vendería un mes ya vencido y la
     * mensualidad siguiente quedaría exigible de inmediato.
     */
    private function abrirNuevoPeriodo(Suscripcion $suscripcion, SuscripcionCobro $cobro): PerPLanes
    {
        $hoy = Carbon::today();

        if ($cobro->periodo_hasta && $hoy->gte($cobro->periodo_hasta)) {
            $original = [
                'periodo_desde' => optional($cobro->periodo_desde)->toDateString(),
                'periodo_hasta' => $cobro->periodo_hasta->toDateString(),
            ];

            $cobro->forceFill([
                'periodo_desde' => $hoy->toDateString(),
                'periodo_hasta' => $this->sumarMes($hoy, $hoy->day)->toDateString(),
            ])->save();

            $suscripcion->dia_cobro = $hoy->day;

            AuditoriaPagos::registrar('cobro', $cobro->id, 'periodo_reiniciado', null, null, $original + [
                'nuevo_desde' => $cobro->periodo_desde->toDateString(),
                'nuevo_hasta' => $cobro->periodo_hasta->toDateString(),
            ]);
        }

        PerPLanes::where('suscripcion_id', $suscripcion->id)
            ->where('estado', PerPLanes::ESTADO_ACTIVO)
            ->update(['estado' => 0]);

        $perPlan = $this->ventas->registrar([
            'persona_id' => $suscripcion->persona_id,
            'plan_id' => $suscripcion->plan_id,
            'sede_id' => $suscripcion->sede_id,
            'fecha_inicio' => $cobro->periodo_desde->toDateString(),
            'fecha_fin' => $cobro->periodo_hasta->toDateString(),
            'numero_clase' => $suscripcion->plan->numero_clases,
            'cantidad_plan' => 1,
            'total_plan' => $cobro->monto,
            'observacion' => 'Débito automático - mes '.$cobro->numero_ciclo,
            'origen' => 'web',
            'suscripcion_id' => $suscripcion->id,
            'orden_id' => $suscripcion->orden_id,
        ]);

        $cobro->forceFill(['per_plan_id' => $perPlan->id])->save();

        $anterior = $suscripcion->estado;
        $suscripcion->ciclo_actual = $cobro->numero_ciclo;
        $suscripcion->proximo_cobro = $cobro->periodo_hasta->toDateString();

        if ($suscripcion->estado === Suscripcion::ESTADO_EN_MORA) {
            $suscripcion->estado = Suscripcion::ESTADO_ACTIVA;
        }

        $suscripcion->save();

        if ($anterior !== $suscripcion->estado) {
            AuditoriaPagos::registrar('suscripcion', $suscripcion->id, 'al_dia', $anterior, $suscripcion->estado, ['cobro_id' => $cobro->id]);
        }

        if (! $this->programarSiguienteMensualidad($suscripcion)) {
            $this->cerrarCobros($suscripcion, $cobro->periodo_hasta);
        }

        return $perPlan;
    }

    /**
     * Programa la mensualidad del ciclo siguiente. Devuelve null cuando ya
     * no hay más cobros: duración cumplida, cancelación en firme o tarjeta
     * dada de baja (sin tarjeta no se programa nada; quien llama cierra los
     * cobros para que el débito no quede con acceso indefinido).
     */
    private function programarSiguienteMensualidad(Suscripcion $suscripcion): ?SuscripcionCobro
    {
        $siguiente = $suscripcion->ciclo_actual + 1;

        if (! TokenPago::where('id', $suscripcion->token_id)->where('estado', TokenPago::ESTADO_ACTIVO)->exists()) {
            return null;
        }

        if ($suscripcion->duracion_meses !== null && $siguiente > $suscripcion->duracion_meses) {
            return null;
        }

        $desde = Carbon::parse($suscripcion->proximo_cobro)->startOfDay();

        if ($suscripcion->estado === Suscripcion::ESTADO_CANCELACION_PROGRAMADA
            && $suscripcion->cancelacion_efectiva
            && $desde->gte(Carbon::parse($suscripcion->cancelacion_efectiva)->startOfDay())) {
            return null;
        }

        $hasta = $this->sumarMes($desde, (int) $suscripcion->dia_cobro);

        return SuscripcionCobro::firstOrCreate([
            'suscripcion_id' => $suscripcion->id,
            'concepto' => SuscripcionCobro::CONCEPTO_MENSUALIDAD,
            'numero_ciclo' => $siguiente,
        ], [
            'periodo_desde' => $desde->toDateString(),
            'periodo_hasta' => $hasta->toDateString(),
            'monto' => $this->valorMes($suscripcion, $siguiente),
            'fecha_programada' => $desde->toDateString(),
            'estado' => SuscripcionCobro::ESTADO_PROGRAMADO,
        ]);
    }

    private function programarSeguro(Suscripcion $suscripcion, int $numero, Carbon $fecha): SuscripcionCobro
    {
        return SuscripcionCobro::firstOrCreate([
            'suscripcion_id' => $suscripcion->id,
            'concepto' => SuscripcionCobro::CONCEPTO_SEGURO,
            'numero_ciclo' => $numero,
        ], [
            'periodo_desde' => $fecha->toDateString(),
            'periodo_hasta' => $fecha->copy()->addMonthsNoOverflow(max(1, (int) $suscripcion->seguro_vigencia_meses))->toDateString(),
            'monto' => $suscripcion->seguro_valor,
            'fecha_programada' => $fecha->toDateString(),
            'estado' => SuscripcionCobro::ESTADO_PROGRAMADO,
        ]);
    }

    /** Cobertura pagada + renovación programada para cuando venza. */
    private function registrarCobertura(Suscripcion $suscripcion, SuscripcionCobro $cobro): void
    {
        $desde = Carbon::today();
        $hasta = $desde->copy()->addMonthsNoOverflow(max(1, (int) $suscripcion->seguro_vigencia_meses));

        $cobro->forceFill(['periodo_desde' => $desde->toDateString(), 'periodo_hasta' => $hasta->toDateString()])->save();

        Seguro::create([
            'persona_id' => $suscripcion->persona_id,
            'suscripcion_id' => $suscripcion->id,
            'suscripcion_cobro_id' => $cobro->id,
            'valor' => $cobro->monto,
            'vigente_desde' => $desde->toDateString(),
            'vigente_hasta' => $hasta->toDateString(),
            'estado' => 'vigente',
        ]);

        // La renovación solo queda programada si para esa fecha la
        // suscripción sigue cobrando (ver motivoNoCobrable).
        if ($suscripcion->proximo_cobro !== null) {
            $this->programarSeguro($suscripcion, $cobro->numero_ciclo + 1, $hasta);
        }
    }

    /** La suscripción deja de generar mensualidades; el servicio va hasta $finServicio. */
    private function cerrarCobros(Suscripcion $suscripcion, $finServicio): void
    {
        $suscripcion->proximo_cobro = null;
        $suscripcion->fecha_fin = Carbon::parse($finServicio)->toDateString();
        $suscripcion->save();

        // Sin mensualidades futuras no se renueva el seguro.
        SuscripcionCobro::where('suscripcion_id', $suscripcion->id)
            ->where('concepto', SuscripcionCobro::CONCEPTO_SEGURO)
            ->where('estado', SuscripcionCobro::ESTADO_PROGRAMADO)
            ->whereDate('fecha_programada', '>=', $suscripcion->fecha_fin)
            ->update(['estado' => SuscripcionCobro::ESTADO_CANCELADO, 'mensaje' => 'La suscripción termina antes de la renovación']);

        AuditoriaPagos::registrar('suscripcion', $suscripcion->id, 'sin_mas_cobros', null, null, ['fecha_fin' => $suscripcion->fecha_fin->toDateString()]);
    }

    /* =====================================================================
     | Bajas y cancelación
     | ================================================================== */

    /**
     * Baja inmediata: corta el servicio, anula cobros pendientes e invalida
     * el token. Llega aquí la baja del panel (BAJA_ADMIN) y el rechazo
     * definitivo de una mensualidad: intentos agotados (BAJA_MORA) o tarjeta
     * que no admite reintento (BAJA_TARJETA).
     */
    public function darDeBaja(Suscripcion $suscripcion, string $motivo, ?string $observacion = null, ?int $userId = null): Suscripcion
    {
        $anterior = $suscripcion->estado;

        DB::transaction(function () use ($suscripcion, $motivo, $observacion, $userId) {
            $suscripcion->forceFill([
                'estado' => Suscripcion::ESTADO_CANCELADA,
                'motivo_baja' => $motivo,
                'observacion' => $observacion ? mb_substr($observacion, 0, 255) : $suscripcion->observacion,
                'proximo_cobro' => null,
                'fecha_fin' => Carbon::today()->toDateString(),
                'cancelada_por' => $userId ?: $suscripcion->cancelada_por,
            ])->save();

            // Lo que seguía programado ya no se cobra.
            SuscripcionCobro::where('suscripcion_id', $suscripcion->id)
                ->whereIn('estado', SuscripcionCobro::ESTADOS_PENDIENTES)
                ->update(['estado' => SuscripcionCobro::ESTADO_CANCELADO, 'proximo_intento' => null, 'mensaje' => 'Suscripción dada de baja']);

            PerPLanes::where('suscripcion_id', $suscripcion->id)
                ->where('estado', PerPLanes::ESTADO_ACTIVO)
                ->update(['estado' => 0]);
        });

        AuditoriaPagos::registrar('suscripcion', $suscripcion->id, 'baja', $anterior, Suscripcion::ESTADO_CANCELADA, [
            'motivo' => $motivo, 'observacion' => $observacion,
        ]);

        if ($suscripcion->token) {
            $this->invalidarToken($suscripcion->token, 'Baja de la suscripción ('.$motivo.')');
        }

        $persona = $suscripcion->persona;
        $plan = $suscripcion->plan;

        $this->notificador->avisar($persona, 'Baja de tu plan VitalFut', $this->textoBaja($suscripcion, $motivo));

        return $suscripcion;
    }

    /**
     * Correo de la baja según el motivo. En la baja por tarjeta no se detalla
     * la causa (robo, pérdida, bloqueo): mismo criterio que CodigosRechazo.
     */
    private function textoBaja(Suscripcion $suscripcion, string $motivo): string
    {
        $nombres = $suscripcion->persona->nombres;
        $plan = strtoupper($suscripcion->plan->nombre_plan);
        $reinscripcion = ' Puedes inscribirte de nuevo cuando quieras en '.config('pagos.front_url').'/planes.';

        if ($motivo === Suscripcion::BAJA_MORA) {
            return $nombres.', después de '.(int) config('pagos.reintentos_max', 3).' intentos no fue posible cobrar la mensualidad de tu plan '
                .$plan.' con débito automático. Dimos de baja el plan y eliminamos los datos de tu tarjeta: no se harán más cobros.'.$reinscripcion;
        }

        if ($motivo === Suscripcion::BAJA_TARJETA) {
            return $nombres.', no fue posible cobrar tu plan '.$plan.' y el banco nos indica que la tarjeta inscrita ya no puede usarse para estos cobros. '
                .'Dimos de baja el plan y eliminamos los datos de la tarjeta: no se harán más cobros. Comunícate con tu banco;'
                .' puedes inscribirte de nuevo con otra tarjeta en '.config('pagos.front_url').'/planes.';
        }

        return $nombres.', tu plan '.$plan.' con débito automático fue dado de baja y eliminamos los datos de tu tarjeta. No se harán más cobros.';
    }

    /**
     * Cancelación solicitada por el cliente o por administración. Aplica la
     * política de preaviso / permanencia: se cobran las mensualidades
     * anteriores a la fecha efectiva y el servicio va hasta el final del
     * último periodo pagado.
     *
     * Con una mensualidad en mora (plan suspendido): sin preaviso se anula y
     * el débito termina; con preaviso sigue en reintento y, si se agotan los
     * intentos, el débito se da de baja como cualquier otro (cobroFallido).
     *
     * @return array resultado de PoliticaCancelacion::evaluar
     */
    public function cancelar(Suscripcion $suscripcion, bool $sinPreaviso = false, ?string $observacion = null, ?int $userId = null, string $motivo = Suscripcion::BAJA_ADMIN): array
    {
        if (! in_array($suscripcion->estado, [Suscripcion::ESTADO_ACTIVA, Suscripcion::ESTADO_EN_MORA], true)) {
            throw new \DomainException('La suscripción no se puede cancelar en su estado actual.');
        }

        $evaluacion = $this->politica->evaluar($suscripcion, null, $sinPreaviso);
        $anterior = $suscripcion->estado;

        DB::transaction(function () use ($suscripcion, $evaluacion, $sinPreaviso, $observacion, $userId, $motivo) {
            $suscripcion->forceFill([
                'estado' => Suscripcion::ESTADO_CANCELACION_PROGRAMADA,
                'cancelacion_solicitada_at' => Carbon::now(),
                'cancelacion_efectiva' => $evaluacion['fecha_efectiva']->toDateString(),
                'cancelacion_multa' => $evaluacion['multa'],
                'motivo_baja' => $motivo,
                'observacion' => $observacion ? mb_substr($observacion, 0, 255) : null,
                'cancelada_por' => $userId,
            ])->save();

            $pendiente = SuscripcionCobro::where('suscripcion_id', $suscripcion->id)
                ->where('concepto', SuscripcionCobro::CONCEPTO_MENSUALIDAD)
                ->whereIn('estado', SuscripcionCobro::ESTADOS_PENDIENTES)
                ->orderByDesc('numero_ciclo')
                ->first();

            // La mensualidad que cae en o después de la fecha efectiva ya no se
            // cobra. Sin preaviso tampoco la que está vencida y sin pagar.
            if ($pendiente && ($sinPreaviso || $pendiente->fecha_programada->gte($evaluacion['fecha_efectiva']))) {
                $pendiente->forceFill([
                    'estado' => SuscripcionCobro::ESTADO_CANCELADO,
                    'proximo_intento' => null,
                    'mensaje' => 'Cancelación de la suscripción',
                ])->save();
                $this->cerrarCobros($suscripcion, $suscripcion->proximo_cobro ?: Carbon::today());
            }

            if ($evaluacion['multa'] > 0) {
                $numero = (int) SuscripcionCobro::where('suscripcion_id', $suscripcion->id)
                    ->where('concepto', SuscripcionCobro::CONCEPTO_MULTA)->max('numero_ciclo') + 1;

                SuscripcionCobro::create([
                    'suscripcion_id' => $suscripcion->id,
                    'concepto' => SuscripcionCobro::CONCEPTO_MULTA,
                    'numero_ciclo' => $numero,
                    'monto' => $evaluacion['multa'],
                    'fecha_programada' => Carbon::today()->toDateString(),
                    'estado' => SuscripcionCobro::ESTADO_PROGRAMADO,
                ]);
            }
        });

        AuditoriaPagos::registrar('suscripcion', $suscripcion->id, 'cancelacion_solicitada', $anterior, Suscripcion::ESTADO_CANCELACION_PROGRAMADA, [
            'efectiva' => $evaluacion['fecha_efectiva']->toDateString(),
            'preaviso_dias' => $evaluacion['preaviso_dias'],
            'dentro_de_permanencia' => $evaluacion['dentro_de_permanencia'],
            'multa' => $evaluacion['multa'],
            'observacion' => $observacion,
        ]);

        $suscripcion = $suscripcion->fresh();
        $persona = $suscripcion->persona;
        $hayMulta = $evaluacion['multa'] > 0;

        // Con multa no se puede decir "no habrá más cobros": falta ese.
        $sinMasCobros = $hayMulta ? 'No se cobrarán más mensualidades' : 'No se realizarán más cobros';

        if ($suscripcion->proximo_cobro) {
            $detalle = $suscripcion->proximo_cobro->lt(Carbon::today())
                ? 'Sigue pendiente la mensualidad del '.$suscripcion->proximo_cobro->toDateString().', que corresponde al preaviso de '.$evaluacion['preaviso_dias'].' días.'
                : 'Por el preaviso de '.$evaluacion['preaviso_dias'].' días se realizará todavía el cobro programado para el '.$suscripcion->proximo_cobro->toDateString().'.';
        } elseif ($suscripcion->fecha_fin && $suscripcion->fecha_fin->gte(Carbon::today())) {
            $detalle = $sinMasCobros.' y podrás entrenar hasta el '.$suscripcion->fecha_fin->toDateString().'.';
        } else {
            $detalle = $sinMasCobros.'.';
        }

        // El cliente debe saber de la multa antes de verla en su extracto.
        if ($hayMulta) {
            $detalle .= ' Como la cancelación es anterior al fin de la permanencia mínima'
                .($evaluacion['permanencia_hasta'] ? ' ('.$evaluacion['permanencia_hasta']->toDateString().')' : '')
                .', se cobrará a tu '.$this->textoTarjeta($suscripcion).' la multa de cancelación de '
                .NotificadorPagos::pesos($evaluacion['multa']).'.';
        }

        $this->notificador->avisar($persona, 'Cancelación de tu débito automático VitalFut', $persona->nombres.', registramos la cancelación de tu plan '
            .strtoupper($suscripcion->plan->nombre_plan).'. '.$detalle);

        $this->liberarTokenSiTermino($suscripcion);

        return $evaluacion;
    }

    /**
     * Cierra las suscripciones cuyo servicio ya terminó (último mes del plan
     * o cancelación en firme) y da de baja sus tokens.
     *
     * Antes reconcilia: un débito vigente con una mensualidad "fallido" debió
     * darse de baja en ese momento. Si sigue vigente es porque el proceso se
     * cayó a la mitad o el registro viene de la lógica anterior (que dejaba
     * el débito en mora con la tarjeta inscrita): se da de baja ahora.
     */
    public function finalizarVencidas(?Carbon $hoy = null): int
    {
        $hoy = ($hoy ?: Carbon::today())->toDateString();
        $total = 0;

        $sinBaja = Suscripcion::vigentes()
            ->whereHas('cobros', function ($q) {
                $q->where('concepto', SuscripcionCobro::CONCEPTO_MENSUALIDAD)->where('estado', SuscripcionCobro::ESTADO_FALLIDO);
            })
            ->whereDoesntHave('cobros', function ($q) {
                $q->where('estado', SuscripcionCobro::ESTADO_EN_PROCESO);
            })
            ->get();

        foreach ($sinBaja as $suscripcion) {
            $this->darDeBaja($suscripcion, Suscripcion::BAJA_MORA, 'Mensualidad rechazada sin más intentos de cobro');
            $total++;
        }

        // Con un cobro enviado y sin respuesta se espera: si resulta aprobado
        // abre un periodo nuevo y cambia la fecha de fin.
        $vencidas = Suscripcion::vigentes()
            ->whereNull('proximo_cobro')
            ->whereNotNull('fecha_fin')
            ->whereDate('fecha_fin', '<', $hoy)
            ->whereDoesntHave('cobros', function ($q) {
                $q->where('estado', SuscripcionCobro::ESTADO_EN_PROCESO);
            })
            ->get();

        foreach ($vencidas as $suscripcion) {
            $anterior = $suscripcion->estado;
            $nuevo = $anterior === Suscripcion::ESTADO_CANCELACION_PROGRAMADA
                ? Suscripcion::ESTADO_CANCELADA
                : Suscripcion::ESTADO_FINALIZADA;

            // La multa de cancelación se debe aunque el servicio ya haya
            // terminado: sobrevive al cierre con sus intentos (máx. 3) y la
            // tarjeta sigue inscrita hasta que se pague o quede "fallido".
            $multaPendiente = $this->tieneMultaPendiente($suscripcion);

            DB::transaction(function () use ($suscripcion, $nuevo) {
                $suscripcion->forceFill([
                    'estado' => $nuevo,
                    'motivo_baja' => $suscripcion->motivo_baja ?: Suscripcion::BAJA_FIN_PLAN,
                    'proximo_cobro' => null,
                ])->save();

                PerPLanes::where('suscripcion_id', $suscripcion->id)
                    ->where('estado', PerPLanes::ESTADO_ACTIVO)
                    ->update(['estado' => 0]);

                SuscripcionCobro::where('suscripcion_id', $suscripcion->id)
                    ->where('concepto', '!=', SuscripcionCobro::CONCEPTO_MULTA)
                    ->whereIn('estado', SuscripcionCobro::ESTADOS_PENDIENTES)
                    ->update(['estado' => SuscripcionCobro::ESTADO_CANCELADO, 'proximo_intento' => null, 'mensaje' => 'Suscripción terminada']);
            });

            AuditoriaPagos::registrar('suscripcion', $suscripcion->id, 'terminada', $anterior, $nuevo, [
                'fecha_fin' => $suscripcion->fecha_fin->toDateString(),
                'multa_pendiente' => $multaPendiente,
            ]);

            // Con la multa por cobrar el token se libera después: al pagarse
            // (cobroAprobado) o al quedar fallida (cobroFallido).
            if ($suscripcion->token && ! $multaPendiente) {
                $this->invalidarToken($suscripcion->token, 'Fin de la suscripción');
            }

            $total++;
        }

        return $total;
    }

    /** Multa de cancelación aún por cobrar (programada, en reintento o enviada). */
    private function tieneMultaPendiente(Suscripcion $suscripcion): bool
    {
        return SuscripcionCobro::where('suscripcion_id', $suscripcion->id)
            ->where('concepto', SuscripcionCobro::CONCEPTO_MULTA)
            ->whereIn('estado', [SuscripcionCobro::ESTADO_PROGRAMADO, SuscripcionCobro::ESTADO_EN_PROCESO])
            ->exists();
    }

    /**
     * Motivo por el que el plan de esta suscripción NO se puede congelar
     * ahora, o null si se puede.
     *
     * Congelar corre la fecha del próximo cobro. Si ese cobro ya está en
     * marcha (rechazado y sin pagar, o enviado y sin respuesta) no se puede
     * mover, y si hay una cancelación registrada el corrimiento cambiaría qué
     * cobros caen antes de la fecha efectiva.
     *
     * En mora el plan ya está suspendido (per_plan inactivo), así que la
     * congelación normalmente ni lo encuentra; esto es la segunda barrera.
     */
    public function motivoNoCongelable(Suscripcion $suscripcion): ?string
    {
        if (! $suscripcion->esVigente()) {
            return null;
        }

        $enCurso = SuscripcionCobro::where('suscripcion_id', $suscripcion->id)
            ->where('concepto', SuscripcionCobro::CONCEPTO_MENSUALIDAD)
            ->where(function ($q) {
                $q->where('estado', SuscripcionCobro::ESTADO_EN_PROCESO)
                    ->orWhere(function ($q2) {
                        $q2->whereIn('estado', SuscripcionCobro::ESTADOS_PENDIENTES)->where('intentos', '>', 0);
                    });
            })
            ->orderByRaw("estado = 'en_proceso' desc")
            ->first();

        if ($enCurso && $enCurso->estado === SuscripcionCobro::ESTADO_EN_PROCESO) {
            return 'tiene un cobro enviado a la pasarela que aún no tiene respuesta';
        }

        if ($enCurso || $suscripcion->estado === Suscripcion::ESTADO_EN_MORA) {
            return 'tiene un cobro rechazado sin pagar (mora)';
        }

        if ($suscripcion->estado === Suscripcion::ESTADO_CANCELACION_PROGRAMADA && $suscripcion->proximo_cobro !== null) {
            return 'tiene una cancelación registrada con un cobro pendiente';
        }

        return null;
    }

    /**
     * Congelación de planes: los días congelados no cuentan para el débito
     * automático. Se corren los mismos días:
     *
     *  - el próximo cobro, el día de cobro y la mensualidad programada (o el
     *    fin del servicio si ya no hay más cobros);
     *  - el primer cobro del seguro, si aún no se ha intentado;
     *  - la permanencia mínima, si todavía está corriendo.
     *
     * NO se corre la renovación anual del seguro: va atada al vencimiento de
     * la cobertura ya pagada (seguros.vigente_hasta), que es de calendario.
     * Tampoco se mueve un cobro que ya tuvo intentos (ver motivoNoCongelable).
     */
    public function desplazarPorCongelacion(Suscripcion $suscripcion, int $dias): void
    {
        // Nunca se adelanta un cobro: solo se aceptan días positivos.
        if ($dias <= 0 || ! $suscripcion->esVigente()) {
            return;
        }

        $detalle = ['dias' => $dias];

        DB::transaction(function () use ($suscripcion, $dias, &$detalle) {
            // Permanencia mínima: solo si aún no se ha cumplido.
            if ($suscripcion->permanencia_hasta && $suscripcion->permanencia_hasta->gte(Carbon::today())) {
                $suscripcion->permanencia_hasta = $suscripcion->permanencia_hasta->copy()->addDays($dias)->toDateString();
                $detalle['permanencia_hasta'] = $suscripcion->permanencia_hasta->toDateString();
            }

            // Primer cobro del seguro (todavía no hay cobertura pagada).
            $seguro = SuscripcionCobro::where('suscripcion_id', $suscripcion->id)
                ->where('concepto', SuscripcionCobro::CONCEPTO_SEGURO)
                ->where('numero_ciclo', 1)
                ->where('estado', SuscripcionCobro::ESTADO_PROGRAMADO)
                ->where('intentos', 0)
                ->first();

            if ($seguro) {
                $nuevaFecha = $seguro->fecha_programada->copy()->addDays($dias);
                $seguro->forceFill([
                    'fecha_programada' => $nuevaFecha->toDateString(),
                    'periodo_desde' => $nuevaFecha->toDateString(),
                    'periodo_hasta' => $nuevaFecha->copy()->addMonthsNoOverflow(max(1, (int) $suscripcion->seguro_vigencia_meses))->toDateString(),
                ])->save();
                $detalle['seguro_fecha_cobro'] = $nuevaFecha->toDateString();
            }

            if ($suscripcion->proximo_cobro === null) {
                // Sin más mensualidades: se corre el fin del servicio.
                if ($suscripcion->fecha_fin) {
                    $suscripcion->fecha_fin = $suscripcion->fecha_fin->copy()->addDays($dias)->toDateString();
                    $detalle['fecha_fin'] = $suscripcion->fecha_fin->toDateString();
                }

                $suscripcion->save();

                return;
            }

            $nuevoCobro = $suscripcion->proximo_cobro->copy()->addDays($dias);
            $suscripcion->proximo_cobro = $nuevoCobro->toDateString();
            $suscripcion->dia_cobro = $nuevoCobro->day;
            $suscripcion->save();
            $detalle['proximo_cobro'] = $nuevoCobro->toDateString();

            // Solo se mueve la mensualidad que aún no se ha intentado cobrar.
            $pendiente = SuscripcionCobro::where('suscripcion_id', $suscripcion->id)
                ->where('concepto', SuscripcionCobro::CONCEPTO_MENSUALIDAD)
                ->where('estado', SuscripcionCobro::ESTADO_PROGRAMADO)
                ->where('intentos', 0)
                ->first();

            if ($pendiente) {
                $pendiente->forceFill([
                    'fecha_programada' => $nuevoCobro->toDateString(),
                    'periodo_desde' => $nuevoCobro->toDateString(),
                    'periodo_hasta' => $this->sumarMes($nuevoCobro, $nuevoCobro->day)->toDateString(),
                ])->save();
            }
        });

        AuditoriaPagos::registrar('suscripcion', $suscripcion->id, 'congelacion', null, null, $detalle);
    }

    /* =====================================================================
     | Tokens
     | ================================================================== */

    /**
     * Da de baja el token en la pasarela. Si la pasarela no responde el
     * token sigue "activo" y la sonda lo reintenta (reintentarInvalidaciones).
     */
    public function invalidarToken(TokenPago $token, string $motivo): bool
    {
        if (! $token->estaActivo()) {
            return true;
        }

        $transaccion = $this->transacciones->abrir('INV-'.$token->id.'-'.Carbon::now()->format('YmdHis').'-'.Str::upper(Str::random(3)), [
            'operacion' => TransaccionPago::OP_INVALIDATE,
            'persona_id' => $token->persona_id,
            'token_id' => $token->id,
            'request_data' => ['motivo' => $motivo],
        ]);

        try {
            $respuesta = $this->pasarela->invalidarToken($token->token);
        } catch (PlacetoPayException $e) {
            $this->transacciones->marcarSinRespuesta($transaccion, $e->getMessage());
            AuditoriaPagos::registrar('token', $token->id, 'invalidacion_pendiente', null, null, ['motivo' => $motivo]);

            return false;
        }

        $this->transacciones->aplicarRespuesta($transaccion, $respuesta);

        if ($transaccion->estado !== TransaccionPago::ESTADO_APROBADO) {
            AuditoriaPagos::registrar('token', $token->id, 'invalidacion_rechazada', null, null, [
                'motivo' => $motivo, 'razon' => $respuesta->razon(), 'mensaje' => $respuesta->mensaje(),
            ]);

            return false;
        }

        $token->forceFill([
            'estado' => TokenPago::ESTADO_INVALIDADO,
            'invalidado_at' => Carbon::now(),
            'motivo_invalidacion' => mb_substr($motivo, 0, 150),
        ])->save();

        AuditoriaPagos::registrar('token', $token->id, 'invalidado', TokenPago::ESTADO_ACTIVO, TokenPago::ESTADO_INVALIDADO, ['motivo' => $motivo]);

        return true;
    }

    /**
     * Barrido de respaldo: da de baja en la pasarela todo token que sigue
     * activo sin nada por cobrar. Cubre las bajas que no se pudieron hacer en
     * su momento porque la pasarela no respondió (rechazo definitivo, fin del
     * débito, orden que no prosperó).
     *
     * "Nada por cobrar" = sin orden abierta, sin débito vigente con próximo
     * cobro y sin cobros programados o en proceso.
     */
    public function reintentarInvalidaciones(): int
    {
        $total = 0;

        $tokens = TokenPago::where('estado', TokenPago::ESTADO_ACTIVO)
            ->whereNotExists(function ($q) {
                $q->select(DB::raw(1))->from('ordenes_pago')
                    ->whereColumn('ordenes_pago.token_id', 'tokens_pago.id')
                    ->whereIn('ordenes_pago.estado', OrdenPago::ESTADOS_ABIERTOS);
            })
            ->whereNotExists(function ($q) {
                $q->select(DB::raw(1))->from('suscripciones')
                    ->whereColumn('suscripciones.token_id', 'tokens_pago.id')
                    ->whereIn('suscripciones.estado', Suscripcion::ESTADOS_VIGENTES)
                    ->whereNotNull('suscripciones.proximo_cobro');
            })
            ->whereNotExists(function ($q) {
                $q->select(DB::raw(1))->from('suscripcion_cobros')
                    ->join('suscripciones', 'suscripciones.id', '=', 'suscripcion_cobros.suscripcion_id')
                    ->whereColumn('suscripciones.token_id', 'tokens_pago.id')
                    ->whereIn('suscripcion_cobros.estado', [SuscripcionCobro::ESTADO_PROGRAMADO, SuscripcionCobro::ESTADO_EN_PROCESO]);
            })
            ->get();

        foreach ($tokens as $token) {
            if ($this->invalidarToken($token, 'Token sin cobros pendientes')) {
                $total++;
            }
        }

        return $total;
    }

    /** Si ya no queda nada por cobrar, el token deja de ser necesario. */
    private function liberarTokenSiTermino(?Suscripcion $suscripcion): void
    {
        if (! $suscripcion || $suscripcion->proximo_cobro !== null || ! $suscripcion->token) {
            return;
        }

        $pendientes = SuscripcionCobro::where('suscripcion_id', $suscripcion->id)
            ->whereIn('estado', [SuscripcionCobro::ESTADO_PROGRAMADO, SuscripcionCobro::ESTADO_EN_PROCESO])
            ->exists();

        if (! $pendientes) {
            $this->invalidarToken($suscripcion->token, 'No quedan cobros programados');
        }
    }

    /* =====================================================================
     | Utilidades
     | ================================================================== */

    /** Valor de la mensualidad del mes indicado según las tarifas contratadas. */
    public function valorMes(Suscripcion $suscripcion, int $mes): int
    {
        $tarifas = (array) $suscripcion->tarifas;

        return TarifaCalculator::valorParaMes(
            (array) ($tarifas['tramos'] ?? []),
            $mes,
            (int) ($tarifas['valor_base'] ?? 0)
        );
    }

    /** Un mes después de $fecha, anclado al día de cobro (31 → 28/30 → 31). */
    public function sumarMes(Carbon $fecha, int $diaCobro): Carbon
    {
        $siguiente = $fecha->copy()->startOfDay()->addMonthNoOverflow();

        return $siguiente->day(min(max(1, $diaCobro), $siguiente->daysInMonth));
    }

    private function motivoNoCobrable(SuscripcionCobro $cobro, ?Suscripcion $suscripcion): ?string
    {
        if (! $suscripcion) {
            return 'Suscripción inexistente';
        }

        if (! $suscripcion->token || ! $suscripcion->token->estaActivo()) {
            return 'La suscripción no tiene un medio de pago activo';
        }

        if ($cobro->concepto === SuscripcionCobro::CONCEPTO_MULTA) {
            return null;
        }

        if (! $suscripcion->esVigente()) {
            return 'La suscripción ya no está vigente';
        }

        if ($cobro->concepto === SuscripcionCobro::CONCEPTO_SEGURO && $cobro->numero_ciclo > 1 && $suscripcion->proximo_cobro === null) {
            return 'La suscripción termina antes de la renovación del seguro';
        }

        return null;
    }

    private function cambiarEstadoCobro(SuscripcionCobro $cobro, string $estado, ?string $mensaje, array $detalle = []): void
    {
        $anterior = $cobro->estado;
        $cobro->forceFill(['estado' => $estado, 'mensaje' => $mensaje ? mb_substr($mensaje, 0, 255) : null, 'proximo_intento' => null])->save();

        AuditoriaPagos::registrar('cobro', $cobro->id, $estado, $anterior, $estado, $detalle + ['mensaje' => $mensaje]);
    }

    /**
     * Referencia única por intento, solo letras y números, máx. 32
     * caracteres (requisito de la certificación). Ej.: VFS45M3I23F9A =
     * suscripción 45, mensualidad 3, intento 2, sufijo 3F9A.
     */
    private function referenciaCobro(SuscripcionCobro $cobro, int $intento): string
    {
        $letras = [
            SuscripcionCobro::CONCEPTO_MENSUALIDAD => 'M',
            SuscripcionCobro::CONCEPTO_SEGURO => 'S',
            SuscripcionCobro::CONCEPTO_MULTA => 'X',
        ];

        return 'VFS'.$cobro->suscripcion_id.$letras[$cobro->concepto].$cobro->numero_ciclo.'I'.$intento.$this->sufijoEntorno($cobro->suscripcion);
    }

    /**
     * Sufijo estable por suscripción: evita que dos bases de datos distintas
     * (pruebas, restauraciones) repitan la misma referencia en la pasarela.
     */
    private function sufijoEntorno(Suscripcion $suscripcion): string
    {
        return Str::upper(substr(str_replace('-', '', (string) $suscripcion->uuid), 0, 4));
    }

    private function descripcionCobro(SuscripcionCobro $cobro): string
    {
        $plan = $cobro->suscripcion->plan->nombre_plan;

        if ($cobro->concepto === SuscripcionCobro::CONCEPTO_SEGURO) {
            return 'VitalFut - Seguro ('.$plan.')';
        }

        if ($cobro->concepto === SuscripcionCobro::CONCEPTO_MULTA) {
            return 'VitalFut - Cancelación anticipada ('.$plan.')';
        }

        return 'VitalFut - '.$plan.' - mes '.$cobro->numero_ciclo;
    }

    /** "la mensualidad", "el seguro", "la multa de cancelación": para los correos. */
    private function nombreConcepto(SuscripcionCobro $cobro): string
    {
        $nombres = [
            SuscripcionCobro::CONCEPTO_MENSUALIDAD => 'la mensualidad',
            SuscripcionCobro::CONCEPTO_SEGURO => 'el seguro',
            SuscripcionCobro::CONCEPTO_MULTA => 'la multa de cancelación',
        ];

        return $nombres[$cobro->concepto] ?? $cobro->concepto;
    }

    private function textoTarjeta(Suscripcion $suscripcion): string
    {
        return $suscripcion->token ? 'tarjeta '.$suscripcion->token->descripcion : 'tarjeta';
    }
}
