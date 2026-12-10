<?php

namespace App\Http\Controllers;

use App\Models\OrdenPago;
use App\Models\PagoAuditoria;
use App\Models\Suscripcion;
use App\Models\SuscripcionCobro;
use App\Models\TransaccionPago;
use App\Services\Pagos\AuditoriaPagos;
use App\Services\Pagos\PoliticaCancelacion;
use App\Services\Pagos\SuscripcionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Panel de administración del débito automático y de los pagos web
 * (solo rol admin, ver routes/web.php).
 */
class SuscripcionController extends Controller
{
    const ESTADOS = [
        Suscripcion::ESTADO_ACTIVA => 'Activa',
        Suscripcion::ESTADO_EN_MORA => 'En mora (reintentando)',
        Suscripcion::ESTADO_CANCELACION_PROGRAMADA => 'Cancelación programada',
        Suscripcion::ESTADO_CANCELADA => 'Cancelada',
        Suscripcion::ESTADO_FINALIZADA => 'Finalizada',
    ];

    public function index(Request $request)
    {
        $estado = $request->query('estado');
        $buscar = trim((string) $request->query('buscar'));

        $suscripciones = Suscripcion::with('persona', 'plan', 'token')
            ->when(isset(self::ESTADOS[$estado]), function ($q) use ($estado) {
                $q->where('estado', $estado);
            })
            ->when($buscar !== '', function ($q) use ($buscar) {
                $q->whereHas('persona', function ($p) use ($buscar) {
                    $p->where('documento', 'like', $buscar.'%')
                        ->orWhere('nombres', 'like', '%'.$buscar.'%')
                        ->orWhere('apellidos', 'like', '%'.$buscar.'%');
                });
            })
            ->orderByDesc('id')
            ->paginate(25)
            ->appends($request->only('estado', 'buscar'));

        $resumen = Suscripcion::selectRaw('estado, COUNT(*) as total')->groupBy('estado')->pluck('total', 'estado');

        return view('suscripciones.index', [
            'suscripciones' => $suscripciones,
            'estados' => self::ESTADOS,
            'estado' => $estado,
            'buscar' => $buscar,
            'resumen' => $resumen,
        ]);
    }

    public function show(Suscripcion $suscripcion, PoliticaCancelacion $politica)
    {
        $suscripcion->load('persona', 'plan', 'sede', 'token', 'orden');

        $cobros = SuscripcionCobro::where('suscripcion_id', $suscripcion->id)
            ->orderByDesc('fecha_programada')->orderByDesc('id')->get();

        $transacciones = TransaccionPago::where('suscripcion_id', $suscripcion->id)
            ->orWhere(function ($q) use ($suscripcion) {
                $q->whereNotNull('orden_id')->where('orden_id', $suscripcion->orden_id);
            })
            ->orWhere(function ($q) use ($suscripcion) {
                $q->whereNotNull('token_id')->where('token_id', $suscripcion->token_id)
                    ->where('operacion', TransaccionPago::OP_INVALIDATE);
            })
            ->orderByDesc('id')->limit(100)->get();

        $auditoria = PagoAuditoria::where(function ($q) use ($suscripcion, $cobros) {
            $q->where(function ($a) use ($suscripcion) {
                $a->where('entidad_tipo', 'suscripcion')->where('entidad_id', $suscripcion->id);
            })->orWhere(function ($a) use ($cobros) {
                $a->where('entidad_tipo', 'cobro')->whereIn('entidad_id', $cobros->pluck('id'));
            })->orWhere(function ($a) use ($suscripcion) {
                $a->where('entidad_tipo', 'token')->where('entidad_id', (int) $suscripcion->token_id);
            })->orWhere(function ($a) use ($suscripcion) {
                $a->where('entidad_tipo', 'orden')->where('entidad_id', (int) $suscripcion->orden_id);
            });
        })->orderByDesc('id')->limit(200)->get();

        $cancelable = in_array($suscripcion->estado, [Suscripcion::ESTADO_ACTIVA, Suscripcion::ESTADO_EN_MORA], true);

        return view('suscripciones.show', [
            'suscripcion' => $suscripcion,
            'cobros' => $cobros,
            'transacciones' => $transacciones,
            'auditoria' => $auditoria,
            'estados' => self::ESTADOS,
            'cancelable' => $cancelable,
            'conPreaviso' => $cancelable ? $politica->evaluar($suscripcion) : null,
            'sinPreaviso' => $cancelable ? $politica->evaluar($suscripcion, null, true) : null,
        ]);
    }

    /**
     * Cancelación desde administración:
     *  - preaviso: aplica el preaviso del plan (se cobra lo que caiga antes).
     *  - sin_preaviso: no se cobra más; el servicio va hasta el fin del periodo pagado.
     *  - inmediata: corta el servicio hoy e invalida la tarjeta.
     */
    public function cancelar(Request $request, Suscripcion $suscripcion, SuscripcionService $servicio)
    {
        $datos = $request->validate([
            'modo' => 'required|in:preaviso,sin_preaviso,inmediata',
            'observacion' => 'required|string|min:5|max:255',
        ], [], ['modo' => 'tipo de cancelación', 'observacion' => 'motivo']);

        AuditoriaPagos::contexto('admin', $request->ip());

        try {
            if ($datos['modo'] === 'inmediata') {
                if (! $suscripcion->esVigente()) {
                    return back()->with('error', 'La suscripción ya no está vigente.');
                }

                $servicio->darDeBaja($suscripcion, Suscripcion::BAJA_ADMIN, $datos['observacion'], $request->user()->id);

                return back()->with('success', 'Suscripción dada de baja y tarjeta eliminada.');
            }

            $evaluacion = $servicio->cancelar($suscripcion, $datos['modo'] === 'sin_preaviso', $datos['observacion'], $request->user()->id);

            return back()->with('success', 'Cancelación registrada. Fecha efectiva: '.$evaluacion['fecha_efectiva']->toDateString().'.');
        } catch (\DomainException $e) {
            return back()->with('error', $e->getMessage());
        } catch (\Throwable $e) {
            Log::channel('pagos')->error('Error al cancelar suscripción', ['suscripcion_id' => $suscripcion->id, 'error' => $e->getMessage()]);

            return back()->with('error', 'No fue posible cancelar la suscripción. Revisa el log de pagos.');
        }
    }

    /** Lanza ahora un cobro que está programado (p. ej. el cliente ya fondeó la tarjeta). */
    public function reintentarCobro(Request $request, SuscripcionCobro $cobro, SuscripcionService $servicio)
    {
        AuditoriaPagos::contexto('admin', $request->ip());

        if ($cobro->estado !== SuscripcionCobro::ESTADO_PROGRAMADO) {
            return back()->with('error', 'Solo se pueden cobrar manualmente los cobros en estado programado.');
        }

        if ($cobro->fecha_programada->isFuture()) {
            return back()->with('error', 'El cobro aún no está vencido: no se adelantan cobros.');
        }

        try {
            $resultado = $servicio->procesarCobro($cobro);
        } catch (\Throwable $e) {
            Log::channel('pagos')->error('Error al reintentar cobro', ['cobro_id' => $cobro->id, 'error' => $e->getMessage()]);

            return back()->with('error', 'No fue posible procesar el cobro. Revisa el log de pagos.');
        }

        $mensajes = [
            SuscripcionCobro::ESTADO_APROBADO => ['success', 'Cobro aprobado.'],
            SuscripcionCobro::ESTADO_PROGRAMADO => ['error', 'Cobro rechazado: '.($resultado->mensaje ?: 'sin detalle').'. Queda programado el siguiente intento.'],
            SuscripcionCobro::ESTADO_FALLIDO => ['error', 'Cobro rechazado en el último intento: '.($resultado->mensaje ?: 'sin detalle').'.'],
            SuscripcionCobro::ESTADO_EN_PROCESO => ['success', 'La pasarela aún no confirma el resultado; se actualizará automáticamente.'],
            SuscripcionCobro::ESTADO_CANCELADO => ['error', 'El cobro ya no aplica: '.($resultado->mensaje ?: 'sin detalle').'.'],
        ];

        [$tipo, $texto] = $mensajes[$resultado->estado] ?? ['success', 'Cobro procesado.'];

        return back()->with($tipo, $texto);
    }

    /** Órdenes de pago iniciadas desde la web. */
    public function pagos(Request $request)
    {
        $estado = $request->query('estado');
        $buscar = trim((string) $request->query('buscar'));

        $ordenes = OrdenPago::with('plan', 'persona', 'suscripcion')
            ->when(in_array($estado, array_merge(OrdenPago::ESTADOS_ABIERTOS, OrdenPago::ESTADOS_FINALES), true), function ($q) use ($estado) {
                $q->where('estado', $estado);
            })
            ->when($buscar !== '', function ($q) use ($buscar) {
                $q->where(function ($o) use ($buscar) {
                    $o->where('documento', 'like', $buscar.'%')->orWhere('referencia', 'like', $buscar.'%');
                });
            })
            ->orderByDesc('id')
            ->paginate(30)
            ->appends($request->only('estado', 'buscar'));

        return view('suscripciones.pagos', [
            'ordenes' => $ordenes,
            'estado' => $estado,
            'buscar' => $buscar,
            'estados' => array_merge(OrdenPago::ESTADOS_ABIERTOS, OrdenPago::ESTADOS_FINALES),
        ]);
    }
}
