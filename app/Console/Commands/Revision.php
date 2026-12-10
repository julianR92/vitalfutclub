<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Models\PerPLanes;
use App\Models\Suscripcion;
use App\Models\Ingreso as Registro;
use App\Models\Persona as Usuarios;
use App\Models\Plan as Planes;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use App\Mail\Notificaciones;
use Carbon\Carbon;

class Revision extends Command
{
    protected $signature = 'control:diario';

    protected $description = 'Este comando se ejecuta para realizar la revision diaria de los planes';

    public function __construct()
    {
        parent::__construct();
    }

    public function handle()
    {
        $this->info('[control:diario] Iniciando revision diaria - ' . now());
        Log::info('[control:diario] Iniciando revision diaria');

        try {
            // Reconecta por si el hosting cerró la conexión inactiva; nunca
            // dentro de una transacción abierta (se perdería).
            if (DB::transactionLevel() === 0) {
                DB::reconnect();
            }
            $this->info('[control:diario] Conexion a base de datos establecida');
        } catch (\Exception $e) {
            $this->error('[control:diario] ERROR al conectar a la base de datos: ' . $e->getMessage());
            Log::error('[control:diario] ERROR al conectar a la base de datos', ['error' => $e->getMessage()]);
            return 1;
        }

        // --- REVISION DE PLANES ---
        try {
            $perplanes = Perplanes::where('estado', 1)->get();
            $this->info("[control:diario] Planes activos encontrados: {$perplanes->count()}");

            foreach ($perplanes as $perplan) {
                try {
                    $plan    = Planes::findOrFail($perplan->plan_id);
                    $persona = Usuarios::findOrFail($perplan->persona_id);
                    $count   = Registro::where('per_plan_id', $perplan->id)->count();
                    $resta   = $perplan->numero_clase - $count;

                    $this->line("[control:diario] Procesando perplan ID {$perplan->id} | Persona: {$persona->nombres} | Resta: {$resta} | Fin: {$perplan->fecha_fin}");

                    // Débito automático que sigue cobrando: la renovación o la baja por
                    // mora la decide suscripciones:cobrar, no el vencimiento por fecha.
                    $renovacionAutomatica = $perplan->suscripcion_id
                        && Suscripcion::where('id', $perplan->suscripcion_id)->vigentes()->whereNotNull('proximo_cobro')->exists();

                    if (! $renovacionAutomatica && $perplan->fecha_fin == date('Y-m-d')) {
                        $detalleCorreo = [
                            'nombres'        => $persona->nombres . ' ' . $persona->apellidos,
                            'documento'      => $persona->documento,
                            'Subject'        => 'Notificacion VitaLFut',
                            'adjunto'        => 'NO',
                            'numero_factura' => null,
                            'mensaje'        => $persona->nombres . ' Te recordamos que tienes el plan: ' . strtoupper($plan->nombre_plan) . ' activo hasta el dia de ' . $perplan->fecha_fin . ' (hoy)  recomendamos actualizar tu plan para que sigas entrenando con nosotros',
                        ];
                        $destinatarios = [config('pagos.correo_admin'), $persona->correo];
                        Mail::to($destinatarios)->queue(new Notificaciones($detalleCorreo));
                        $this->info("[control:diario] Correo vencimiento enviado a {$persona->correo}");
                        Log::info("[control:diario] Correo vencimiento - perplan ID {$perplan->id}", ['correo' => $persona->correo]);
                    }

                    if ($resta == 1) {
                        $detalleCorreo = [
                            'nombres'        => $persona->nombres . ' ' . $persona->apellidos,
                            'documento'      => $persona->documento,
                            'Subject'        => 'Notificacion VitaLFut',
                            'adjunto'        => 'NO',
                            'numero_factura' => null,
                            'mensaje'        => $persona->nombres . ' Te recordamos que tienes el plan: ' . strtoupper($plan->nombre_plan) . ' en el cual ya has asistido ha : ' . strtoupper($count) . ' clases de las ' . strtoupper($perplan->numero_clase) . ' que tenias disponibles, recomendamos actualizar tu plan para que sigas entrenando con nosotros',
                        ];
                        $destinatarios = [config('pagos.correo_admin'), $persona->correo];
                        Mail::to($destinatarios)->queue(new Notificaciones($detalleCorreo));
                        $this->info("[control:diario] Correo ultima clase enviado a {$persona->correo}");
                        Log::info("[control:diario] Correo ultima clase - perplan ID {$perplan->id}", ['correo' => $persona->correo]);
                    }

                    if (! $renovacionAutomatica && date('Y-m-d') > $perplan->fecha_fin) {
                        $updatePer         = Perplanes::findOrFail($perplan->id);
                        $updatePer->estado = 0;
                        $updatePer->save();
                        $this->info("[control:diario] Perplan ID {$perplan->id} desactivado por fecha vencida");
                        Log::info("[control:diario] Perplan desactivado por fecha", ['perplan_id' => $perplan->id]);
                    }

                    if ($resta <= 0) {
                        $updatePer         = Perplanes::findOrFail($perplan->id);
                        $updatePer->estado = 0;
                        $updatePer->save();
                        $this->info("[control:diario] Perplan ID {$perplan->id} desactivado por clases agotadas");
                        Log::info("[control:diario] Perplan desactivado por clases agotadas", ['perplan_id' => $perplan->id]);
                    }
                } catch (\Exception $e) {
                    $this->error("[control:diario] ERROR en perplan ID {$perplan->id}: " . $e->getMessage());
                    Log::error("[control:diario] ERROR en perplan ID {$perplan->id}", ['error' => $e->getMessage()]);
                }
            }
        } catch (\Exception $e) {
            $this->error('[control:diario] ERROR en revision de planes: ' . $e->getMessage());
            Log::error('[control:diario] ERROR en revision de planes', ['error' => $e->getMessage()]);
        }

        // --- FUNCION DE CUMPLEAÑOS ---
        try {
            $hoy      = date('d-m');
            $festejo  = [];
            $clientes = Usuarios::all();

            foreach ($clientes as $cliente) {
                if ($cliente->fecha_nacimiento) {
                    $fecha_format = Carbon::parse($cliente->fecha_nacimiento)->format('d-m');
                    if ($hoy == $fecha_format) {
                        $edad      = Carbon::parse($cliente->fecha_nacimiento)->age;
                        $festejo[] = [
                            'nombres' => $cliente->nombres . ' ' . $cliente->apellidos,
                            'edad'    => $edad,
                        ];
                    }
                }
            }

            if ($festejo) {
                $detalleCorreo = [
                    'nombres'        => $festejo,
                    'documento'      => null,
                    'Subject'        => 'Cumpleaños VitaLFut',
                    'adjunto'        => 'NO',
                    'numero_factura' => null,
                    'mensaje'        => 'BIRTHDAY',
                ];
                Mail::to([config('pagos.correo_admin')])->queue(new Notificaciones($detalleCorreo));
                $this->info('[control:diario] Correo cumpleaños enviado - ' . count($festejo) . ' cumpleañero(s)');
                Log::info('[control:diario] Correo cumpleaños enviado', ['cantidad' => count($festejo)]);
            } else {
                $this->line('[control:diario] Sin cumpleaños hoy');
            }
        } catch (\Exception $e) {
            $this->error('[control:diario] ERROR en cumpleaños: ' . $e->getMessage());
            Log::error('[control:diario] ERROR en cumpleaños', ['error' => $e->getMessage()]);
        }

        $this->info('[control:diario] Revision finalizada - ' . now());
        Log::info('[control:diario] Revision finalizada');

        return 0;
    }
}
