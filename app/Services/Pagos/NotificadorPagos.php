<?php

namespace App\Services\Pagos;

use App\Mail\Notificaciones;
use App\Models\Persona;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Avisos por correo de pagos y débito automático. Reutiliza la plantilla
 * existente (App\Mail\Notificaciones, mensaje de texto libre).
 *
 * Un fallo de correo nunca debe revertir ni bloquear un pago: se registra y
 * se sigue.
 */
class NotificadorPagos
{
    public function avisar(?Persona $persona, string $asunto, string $mensaje, bool $copiaAdmin = true): void
    {
        $destinatarios = array_values(array_unique(array_filter([
            $copiaAdmin ? config('pagos.correo_admin') : null,
            $persona ? $persona->correo : null,
        ])));

        if (empty($destinatarios)) {
            return;
        }

        try {
            Mail::to($destinatarios)->queue(new Notificaciones([
                'nombres' => $persona ? trim($persona->nombres.' '.$persona->apellidos) : 'Administración',
                'documento' => $persona ? $persona->documento : null,
                'Subject' => $asunto,
                'adjunto' => 'NO',
                'numero_factura' => null,
                'mensaje' => $mensaje,
            ]));
        } catch (\Throwable $e) {
            Log::channel('pagos')->error('No se pudo enviar el aviso de pago', [
                'asunto' => $asunto,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Aviso a un correo que todavía no es una persona del sistema (quien
     * inició una compra en la web y aún no es cliente). Sin copia a
     * administración: el estado de la orden ya se ve en el panel.
     */
    public function avisarCorreo(string $correo, ?string $nombre, string $asunto, string $mensaje, ?string $documento = null): void
    {
        try {
            Mail::to($correo)->queue(new Notificaciones([
                'nombres' => $nombre ?: 'Cliente',
                'documento' => $documento,
                'Subject' => $asunto,
                'adjunto' => 'NO',
                'numero_factura' => null,
                'mensaje' => $mensaje,
            ]));
        } catch (\Throwable $e) {
            Log::channel('pagos')->error('No se pudo enviar el aviso de pago', [
                'asunto' => $asunto,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /** Aviso solo para administración (incidencias que requieren revisión). */
    public function avisarAdmin(string $asunto, string $mensaje): void
    {
        $this->avisar(null, $asunto, $mensaje, true);
    }

    public static function pesos($valor): string
    {
        return '$'.number_format((float) $valor, 0, ',', '.');
    }
}
