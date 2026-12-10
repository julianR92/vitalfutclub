<?php

namespace App\Console\Commands;

use App\Models\SuscripcionCobro;
use App\Services\Pagos\AuditoriaPagos;
use App\Services\Pagos\SuscripcionService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Débito automático: cobra con la tarjeta tokenizada todo lo que vence hoy
 * (mensualidades, seguros, multas) y los reintentos programados.
 *
 * Debe correr ANTES de control:diario (que expira planes por fecha).
 */
class CobrarSuscripciones extends Command
{
    protected $signature = 'suscripciones:cobrar {--fecha= : Fecha a procesar (AAAA-MM-DD), por defecto hoy}';

    protected $description = 'Cobra las mensualidades, seguros y reintentos del débito automático que vencen hoy';

    public function handle(SuscripcionService $suscripciones): int
    {
        AuditoriaPagos::contexto('cron');

        try {
            $fecha = $this->option('fecha') ? Carbon::createFromFormat('Y-m-d', $this->option('fecha'))->startOfDay() : Carbon::today();
        } catch (\Throwable $e) {
            $this->error('Fecha inválida. Usa el formato AAAA-MM-DD.');

            return 1;
        }

        if ($fecha->isFuture()) {
            $this->error('No se pueden adelantar cobros de fechas futuras.');

            return 1;
        }

        $terminadas = $suscripciones->finalizarVencidas($fecha);
        $cobros = $suscripciones->cobrosExigibles($fecha);
        $conteo = ['aprobado' => 0, 'programado' => 0, 'fallido' => 0, 'en_proceso' => 0, 'cancelado' => 0];

        foreach ($cobros as $cobro) {
            try {
                $resultado = $suscripciones->procesarCobro($cobro);
                $estado = $resultado ? $resultado->estado : SuscripcionCobro::ESTADO_CANCELADO;
                $conteo[$estado] = ($conteo[$estado] ?? 0) + 1;
            } catch (\Throwable $e) {
                Log::channel('pagos')->error('[suscripciones:cobrar] error en cobro', ['cobro_id' => $cobro->id, 'error' => $e->getMessage()]);
                $this->error("Cobro {$cobro->id}: {$e->getMessage()}");
            }
        }

        $resumen = "[suscripciones:cobrar] {$fecha->toDateString()} | cobros: {$cobros->count()} | aprobados: {$conteo['aprobado']} | "
            ."rechazados con reintento: {$conteo['programado']} | fallidos definitivos: {$conteo['fallido']} | "
            ."sin respuesta: {$conteo['en_proceso']} | suscripciones terminadas: {$terminadas}";

        $this->info($resumen);
        Log::channel('pagos')->info($resumen);

        return 0;
    }
}
