<?php

namespace App\Services\Pagos;

use App\Models\OrdenPago;
use App\Models\PerPLanes;
use App\Models\Persona;
use App\Models\Suscripcion;
use Carbon\Carbon;

/**
 * Regla "una persona, un plan": antes de vender se verifica por cédula que
 * no haya plan activo, débito automático vigente ni un pago en curso.
 */
class ElegibilidadService
{
    const PLAN_ACTIVO = 'plan_activo';
    const SUSCRIPCION_ACTIVA = 'suscripcion_activa';
    const PAGO_PENDIENTE = 'pago_pendiente';

    /**
     * Motivo por el que NO se puede vender un plan a este documento, o null
     * si se puede.
     *
     * Con un pago en curso el bloqueo trae además `pago_pendiente`
     * {referencia, monto, moneda, fecha} para identificarle la transacción al
     * cliente (guía de certificación de la pasarela).
     *
     * @return array|null ['codigo' => string, 'mensaje' => string, 'pago_pendiente' => ?array]
     */
    public function bloqueoPorDocumento(string $documento, ?int $ignorarOrdenId = null): ?array
    {
        $persona = Persona::where('documento', $documento)->first();

        if ($persona) {
            $bloqueo = $this->bloqueoPorPersona($persona->id);

            if ($bloqueo) {
                return $bloqueo;
            }
        }

        $ordenAbierta = OrdenPago::abiertas()
            ->where('documento', $documento)
            ->when($ignorarOrdenId, function ($q) use ($ignorarOrdenId) {
                $q->where('id', '!=', $ignorarOrdenId);
            })
            ->where(function ($q) {
                // Una orden "creada"/"pendiente" ya vencida no bloquea: el
                // pagador no terminó y puede volver a intentarlo.
                $q->where('estado', OrdenPago::ESTADO_PROCESANDO)
                    ->orWhereNull('expira_en')
                    ->orWhere('expira_en', '>', Carbon::now());
            })
            ->orderByDesc('id')
            ->first();

        if ($ordenAbierta) {
            // Referencia y valor de la orden: no son datos personales.
            $pago = [
                'referencia' => $ordenAbierta->referencia,
                'monto' => (int) $ordenAbierta->monto_total,
                'moneda' => $ordenAbierta->moneda ?: config('placetopay.moneda', 'COP'),
                'fecha' => optional($ordenAbierta->created_at)->toIso8601String(),
            ];

            return [
                'codigo' => self::PAGO_PENDIENTE,
                'mensaje' => $ordenAbierta->referencia
                    ? ComercioPresenter::mensajePagoPendiente($pago)
                    : 'Ya hay un pago en proceso para este documento. Espera unos minutos a que termine antes de intentar de nuevo.',
                'pago_pendiente' => $ordenAbierta->referencia ? $pago : null,
            ];
        }

        return null;
    }

    /** @return array|null ['codigo' => string, 'mensaje' => string] */
    public function bloqueoPorPersona(int $personaId): ?array
    {
        if (PerPLanes::where('persona_id', $personaId)->where('estado', PerPLanes::ESTADO_ACTIVO)->exists()) {
            return [
                'codigo' => self::PLAN_ACTIVO,
                'mensaje' => 'Este documento ya tiene un plan activo.',
            ];
        }

        if (Suscripcion::where('persona_id', $personaId)->vigentes()->exists()) {
            return [
                'codigo' => self::SUSCRIPCION_ACTIVA,
                'mensaje' => 'Este documento ya tiene un débito automático vigente.',
            ];
        }

        return null;
    }
}
