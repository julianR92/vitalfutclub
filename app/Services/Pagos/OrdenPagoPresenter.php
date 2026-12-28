<?php

namespace App\Services\Pagos;

use App\Models\OrdenPago;
use App\Models\SuscripcionCobro;
use App\Models\TransaccionPago;
use Carbon\Carbon;

/**
 * Lo que la landing puede ver de una orden. Sin datos personales, sin
 * mensajes internos y sin identificadores de base de datos.
 */
class OrdenPagoPresenter
{
    public static function paraLanding(OrdenPago $orden): array
    {
        $orden->loadMissing('plan', 'suscripcion.token', 'token');

        $estado = $orden->estado === OrdenPago::ESTADO_CREADA ? OrdenPago::ESTADO_PENDIENTE : $orden->estado;
        $aprobada = $orden->estado === OrdenPago::ESTADO_APROBADA;
        $plan = $orden->plan;

        $pago = TransaccionPago::where('orden_id', $orden->id)
            ->whereIn('operacion', [TransaccionPago::OP_SESION_PAGO, TransaccionPago::OP_COLLECT])
            ->orderByRaw("estado = 'aprobado' DESC")
            ->orderByDesc('id')
            ->first();

        $puedeContinuar = $orden->estado === OrdenPago::ESTADO_PENDIENTE
            && $orden->process_url
            && $orden->expira_en
            && $orden->expira_en->isFuture();

        $datos = [
            'orden' => $orden->uuid,
            'estado' => $estado,
            'es_final' => $orden->esFinal(),
            'tipo' => $orden->tipo,
            'mensaje' => self::mensaje($orden),
            // Matiz del estado sin crear estados nuevos: "cancelada_por_usuario"
            // cuando el pagador desistió en la pasarela.
            'detalle_estado' => self::detalleEstado($orden),
            'referencia' => $orden->referencia,
            'fecha' => optional($orden->resuelta_at ?: $orden->created_at)->toIso8601String(),
            'moneda' => $orden->moneda,
            'monto_total' => $orden->monto_total,
            'monto_cobrado' => $aprobada ? $orden->monto_total : 0,
            'plan' => $plan ? [
                'id' => $plan->id,
                'nombre_plan' => $plan->nombre_plan,
                'tipo_plan' => $plan->tipo_plan,
            ] : null,
            'pago' => $pago ? [
                'estado' => $pago->estado,
                'autorizacion' => $pago->autorizacion,
                // Mismo nombre que en "tarjeta inscrita" (la pasarela dice
                // "Master" en el pago y "Mastercard" en la tarjeta).
                'franquicia' => Franquicias::nombre($pago->franquicia, $pago->metodo_pago),
                'banco' => $pago->banco,
                'ultimos_digitos' => $pago->ultimos_digitos,
                'fecha' => optional($pago->fecha_aprobacion)->toIso8601String(),
            ] : null,
            'suscripcion' => null,
            'seguro' => [
                'incluido' => (bool) $orden->incluye_seguro,
                'valor' => $orden->incluye_seguro ? (int) $orden->condicion('seguro_valor', $plan ? $plan->seguro_valor : 0) : 0,
                'cobrado_en_este_pago' => $orden->monto_seguro > 0,
                'fecha_cobro' => null,
            ],
            'process_url' => $puedeContinuar ? $orden->process_url : null,
            'expira_en' => optional($orden->expira_en)->toIso8601String(),
            'puede_reintentar' => in_array($orden->estado, [OrdenPago::ESTADO_RECHAZADA, OrdenPago::ESTADO_EXPIRADA], true),
            // A dónde acudir por este pago (Panel → Empresa).
            'contacto' => ComercioPresenter::contacto(),
        ];

        if ($orden->esSuscripcion()) {
            $token = $orden->suscripcion ? $orden->suscripcion->token : $orden->token;
            $suscripcion = $orden->suscripcion;
            $siguiente = $suscripcion
                ? SuscripcionCobro::where('suscripcion_id', $suscripcion->id)
                    ->where('concepto', SuscripcionCobro::CONCEPTO_MENSUALIDAD)
                    ->where('estado', SuscripcionCobro::ESTADO_PROGRAMADO)
                    ->orderBy('fecha_programada')->first()
                : null;
            $seguro = $suscripcion
                ? SuscripcionCobro::where('suscripcion_id', $suscripcion->id)
                    ->where('concepto', SuscripcionCobro::CONCEPTO_SEGURO)
                    ->orderBy('numero_ciclo')->first()
                : null;

            $datos['suscripcion'] = [
                'activa' => (bool) $suscripcion,
                'tarjeta' => $token ? $token->descripcion : null,
                'proximo_cobro' => $siguiente ? $siguiente->fecha_programada->toDateString() : null,
                'valor_proximo_cobro' => $siguiente ? $siguiente->monto : null,
                'permanencia_hasta' => $suscripcion && $suscripcion->permanencia_hasta ? $suscripcion->permanencia_hasta->toDateString() : null,
            ];

            if ($seguro) {
                $datos['seguro']['fecha_cobro'] = $seguro->fecha_programada->toDateString();
            } elseif ($orden->incluye_seguro && $plan && ! $orden->esFinal()) {
                $datos['seguro']['fecha_cobro'] = Carbon::today()->addDays((int) $orden->condicion('seguro_dias_cobro', $plan->seguro_dias_cobro))->toDateString();
            }
        }

        return $datos;
    }

    /** Razón "?C" de la pasarela: el pagador canceló la sesión ("No deseo continuar"). */
    const RAZON_CANCELADA_POR_USUARIO = '?C';

    private static function detalleEstado(OrdenPago $orden): ?string
    {
        if ($orden->estado !== OrdenPago::ESTADO_RECHAZADA) {
            return null;
        }

        $cancelada = TransaccionPago::where('orden_id', $orden->id)
            ->whereIn('operacion', [TransaccionPago::OP_SESION_PAGO, TransaccionPago::OP_SESION_TOKEN])
            ->where('razon', self::RAZON_CANCELADA_POR_USUARIO)
            ->exists();

        return $cancelada ? 'cancelada_por_usuario' : null;
    }

    /** Mensaje para el cliente; los detalles internos se quedan en la auditoría. */
    private static function mensaje(OrdenPago $orden): string
    {
        switch ($orden->estado) {
            case OrdenPago::ESTADO_APROBADA:
                return $orden->esSuscripcion()
                    ? '¡Listo! Tu tarjeta quedó inscrita y tu plan ya está activo.'
                    : '¡Pago aprobado! Tu plan ya está activo.';
            case OrdenPago::ESTADO_RECHAZADA:
                return $orden->mensaje ?: 'El pago no fue aprobado. No se realizó ningún cargo.';
            case OrdenPago::ESTADO_EXPIRADA:
                return 'El tiempo para completar el pago terminó. Puedes intentarlo de nuevo.';
            case OrdenPago::ESTADO_ERROR:
                return 'Tu pago presentó una novedad. Nuestro equipo la está revisando y te contactará; no intentes pagar de nuevo por ahora.';
            case OrdenPago::ESTADO_PROCESANDO:
                // Plantilla de la guía de certificación: referencia, valor y contacto.
                return $orden->referencia
                    ? ComercioPresenter::mensajePagoPendiente([
                        'referencia' => $orden->referencia, 'monto' => $orden->monto_total, 'moneda' => $orden->moneda,
                    ]).' Te avisaremos por correo cuando termine.'
                    : 'Tu pago está siendo validado por la entidad financiera. Te avisaremos por correo cuando termine; no realices un nuevo pago.';
            default:
                return 'Estamos esperando la confirmación de tu pago.';
        }
    }
}
