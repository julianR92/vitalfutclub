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
 * con la tarjeta tokenizada, reintentos, baja por mora, cancelación y baja
 * del token.
 *
 * Modelo: cada mensualidad aprobada cierra el per_plan del periodo anterior
 * y abre uno nuevo (de la fecha de cobro a la siguiente).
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
     */
    public function procesarCobro(SuscripcionCobro $cobro): SuscripcionCobro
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

            $suscripcion = $cobro->suscripcion;
            $motivo = $this->motivoNoCobrable($cobro, $suscripcion);

            if ($motivo !== null) {
                $this->cambiarEstadoCobro($cobro, SuscripcionCobro::ESTADO_CANCELADO, $motivo);

                return $cobro;
            }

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
                'request_data' => ['reference' => $referencia, 'total' => $cobro->monto, 'concepto' => $cobro->concepto],
            ]);

            AuditoriaPagos::registrar('cobro', $cobro->id, 'intento_enviado', SuscripcionCobro::ESTADO_PROGRAMADO, SuscripcionCobro::ESTADO_EN_PROCESO, [
                'intento' => $intento, 'referencia' => $referencia, 'monto' => $cobro->monto,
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

    /** Envía el cobro con token y aplica el resultado. */
    private function enviarCobro(SuscripcionCobro $cobro, TransaccionPago $transaccion): SuscripcionCobro
    {
        $suscripcion = $cobro->suscripcion;

        try {
            $respuesta = $this->pasarela->cobrarConToken([
                'token' => $suscripcion->token->token,
                'referencia' => $transaccion->referencia,
                'descripcion' => $this->descripcionCobro($cobro),
                'total' => $cobro->monto,
                'pagador' => Pagador::desdePersona($suscripcion->persona),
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
        $this->transacciones->aplicarRespuesta($transaccion, $respuesta);

        if ($transaccion->estado === TransaccionPago::ESTADO_APROBADO) {
            return $this->cobroAprobado($cobro, $transaccion);
        }

        if ($transaccion->estado === TransaccionPago::ESTADO_RECHAZADO) {
            return $this->cobroRechazado($cobro, $transaccion);
        }

        // Pendiente en la pasarela: se consulta de nuevo con la sonda.
        AuditoriaPagos::registrar('cobro', $cobro->id, 'pendiente_en_pasarela', null, null, ['request_id' => $transaccion->request_id]);

        return $cobro;
    }

    private function cobroAprobado(SuscripcionCobro $cobro, TransaccionPago $transaccion): SuscripcionCobro
    {
        $suscripcion = $cobro->suscripcion;
        $perPlan = null;

        DB::transaction(function () use ($cobro, $transaccion, $suscripcion, &$perPlan) {
            $cobro->forceFill([
                'estado' => SuscripcionCobro::ESTADO_APROBADO,
                'aprobado_at' => Carbon::now(),
                'transaccion_id' => $transaccion->id,
                'proximo_intento' => null,
                'mensaje' => null,
            ])->save();

            if ($cobro->concepto === SuscripcionCobro::CONCEPTO_MENSUALIDAD) {
                $perPlan = $this->abrirNuevoPeriodo($suscripcion, $cobro);
                $transaccion->forceFill(['per_plan_id' => $perPlan->id])->save();
            } elseif ($cobro->concepto === SuscripcionCobro::CONCEPTO_SEGURO) {
                $this->registrarCobertura($suscripcion, $cobro);
            }
        });

        AuditoriaPagos::registrar('cobro', $cobro->id, 'aprobado', SuscripcionCobro::ESTADO_EN_PROCESO, SuscripcionCobro::ESTADO_APROBADO, [
            'concepto' => $cobro->concepto, 'ciclo' => $cobro->numero_ciclo, 'monto' => $cobro->monto,
            'intento' => $cobro->intentos, 'autorizacion' => $transaccion->autorizacion,
        ]);

        $persona = $suscripcion->persona;
        $plan = $suscripcion->plan;

        if ($perPlan) {
            try {
                $this->ventas->emitirFactura($perPlan, [
                    'concepto' => $plan->nombre_plan.' - mes '.$cobro->numero_ciclo.' (débito automático)',
                    'valor_unitario' => $cobro->monto,
                ]);
            } catch (\Throwable $e) {
                Log::channel('pagos')->error('Cobro aprobado sin factura', ['per_plan_id' => $perPlan->id, 'error' => $e->getMessage()]);
            }
        } elseif ($cobro->concepto === SuscripcionCobro::CONCEPTO_SEGURO) {
            $this->notificador->avisar($persona, 'Pago de seguro VitalFut', $persona->nombres.', registramos el pago de tu seguro por '
                .NotificadorPagos::pesos($cobro->monto).' con tu tarjeta inscrita. Vigencia hasta '.optional($cobro->periodo_hasta)->toDateString().'.');
        } else {
            $this->notificador->avisar($persona, 'Pago registrado VitalFut', $persona->nombres.', registramos un cobro por '
                .NotificadorPagos::pesos($cobro->monto).' ('.$cobro->concepto.') con tu tarjeta inscrita.');
        }

        $this->liberarTokenSiTermino($suscripcion->fresh());

        return $cobro;
    }

    private function cobroRechazado(SuscripcionCobro $cobro, TransaccionPago $transaccion): SuscripcionCobro
    {
        $suscripcion = $cobro->suscripcion;
        $persona = $suscripcion->persona;
        $plan = $suscripcion->plan;
        $maximo = (int) config('pagos.reintentos_max', 3);
        $agotado = $cobro->intentos >= $maximo;

        if (! $agotado) {
            $proximo = Carbon::today()->addDays((int) config('pagos.reintento_intervalo_dias', 1));

            DB::transaction(function () use ($cobro, $transaccion, $suscripcion, $proximo) {
                $cobro->forceFill([
                    'estado' => SuscripcionCobro::ESTADO_PROGRAMADO,
                    'proximo_intento' => $proximo->toDateString(),
                    'mensaje' => $transaccion->mensaje,
                ])->save();

                if ($cobro->esMensualidad() && $suscripcion->estado === Suscripcion::ESTADO_ACTIVA) {
                    $suscripcion->forceFill(['estado' => Suscripcion::ESTADO_EN_MORA])->save();
                    AuditoriaPagos::registrar('suscripcion', $suscripcion->id, 'en_mora', Suscripcion::ESTADO_ACTIVA, Suscripcion::ESTADO_EN_MORA, ['cobro_id' => $cobro->id]);
                }
            });

            AuditoriaPagos::registrar('cobro', $cobro->id, 'rechazado_reintento', SuscripcionCobro::ESTADO_EN_PROCESO, SuscripcionCobro::ESTADO_PROGRAMADO, [
                'intento' => $cobro->intentos, 'maximo' => $maximo, 'razon' => $transaccion->razon,
                'mensaje' => $transaccion->mensaje, 'proximo_intento' => $proximo->toDateString(),
            ]);

            if ($cobro->esMensualidad()) {
                $this->notificador->avisar($persona, 'No pudimos cobrar tu plan VitalFut', $persona->nombres.', no fue posible realizar el cobro de tu plan '
                    .strtoupper($plan->nombre_plan).' por '.NotificadorPagos::pesos($cobro->monto).' (intento '.$cobro->intentos.' de '.$maximo.'). '
                    .'Motivo: '.rtrim($transaccion->mensaje ?: 'el banco no autorizó el cobro', '.').'. '
                    .'Volveremos a intentarlo el '.$proximo->toDateString().'. Revisa tu '.$this->textoTarjeta($suscripcion).'; '
                    .'si los '.$maximo.' intentos fallan tu plan se dará de baja.');
            }

            return $cobro;
        }

        $this->cambiarEstadoCobro($cobro, SuscripcionCobro::ESTADO_FALLIDO, $transaccion->mensaje, [
            'intento' => $cobro->intentos, 'razon' => $transaccion->razon,
        ]);

        if ($cobro->esMensualidad()) {
            $this->darDeBaja($suscripcion, Suscripcion::BAJA_MORA, 'Cobro de la mensualidad '.$cobro->numero_ciclo.' rechazado '.$cobro->intentos.' veces');
        } else {
            $this->notificador->avisarAdmin('Cobro de '.$cobro->concepto.' fallido', 'No fue posible cobrar '.$cobro->concepto.' por '
                .NotificadorPagos::pesos($cobro->monto).' a '.$persona->nombres.' '.$persona->apellidos.' (documento '.$persona->documento.') tras '
                .$cobro->intentos.' intentos. El plan continúa activo; el cobro debe gestionarse manualmente.');
            $this->liberarTokenSiTermino($suscripcion->fresh());
        }

        return $cobro;
    }

    /** Cierra el periodo anterior y abre el per_plan del ciclo recién pagado. */
    private function abrirNuevoPeriodo(Suscripcion $suscripcion, SuscripcionCobro $cobro): PerPLanes
    {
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
     * no hay más cobros (duración cumplida o cancelación en firme).
     */
    private function programarSiguienteMensualidad(Suscripcion $suscripcion): ?SuscripcionCobro
    {
        $siguiente = $suscripcion->ciclo_actual + 1;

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
     * el token (mora o decisión administrativa).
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

            SuscripcionCobro::where('suscripcion_id', $suscripcion->id)
                ->where('estado', SuscripcionCobro::ESTADO_PROGRAMADO)
                ->update(['estado' => SuscripcionCobro::ESTADO_CANCELADO, 'mensaje' => 'Suscripción dada de baja']);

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
        $texto = $motivo === Suscripcion::BAJA_MORA
            ? $persona->nombres.', después de '.config('pagos.reintentos_max', 3).' intentos no fue posible cobrar tu plan '.strtoupper($plan->nombre_plan)
                .'. El plan fue dado de baja y eliminamos los datos de tu tarjeta. Puedes inscribirte de nuevo cuando quieras.'
            : $persona->nombres.', tu plan '.strtoupper($plan->nombre_plan).' con débito automático fue dado de baja y eliminamos los datos de tu tarjeta. No se harán más cobros.';

        $this->notificador->avisar($persona, 'Baja de tu plan VitalFut', $texto);

        return $suscripcion;
    }

    /**
     * Cancelación solicitada por el cliente o por administración. Aplica la
     * política de preaviso / permanencia: se cobran las mensualidades
     * anteriores a la fecha efectiva y el servicio va hasta el final del
     * último periodo pagado.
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

        DB::transaction(function () use ($suscripcion, $evaluacion, $observacion, $userId, $motivo) {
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
                ->where('estado', SuscripcionCobro::ESTADO_PROGRAMADO)
                ->first();

            // La mensualidad que cae en o después de la fecha efectiva ya no se cobra.
            if ($pendiente && $pendiente->fecha_programada->gte($evaluacion['fecha_efectiva'])) {
                $pendiente->forceFill(['estado' => SuscripcionCobro::ESTADO_CANCELADO, 'mensaje' => 'Cancelación de la suscripción'])->save();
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
        $this->notificador->avisar($persona, 'Cancelación de tu débito automático VitalFut', $persona->nombres.', registramos la cancelación de tu plan '
            .strtoupper($suscripcion->plan->nombre_plan).'. '
            .($suscripcion->proximo_cobro
                ? 'Por el preaviso de '.$evaluacion['preaviso_dias'].' días se realizará todavía el cobro programado para el '.$suscripcion->proximo_cobro->toDateString().'.'
                : 'No se realizarán más cobros y podrás entrenar hasta el '.optional($suscripcion->fecha_fin)->toDateString().'.'));

        $this->liberarTokenSiTermino($suscripcion);

        return $evaluacion;
    }

    /**
     * Cierra las suscripciones cuyo servicio ya terminó (último mes del plan
     * o cancelación en firme) y da de baja sus tokens.
     */
    public function finalizarVencidas(?Carbon $hoy = null): int
    {
        $hoy = ($hoy ?: Carbon::today())->toDateString();
        $total = 0;

        $vencidas = Suscripcion::vigentes()
            ->whereNull('proximo_cobro')
            ->whereNotNull('fecha_fin')
            ->whereDate('fecha_fin', '<', $hoy)
            ->get();

        foreach ($vencidas as $suscripcion) {
            $anterior = $suscripcion->estado;
            $nuevo = $anterior === Suscripcion::ESTADO_CANCELACION_PROGRAMADA
                ? Suscripcion::ESTADO_CANCELADA
                : Suscripcion::ESTADO_FINALIZADA;

            DB::transaction(function () use ($suscripcion, $nuevo) {
                $suscripcion->forceFill([
                    'estado' => $nuevo,
                    'motivo_baja' => $suscripcion->motivo_baja ?: Suscripcion::BAJA_FIN_PLAN,
                ])->save();

                PerPLanes::where('suscripcion_id', $suscripcion->id)
                    ->where('estado', PerPLanes::ESTADO_ACTIVO)
                    ->update(['estado' => 0]);

                SuscripcionCobro::where('suscripcion_id', $suscripcion->id)
                    ->where('estado', SuscripcionCobro::ESTADO_PROGRAMADO)
                    ->update(['estado' => SuscripcionCobro::ESTADO_CANCELADO, 'mensaje' => 'Suscripción terminada']);
            });

            AuditoriaPagos::registrar('suscripcion', $suscripcion->id, 'terminada', $anterior, $nuevo, ['fecha_fin' => $suscripcion->fecha_fin->toDateString()]);

            if ($suscripcion->token) {
                $this->invalidarToken($suscripcion->token, 'Fin de la suscripción');
            }

            $total++;
        }

        return $total;
    }

    /**
     * Motivo por el que el plan de esta suscripción NO se puede congelar
     * ahora, o null si se puede.
     *
     * Congelar corre la fecha del próximo cobro. Si ese cobro ya está en
     * marcha (rechazado y en reintento, o enviado y sin respuesta) no se
     * puede mover, y si hay una cancelación registrada el corrimiento
     * cambiaría qué cobros caen antes de la fecha efectiva.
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
                        $q2->where('estado', SuscripcionCobro::ESTADO_PROGRAMADO)->where('intentos', '>', 0);
                    });
            })
            ->first();

        if ($enCurso && $enCurso->estado === SuscripcionCobro::ESTADO_EN_PROCESO) {
            return 'tiene un cobro enviado a la pasarela que aún no tiene respuesta';
        }

        if ($enCurso || $suscripcion->estado === Suscripcion::ESTADO_EN_MORA) {
            return 'tiene un cobro rechazado en reintento (mora)';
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
     * Reintenta la baja de tokens que quedaron activos sin nada que los
     * respalde (suscripción terminada u orden que no prosperó).
     */
    public function reintentarInvalidaciones(): int
    {
        $total = 0;

        $tokens = TokenPago::where('estado', TokenPago::ESTADO_ACTIVO)
            ->whereNotExists(function ($q) {
                $q->select(DB::raw(1))->from('suscripciones')
                    ->whereColumn('suscripciones.token_id', 'tokens_pago.id')
                    ->whereIn('suscripciones.estado', Suscripcion::ESTADOS_VIGENTES);
            })
            ->whereNotExists(function ($q) {
                $q->select(DB::raw(1))->from('ordenes_pago')
                    ->whereColumn('ordenes_pago.token_id', 'tokens_pago.id')
                    ->whereIn('ordenes_pago.estado', OrdenPago::ESTADOS_ABIERTOS);
            })
            ->get();

        foreach ($tokens as $token) {
            if ($this->invalidarToken($token, 'Token sin suscripción vigente')) {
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

    /** Referencia única por intento, máx. 32 caracteres. Ej.: VFS45-M3-I2 */
    private function referenciaCobro(SuscripcionCobro $cobro, int $intento): string
    {
        $letras = [
            SuscripcionCobro::CONCEPTO_MENSUALIDAD => 'M',
            SuscripcionCobro::CONCEPTO_SEGURO => 'S',
            SuscripcionCobro::CONCEPTO_MULTA => 'X',
        ];

        return 'VFS'.$cobro->suscripcion_id.'-'.$letras[$cobro->concepto].$cobro->numero_ciclo.'-I'.$intento.'-'.$this->sufijoEntorno($cobro->suscripcion);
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

    private function textoTarjeta(Suscripcion $suscripcion): string
    {
        return $suscripcion->token ? 'tarjeta '.$suscripcion->token->descripcion : 'tarjeta';
    }
}
