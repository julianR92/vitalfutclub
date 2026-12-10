<?php

namespace App\Console\Commands;

use App\Models\OrdenPago;
use App\Models\SuscripcionCobro;
use App\Services\Pagos\AuditoriaPagos;
use App\Services\Pagos\ProcesadorPagos;
use App\Services\Pagos\SuscripcionService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Red de seguridad del webhook (PlacetoPay no reintenta sus notificaciones):
 * consulta en la pasarela todo lo que sigue sin estado final.
 */
class SondaPagos extends Command
{
    protected $signature = 'pagos:sonda';

    protected $description = 'Consulta en la pasarela las órdenes y cobros sin estado final y reintenta bajas de token pendientes';

    public function handle(ProcesadorPagos $procesador, SuscripcionService $suscripciones): int
    {
        AuditoriaPagos::contexto('cron');

        $resueltas = 0;
        $limite = Carbon::now()->subMinutes(2);

        // Se da un par de minutos al pagador antes de la primera consulta.
        $ordenes = OrdenPago::abiertas()
            ->where('created_at', '<=', $limite)
            ->where(function ($q) use ($limite) {
                $q->whereNull('ultima_consulta_at')->orWhere('ultima_consulta_at', '<=', $limite);
            })
            ->orderBy('id')
            ->limit(200)
            ->get();

        foreach ($ordenes as $orden) {
            try {
                if ($procesador->resolverOrden($orden)->esFinal()) {
                    $resueltas++;
                }
            } catch (\Throwable $e) {
                Log::channel('pagos')->error('[pagos:sonda] error en orden', ['orden_id' => $orden->id, 'error' => $e->getMessage()]);
            }
        }

        $cobros = SuscripcionCobro::where('estado', SuscripcionCobro::ESTADO_EN_PROCESO)->orderBy('id')->limit(200)->get();
        $cobrosResueltos = 0;

        foreach ($cobros as $cobro) {
            try {
                $resultado = $suscripciones->resolverCobroEnProceso($cobro);

                if ($resultado && $resultado->estado !== SuscripcionCobro::ESTADO_EN_PROCESO) {
                    $cobrosResueltos++;
                }
            } catch (\Throwable $e) {
                Log::channel('pagos')->error('[pagos:sonda] error en cobro', ['cobro_id' => $cobro->id, 'error' => $e->getMessage()]);
            }
        }

        $tokens = 0;

        try {
            $tokens = $suscripciones->reintentarInvalidaciones();
        } catch (\Throwable $e) {
            Log::channel('pagos')->error('[pagos:sonda] error invalidando tokens', ['error' => $e->getMessage()]);
        }

        // Se registra siempre, aunque no haya nada pendiente: la línea es la
        // constancia de que el cron corrió (el programador descarta la salida de consola).
        $resumen = "[pagos:sonda] órdenes revisadas: {$ordenes->count()} (finalizadas: {$resueltas}) | cobros en proceso: {$cobros->count()} (resueltos: {$cobrosResueltos}) | tokens dados de baja: {$tokens}";

        $this->info($resumen);
        Log::channel('pagos')->info($resumen);

        return 0;
    }
}
