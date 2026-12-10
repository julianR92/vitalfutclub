<?php

namespace App\Console\Commands;

use App\Models\Suscripcion;
use App\Models\SuscripcionCobro;
use App\Models\TokenPago;
use App\Services\Pagos\AuditoriaPagos;
use App\Services\Pagos\NotificadorPagos;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Avisos previos del débito automático: próximo cobro y tarjeta por vencer.
 * Se compara contra una fecha exacta, así cada aviso sale una sola vez.
 */
class AvisosSuscripciones extends Command
{
    protected $signature = 'suscripciones:avisos';

    protected $description = 'Avisa por correo el próximo cobro del débito automático y las tarjetas próximas a vencer';

    public function handle(NotificadorPagos $notificador): int
    {
        AuditoriaPagos::contexto('cron');

        $dias = (int) config('pagos.aviso_dias_antes', 3);
        $avisos = 0;

        if ($dias > 0) {
            $fecha = Carbon::today()->addDays($dias)->toDateString();

            $cobros = SuscripcionCobro::with('suscripcion.persona', 'suscripcion.plan', 'suscripcion.token')
                ->where('estado', SuscripcionCobro::ESTADO_PROGRAMADO)
                ->where('intentos', 0)
                ->whereDate('fecha_programada', $fecha)
                ->get();

            foreach ($cobros as $cobro) {
                $suscripcion = $cobro->suscripcion;

                if (! $suscripcion || ! $suscripcion->esVigente() || ! $suscripcion->persona) {
                    continue;
                }

                $persona = $suscripcion->persona;
                $concepto = $cobro->concepto === SuscripcionCobro::CONCEPTO_SEGURO
                    ? 'el seguro'
                    : 'la mensualidad de tu plan '.strtoupper($suscripcion->plan->nombre_plan);
                $tarjeta = $suscripcion->token ? ' a tu '.$suscripcion->token->descripcion : '';

                $notificador->avisar($persona, 'Próximo cobro VitalFut', $persona->nombres.', el '.$fecha.' cobraremos '.$concepto.' por '
                    .NotificadorPagos::pesos($cobro->monto).$tarjeta.'. Verifica que tenga cupo disponible.', false);
                $avisos++;
            }
        }

        // Tarjetas que vencen en 30 días con suscripción vigente.
        $vence = Carbon::today()->addDays(30)->toDateString();
        $tarjetas = 0;

        $suscripciones = Suscripcion::with('persona', 'token')
            ->vigentes()
            ->whereNotNull('proximo_cobro')
            ->whereHas('token', function ($q) use ($vence) {
                $q->where('estado', TokenPago::ESTADO_ACTIVO)->whereDate('valido_hasta', $vence);
            })
            ->get();

        foreach ($suscripciones as $suscripcion) {
            $persona = $suscripcion->persona;
            $notificador->avisar($persona, 'Tu tarjeta está por vencer - VitalFut', $persona->nombres.', la '.$suscripcion->token->descripcion
                .' inscrita para tu débito automático vence el '.$vence.'. Contáctanos para actualizarla y evitar que tu plan se suspenda.');
            $tarjetas++;
        }

        // Se registra siempre, aunque no haya avisos: la línea es la constancia
        // de que el cron corrió (el programador descarta la salida de consola).
        $resumen = '[suscripciones:avisos] '.Carbon::today()->toDateString()." | avisos de próximo cobro: {$avisos} | tarjetas por vencer: {$tarjetas}";

        $this->info($resumen);
        Log::channel('pagos')->info($resumen);

        return 0;
    }
}
