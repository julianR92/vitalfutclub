<?php

namespace App\Services\Pagos;

use App\Models\Suscripcion;
use Carbon\Carbon;

/**
 * Política de cancelación del débito automático.
 *
 * Reglas implementadas (los valores salen de la suscripción, copiados del
 * plan al contratar; hoy la multa es 0 porque la política comercial aún no
 * está definida):
 *
 *  - Preaviso: la cancelación surte efecto `preaviso_cancelacion_dias` días
 *    después de pedirla. Las mensualidades programadas ANTES de esa fecha
 *    se cobran; las posteriores se anulan.
 *  - Permanencia: si se cancela antes de `permanencia_hasta` aplica la multa
 *    `multa_cancelacion_valor`.
 *
 * Cuando se defina la política basta con cambiar los valores del plan o
 * este método; el resto del sistema solo consume el resultado.
 */
class PoliticaCancelacion
{
    /**
     * @return array [
     *   'fecha_solicitud' => Carbon,
     *   'fecha_efectiva' => Carbon,        // desde aquí no se programan más cobros
     *   'preaviso_dias' => int,
     *   'dentro_de_permanencia' => bool,
     *   'permanencia_hasta' => Carbon|null,
     *   'multa' => int,
     * ]
     */
    public function evaluar(Suscripcion $suscripcion, ?Carbon $fechaSolicitud = null, bool $sinPreaviso = false): array
    {
        $solicitud = ($fechaSolicitud ?: Carbon::today())->copy()->startOfDay();
        $preaviso = $sinPreaviso ? 0 : max(0, (int) $suscripcion->preaviso_cancelacion_dias);
        $efectiva = $solicitud->copy()->addDays($preaviso);

        $permanenciaHasta = $suscripcion->permanencia_hasta
            ? Carbon::parse($suscripcion->permanencia_hasta)->startOfDay()
            : null;

        $dentroDePermanencia = $permanenciaHasta !== null && $efectiva->lt($permanenciaHasta);

        return [
            'fecha_solicitud' => $solicitud,
            'fecha_efectiva' => $efectiva,
            'preaviso_dias' => $preaviso,
            'dentro_de_permanencia' => $dentroDePermanencia,
            'permanencia_hasta' => $permanenciaHasta,
            'multa' => $dentroDePermanencia ? max(0, (int) $suscripcion->multa_cancelacion_valor) : 0,
        ];
    }
}
