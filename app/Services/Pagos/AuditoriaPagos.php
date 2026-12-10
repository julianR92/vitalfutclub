<?php

namespace App\Services\Pagos;

use App\Models\PagoAuditoria;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

/**
 * Rastro de auditoría de pagos (tabla pagos_auditoria, solo inserción) y
 * línea equivalente en el log `pagos`.
 */
class AuditoriaPagos
{
    /** @var string web | webhook | cron | admin | sistema */
    private static $origen = 'sistema';

    /** @var string|null */
    private static $ip;

    /** Lo fijan los puntos de entrada (controladores, comandos). */
    public static function contexto(string $origen, ?string $ip = null): void
    {
        self::$origen = $origen;
        self::$ip = $ip;
    }

    public static function origen(): string
    {
        return self::$origen;
    }

    /**
     * @param  string  $entidad  orden | suscripcion | cobro | token | transaccion | seguro
     */
    public static function registrar(string $entidad, $id, string $evento, ?string $anterior = null, ?string $nuevo = null, array $detalle = []): void
    {
        $detalle = Redactor::limpiar($detalle);

        try {
            PagoAuditoria::create([
                'entidad_tipo' => $entidad,
                'entidad_id' => (int) $id,
                'evento' => $evento,
                'estado_anterior' => $anterior,
                'estado_nuevo' => $nuevo,
                'detalle' => $detalle ?: null,
                'origen' => self::$origen,
                'user_id' => Auth::id(),
                'ip' => self::$ip,
            ]);
        } catch (\Throwable $e) {
            // La auditoría nunca debe tumbar un pago; queda al menos en el log.
            Log::channel('pagos')->error('No se pudo guardar la auditoría', ['error' => $e->getMessage()]);
        }

        Log::channel('pagos')->info("auditoria {$entidad}#{$id} {$evento}", array_filter([
            'de' => $anterior,
            'a' => $nuevo,
            'origen' => self::$origen,
        ]) + $detalle);
    }
}
