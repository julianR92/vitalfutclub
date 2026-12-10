<?php

namespace App\Services\Ventas;

use App\Mail\Notificaciones;
use App\Models\Empresa;
use App\Models\Factura;
use App\Models\PerPLanes;
use App\Models\Persona;
use App\Models\Plan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use PDF;

/**
 * Registro de un plan vendido (per_planes) con su factura PDF y su correo.
 *
 * Es la única implementación de la venta: la usan el panel
 * (Livewire\PerPlanes\Modal), los pagos únicos de la web y cada mensualidad
 * aprobada del débito automático.
 */
class VentaPlanService
{
    /**
     * Venta de un plan de pago único con las reglas del panel:
     * fecha_fin = fecha_inicio + cantidad × numero_dias;
     * clases = cantidad × numero_clases; total = cantidad × precio_final.
     */
    public function venderPagoUnico(Persona $persona, Plan $plan, int $sedeId, string $fechaInicio, int $cantidad = 1, array $extra = []): PerPLanes
    {
        $dias = $cantidad * (int) $plan->numero_dias;

        return $this->registrar(array_merge([
            'persona_id' => $persona->id,
            'plan_id' => $plan->id,
            'sede_id' => $sedeId,
            'fecha_inicio' => $fechaInicio,
            'fecha_fin' => date('Y-m-d', strtotime($fechaInicio.' +'.$dias.' day')),
            'numero_clase' => $cantidad * (int) $plan->numero_clases,
            'cantidad_plan' => $cantidad,
            'total_plan' => (int) round($cantidad * $plan->precio_final),
            'observacion' => 'Asignacion Inicial',
        ], $extra));
    }

    /**
     * Crea el per_plan activo. No genera factura ni correo (ver emitirFactura).
     *
     * Claves: persona_id, plan_id, sede_id, fecha_inicio, fecha_fin,
     * numero_clase, cantidad_plan, total_plan, observacion, y opcionalmente
     * origen, suscripcion_id, orden_id.
     */
    public function registrar(array $datos): PerPLanes
    {
        $perPlan = new PerPLanes();
        $perPlan->persona_id = $datos['persona_id'];
        $perPlan->plan_id = $datos['plan_id'];
        $perPlan->sede_id = $datos['sede_id'] ?? null;
        $perPlan->fecha_inicio = $datos['fecha_inicio'];
        $perPlan->fecha_fin = $datos['fecha_fin'];
        $perPlan->numero_clase = $datos['numero_clase'];
        $perPlan->cantidad_plan = $datos['cantidad_plan'] ?? 1;
        $perPlan->total_plan = $datos['total_plan'];
        $perPlan->estado = PerPLanes::ESTADO_ACTIVO;
        $perPlan->observacion = $datos['observacion'] ?? null;
        $perPlan->origen = $datos['origen'] ?? 'panel';
        $perPlan->suscripcion_id = $datos['suscripcion_id'] ?? null;
        $perPlan->orden_id = $datos['orden_id'] ?? null;
        $perPlan->save();

        return $perPlan;
    }

    /**
     * Genera la factura PDF del per_plan, guarda la fila en `factura` y
     * encola el correo con la factura y el QR de ingreso.
     *
     * Opciones:
     *  - concepto: texto que reemplaza el nombre del plan en la factura
     *  - valor_unitario: valor mostrado en la fila (por defecto planes.valor)
     *  - lineas_extra: [['descripcion' => 'Seguro', 'valor' => 59000], ...]
     *  - enviar_correo: false para no notificar
     */
    public function emitirFactura(PerPLanes $perPlan, array $opciones = []): Factura
    {
        $fila = $this->filaFactura($perPlan->id);

        if (isset($opciones['concepto'])) {
            $fila->nombre_plan = $opciones['concepto'];
        }
        if (isset($opciones['valor_unitario'])) {
            $fila->valor = $opciones['valor_unitario'];
        }

        $id = $perPlan->id;
        $hoy = date('Y-m-d');
        $empresa = Empresa::all();
        $plan_activo = collect([$fila]);
        $lineasExtra = $opciones['lineas_extra'] ?? [];
        $totalFactura = (int) $fila->total_plan + (int) array_sum(array_column($lineasExtra, 'valor'));

        $pdf = PDF::loadView('factura.factura', compact('empresa', 'plan_activo', 'hoy', 'id', 'lineasExtra', 'totalFactura'));

        $archivo = 'facturas/'.$fila->documento.'/Factura-de-venta-'.$id.'.pdf';
        Storage::disk('public')->put($archivo, $pdf->output());

        $factura = Factura::where('per_plan_id', $id)->first() ?: new Factura();
        $factura->per_plan_id = $id;
        $factura->fecha_factura = $hoy;
        $factura->ruta_factura = 'storage/public/'.$archivo;
        $factura->save();

        if (($opciones['enviar_correo'] ?? true) && ! empty($fila->correo)) {
            $detalleCorreo = [
                'nombres' => $fila->nombres.' '.$fila->apellidos,
                'documento' => $fila->documento,
                'sede' => $fila->nombre_sede,
                'plan' => $fila->nombre_plan,
                'Subject' => 'Facturacion VitalFut N°-'.$id,
                'adjunto' => 'SI',
                'numero_factura' => $id,
                'mensaje' => null,
            ];

            Mail::to($this->destinatarios($fila->correo))->queue(new Notificaciones($detalleCorreo));
        }

        return $factura;
    }

    /** Cliente + copia a administración (config/pagos.php). */
    public function destinatarios(?string $correoCliente): array
    {
        return array_values(array_unique(array_filter([
            config('pagos.correo_admin'),
            $correoCliente,
        ])));
    }

    /** Datos del per_plan concreto que se factura (no de todos los activos). */
    private function filaFactura(int $perPlanId)
    {
        return DB::table('per_planes')
            ->join('planes', 'planes.id', '=', 'per_planes.plan_id')
            ->join('personas', 'personas.id', '=', 'per_planes.persona_id')
            ->leftJoin('sedes', 'sedes.id', '=', 'per_planes.sede_id')
            ->where('per_planes.id', $perPlanId)
            ->select([
                'per_planes.id', 'per_planes.fecha_inicio', 'per_planes.fecha_fin',
                'per_planes.cantidad_plan', 'per_planes.total_plan',
                'planes.nombre_plan', 'planes.valor',
                'personas.nombres', 'personas.apellidos', 'personas.documento',
                'personas.direccion', 'personas.telefono', 'personas.correo',
                'sedes.nombre_sede',
            ])
            ->first();
    }
}
