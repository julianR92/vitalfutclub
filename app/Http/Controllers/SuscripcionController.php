<?php

namespace App\Http\Controllers;

use App\Models\OrdenPago;
use App\Models\PagoAuditoria;
use App\Models\Suscripcion;
use App\Models\SuscripcionCobro;
use App\Models\TransaccionPago;
use App\Models\User;
use App\Services\Pagos\AuditoriaPagos;
use App\Services\Pagos\PoliticaCancelacion;
use App\Services\Pagos\SuscripcionService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

/**
 * Panel de administración del débito automático y de los pagos web
 * (solo rol admin, ver routes/web.php).
 *
 * Todo lo que mueve dinero o cambia un cobro (cobrar, recibir un pago,
 * descuento, cancelar) queda en pagos_auditoria con el usuario, la fecha y
 * la IP: ver AuditoriaPagos y la página "Auditoría" del módulo.
 */
class SuscripcionController extends Controller
{
    const ESTADOS = [
        Suscripcion::ESTADO_ACTIVA => 'Activa',
        Suscripcion::ESTADO_EN_MORA => 'En mora (plan suspendido)',
        Suscripcion::ESTADO_CANCELACION_PROGRAMADA => 'Cancelación programada',
        Suscripcion::ESTADO_CANCELADA => 'Cancelada',
        Suscripcion::ESTADO_FINALIZADA => 'Finalizada',
    ];

    /** Nombre legible de cada evento de pagos_auditoria. */
    const EVENTOS = [
        'intento_enviado' => 'Cobro enviado a la tarjeta',
        'aprobado' => 'Cobro aprobado',
        'rechazado_reintento' => 'Cobro rechazado (queda reintento)',
        'fallido' => 'Cobro rechazado definitivo (tarjeta eliminada)',
        'fin_por_tarjeta' => 'Sin tarjeta: termina al fin del periodo pagado',
        'referencia_no_coincide' => 'Referencia devuelta distinta a la enviada',
        'pago_manual' => 'Pago recibido en sede',
        'descuento_aplicado' => 'Descuento aplicado',
        'descuento_retirado' => 'Descuento retirado',
        'periodo_reiniciado' => 'Periodo reiniciado por pago tardío',
        'plan_suspendido' => 'Plan suspendido por falta de pago',
        'en_mora' => 'Débito en mora',
        'al_dia' => 'Débito al día',
        'activada' => 'Débito activado',
        'cancelacion_solicitada' => 'Cancelación registrada',
        'baja' => 'Baja del débito',
        'terminada' => 'Débito terminado',
        'sin_mas_cobros' => 'Sin más cobros programados',
        'congelacion' => 'Congelación',
        'plan_eliminado' => 'Plan eliminado',
        'cancelado' => 'Cobro anulado',
        'sin_respuesta_pasarela' => 'Pasarela sin respuesta',
        'pendiente_en_pasarela' => 'Pendiente en la pasarela',
        'invalidado' => 'Tarjeta eliminada',
        'invalidacion_pendiente' => 'Baja de tarjeta pendiente',
        'invalidacion_rechazada' => 'Baja de tarjeta rechazada',
    ];

    /** Quién originó el registro (filtro de la página de auditoría). */
    const ORIGENES = [
        'admin' => 'Usuarios del panel',
        'cron' => 'Automático (cron)',
        'web' => 'Compra en la web',
        'webhook' => 'Pasarela (webhook)',
        'sistema' => 'Sistema',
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

    public function show(Suscripcion $suscripcion, PoliticaCancelacion $politica, SuscripcionService $servicio)
    {
        $suscripcion->load('persona', 'plan', 'sede', 'token', 'orden');

        $cobros = SuscripcionCobro::with('descuentoPor', 'pagoRegistradoPor')
            ->where('suscripcion_id', $suscripcion->id)
            ->orderByDesc('fecha_programada')->orderByDesc('id')->get();

        // Las vistas preguntan por la suscripción de cada cobro: es esta misma.
        $cobros->each(function ($cobro) use ($suscripcion) {
            $cobro->setRelation('suscripcion', $suscripcion);
        });

        $transacciones = TransaccionPago::where('suscripcion_id', $suscripcion->id)
            ->orWhere(function ($q) use ($suscripcion) {
                $q->whereNotNull('orden_id')->where('orden_id', $suscripcion->orden_id);
            })
            ->orWhere(function ($q) use ($suscripcion) {
                $q->whereNotNull('token_id')->where('token_id', $suscripcion->token_id)
                    ->where('operacion', TransaccionPago::OP_INVALIDATE);
            })
            ->orderByDesc('id')->limit(100)->get();

        $auditoria = PagoAuditoria::with('usuario')->where(function ($q) use ($suscripcion, $cobros) {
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

        // Cobros que hoy se pueden cobrar con la tarjeta o recibir en sede.
        $cobrables = $cobros->filter(function ($cobro) use ($servicio) {
            return $servicio->motivoNoGestionable($cobro) === null;
        })->values();

        // Mensualidad pendiente a la que se le puede poner (o quitar) un descuento.
        $descontable = $cobros->first(function ($cobro) use ($servicio) {
            return $cobro->esMensualidad() && $servicio->motivoNoGestionable($cobro, false) === null;
        });

        return view('suscripciones.show', [
            'suscripcion' => $suscripcion,
            'cobros' => $cobros,
            'transacciones' => $transacciones,
            'auditoria' => $auditoria,
            'estados' => self::ESTADOS,
            'eventos' => self::EVENTOS,
            'cancelable' => $cancelable,
            'conPreaviso' => $cancelable ? $politica->evaluar($suscripcion) : null,
            'sinPreaviso' => $cancelable ? $politica->evaluar($suscripcion, null, true) : null,
            'cobrables' => $cobrables,
            'descontable' => $descontable,
            'tarjetaActiva' => $suscripcion->token && $suscripcion->token->estaActivo(),
            'medios' => SuscripcionCobro::MEDIOS_MANUALES,
            'cobroMinimo' => (int) config('pagos.cobro_minimo', 1000),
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

    /**
     * Cobra ahora con la tarjeta inscrita un cobro que ya venció: el del día
     * o uno en reintento (p. ej. el cliente avisa que ya fondeó la tarjeta).
     * Cuenta dentro del máximo de intentos: si es el último y se rechaza, la
     * tarjeta se elimina y el débito termina igual que con el cron.
     */
    public function reintentarCobro(Request $request, SuscripcionCobro $cobro, SuscripcionService $servicio)
    {
        AuditoriaPagos::contexto('admin', $request->ip());

        $cobro->load('suscripcion.token');
        $motivo = $servicio->motivoNoGestionable($cobro);

        if ($motivo !== null) {
            return back()->with('error', $motivo);
        }

        // Sin tarjeta activa el cobro no se anula: se puede recibir por otro medio.
        if (! $cobro->suscripcion->token || ! $cobro->suscripcion->token->estaActivo()) {
            return back()->with('error', 'La tarjeta inscrita ya no está activa. Recibe el pago por otro medio.');
        }

        try {
            $resultado = $servicio->procesarCobro($cobro, true);
        } catch (\Throwable $e) {
            Log::channel('pagos')->error('Error al reintentar cobro', ['cobro_id' => $cobro->id, 'error' => $e->getMessage()]);

            return back()->with('error', 'No fue posible procesar el cobro. Revisa el log de pagos.');
        }

        $rechazo = 'Cobro rechazado: '.rtrim($resultado->mensaje ?: 'sin detalle', '.').'.';
        $suspendido = $resultado->esMensualidad() ? ' El plan sigue suspendido.' : '';
        $maximo = (int) config('pagos.reintentos_max', 3);
        $debito = $cobro->suscripcion->fresh();

        // Rechazo definitivo: la tarjeta ya se eliminó en la pasarela.
        $definitivo = $debito && $debito->estado === Suscripcion::ESTADO_CANCELADA
            ? ' No quedan intentos o el banco no permite reintentar: el débito fue dado de baja y la tarjeta eliminada. El cliente puede inscribirse de nuevo por la web.'
            : ' No quedan intentos o el banco no permite reintentar: la tarjeta fue eliminada y no se harán más cobros. El plan sigue hasta el '
                .($debito && $debito->fecha_fin ? $debito->fecha_fin->toDateString() : 'fin del periodo pagado').'.';

        $mensajes = [
            SuscripcionCobro::ESTADO_APROBADO => ['success', 'Cobro aprobado.'.($resultado->esMensualidad() ? ' El plan quedó activo.' : '')],
            SuscripcionCobro::ESTADO_PROGRAMADO => ['error', $rechazo.$suspendido.' Fue el intento '.$resultado->intentos.' de '.$maximo
                .'; el siguiente intento automático es el '.optional($resultado->proximo_intento)->toDateString().'.'],
            SuscripcionCobro::ESTADO_FALLIDO => ['error', $rechazo.$definitivo],
            SuscripcionCobro::ESTADO_EN_PROCESO => ['success', 'La pasarela aún no confirma el resultado; se actualizará automáticamente.'],
            SuscripcionCobro::ESTADO_CANCELADO => ['error', 'El cobro ya no aplica: '.($resultado->mensaje ?: 'sin detalle').'.'],
        ];

        [$tipo, $texto] = $mensajes[$resultado->estado] ?? ['success', 'Cobro procesado.'];

        return back()->with($tipo, $texto);
    }

    /**
     * El cliente pagó por otro medio (efectivo, transferencia, datáfono): el
     * cobro se marca pagado sin tocar la tarjeta y se pasa a la siguiente cuota.
     */
    public function registrarPago(Request $request, Suscripcion $suscripcion, SuscripcionService $servicio)
    {
        $datos = $request->validate([
            'cobro_id' => ['required', 'integer', Rule::exists('suscripcion_cobros', 'id')->where('suscripcion_id', $suscripcion->id)],
            'medio' => ['required', Rule::in(array_keys(SuscripcionCobro::MEDIOS_MANUALES))],
            'referencia' => 'nullable|string|max:60',
            'observacion' => 'nullable|required_if:medio,otro|string|max:255',
        ], [
            'cobro_id.exists' => 'El cobro seleccionado no pertenece a este débito.',
            'observacion.required_if' => 'Describe en la observación cómo se recibió el pago.',
        ], ['cobro_id' => 'cobro', 'medio' => 'medio de pago', 'referencia' => 'recibo o comprobante', 'observacion' => 'observación']);

        AuditoriaPagos::contexto('admin', $request->ip());

        try {
            $cobro = $servicio->registrarPagoManual(
                SuscripcionCobro::findOrFail($datos['cobro_id']),
                $datos['medio'],
                $datos['referencia'] ?? null,
                $datos['observacion'] ?? null,
                $request->user()->id
            );
        } catch (\DomainException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        } catch (\Throwable $e) {
            Log::channel('pagos')->error('Error al registrar pago en sede', ['cobro_id' => $datos['cobro_id'], 'error' => $e->getMessage()]);

            return back()->withInput()->with('error', 'No fue posible registrar el pago. Revisa el log de pagos.');
        }

        $siguiente = $suscripcion->fresh()->proximo_cobro;

        return back()->with('success', 'Pago registrado ('.mb_strtolower($cobro->nombreMedioPago()).'). No se hizo ningún cargo a la tarjeta.'
            .($cobro->esMensualidad() ? ' El plan quedó activo'.($siguiente ? ' y el siguiente cobro es el '.$siguiente->toDateString().'.' : '; no hay más cobros programados.') : ''));
    }

    /**
     * Descuento sobre la mensualidad pendiente (solo ese cobro):
     *  - porcentaje: % sobre el valor de la mensualidad.
     *  - valor: pesos que se descuentan.
     *  - quitar: vuelve al valor de la mensualidad.
     */
    public function descuento(Request $request, SuscripcionCobro $cobro, SuscripcionService $servicio)
    {
        // El formulario muestra el descuento en pesos como "$ 10.000" (formato
        // colombiano) y así llega. Un valor con decimales u otro formato se
        // deja igual para que la validación lo rechace en vez de malinterpretarlo.
        $cantidad = $request->input('cantidad');

        if ($request->input('tipo') === 'valor' && is_string($cantidad)
            && preg_match('/^\$?\s*(\d{1,3}(\.\d{3})+|\d+)$/', trim($cantidad), $coincidencia)) {
            $request->merge(['cantidad' => str_replace('.', '', $coincidencia[1])]);
        }

        $datos = $request->validate([
            'tipo' => 'required|in:porcentaje,valor,quitar',
            'cantidad' => 'nullable|required_unless:tipo,quitar|integer|min:1|max:100000000',
            'motivo' => 'nullable|required_unless:tipo,quitar|string|min:5|max:255',
        ], [
            'cantidad.required_unless' => 'Indica de cuánto es el descuento.',
            'cantidad.integer' => 'El descuento debe ser un número entero, sin decimales.',
            'motivo.required_unless' => 'Escribe el motivo del descuento (queda en la auditoría).',
        ], ['tipo' => 'tipo de descuento', 'cantidad' => 'descuento', 'motivo' => 'motivo']);

        AuditoriaPagos::contexto('admin', $request->ip());

        $original = $cobro->valorSinDescuento();

        if ($datos['tipo'] === 'quitar') {
            $nuevo = $original;
        } elseif ($datos['tipo'] === 'porcentaje') {
            if ((int) $datos['cantidad'] > 99) {
                return back()->withInput()->with('error', 'El porcentaje de descuento va de 1 a 99.');
            }

            $nuevo = (int) round($original * (100 - (int) $datos['cantidad']) / 100);
        } else {
            $nuevo = $original - (int) $datos['cantidad'];
        }

        try {
            $cobro = $servicio->aplicarDescuento($cobro, $nuevo, $datos['motivo'] ?? null, $request->user()->id);
        } catch (\DomainException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        } catch (\Throwable $e) {
            Log::channel('pagos')->error('Error al aplicar descuento', ['cobro_id' => $cobro->id, 'error' => $e->getMessage()]);

            return back()->withInput()->with('error', 'No fue posible aplicar el descuento. Revisa el log de pagos.');
        }

        $pesos = function ($valor) {
            return '$'.number_format((float) $valor, 0, ',', '.');
        };

        return back()->with('success', $cobro->tieneDescuento()
            ? 'Descuento aplicado: la mensualidad '.$cobro->numero_ciclo.' se cobrará por '.$pesos($cobro->monto).' en vez de '.$pesos($original).'.'
            : 'Descuento retirado: la mensualidad '.$cobro->numero_ciclo.' vuelve a '.$pesos($cobro->monto).'.');
    }

    /**
     * Auditoría del módulo: quién cobró, recibió pagos, aplicó descuentos,
     * canceló o congeló, y lo que hizo el sistema por su cuenta.
     */
    public function auditoria(Request $request)
    {
        // Por defecto se muestran las acciones de los usuarios del panel.
        $origen = $request->query('origen', 'admin');
        $evento = (string) $request->query('evento');
        $usuario = (int) $request->query('usuario');
        $suscripcionId = (int) $request->query('suscripcion');
        $desde = $this->fecha($request->query('desde'));
        $hasta = $this->fecha($request->query('hasta'));

        $consulta = PagoAuditoria::with('usuario')
            ->when(isset(self::ORIGENES[$origen]), function ($q) use ($origen) {
                $q->where('origen', $origen);
            })
            ->when($evento !== '', function ($q) use ($evento) {
                $q->where('evento', $evento);
            })
            ->when($usuario > 0, function ($q) use ($usuario) {
                $q->where('user_id', $usuario);
            })
            ->when($desde, function ($q) use ($desde) {
                $q->where('created_at', '>=', $desde->copy()->startOfDay());
            })
            ->when($hasta, function ($q) use ($hasta) {
                $q->where('created_at', '<=', $hasta->copy()->endOfDay());
            })
            ->when($suscripcionId > 0, function ($q) use ($suscripcionId) {
                $cobros = SuscripcionCobro::where('suscripcion_id', $suscripcionId)->pluck('id');

                $q->where(function ($a) use ($suscripcionId, $cobros) {
                    $a->where(function ($s) use ($suscripcionId) {
                        $s->where('entidad_tipo', 'suscripcion')->where('entidad_id', $suscripcionId);
                    })->orWhere(function ($c) use ($cobros) {
                        $c->where('entidad_tipo', 'cobro')->whereIn('entidad_id', $cobros);
                    });
                });
            });

        $registros = $consulta->orderByDesc('id')->paginate(50)
            ->appends($request->only('origen', 'evento', 'usuario', 'suscripcion', 'desde', 'hasta'));

        // A qué débito (y cliente) pertenece cada registro de la página.
        $cobroASuscripcion = SuscripcionCobro::whereIn('id', $registros->where('entidad_tipo', 'cobro')->pluck('entidad_id'))
            ->pluck('suscripcion_id', 'id');
        $ordenASuscripcion = OrdenPago::whereIn('id', $registros->where('entidad_tipo', 'orden')->pluck('entidad_id'))
            ->whereNotNull('suscripcion_id')->pluck('suscripcion_id', 'id');
        $tokenASuscripcion = Suscripcion::whereIn('token_id', $registros->where('entidad_tipo', 'token')->pluck('entidad_id'))
            ->orderBy('id')->pluck('id', 'token_id');

        $registros->getCollection()->transform(function ($registro) use ($cobroASuscripcion, $ordenASuscripcion, $tokenASuscripcion) {
            $mapas = ['cobro' => $cobroASuscripcion, 'orden' => $ordenASuscripcion, 'token' => $tokenASuscripcion];

            $registro->suscripcion_ref = $registro->entidad_tipo === 'suscripcion'
                ? (int) $registro->entidad_id
                : (isset($mapas[$registro->entidad_tipo]) ? $mapas[$registro->entidad_tipo]->get($registro->entidad_id) : null);

            return $registro;
        });

        $suscripciones = Suscripcion::with('persona')
            ->whereIn('id', $registros->pluck('suscripcion_ref')->filter()->unique())
            ->get()->keyBy('id');

        return view('suscripciones.auditoria', [
            'registros' => $registros,
            'suscripciones' => $suscripciones,
            'eventos' => self::EVENTOS,
            'origenes' => self::ORIGENES,
            'usuarios' => User::whereIn('id', PagoAuditoria::whereNotNull('user_id')->where('origen', 'admin')->distinct()->pluck('user_id'))
                ->orderBy('name')->get(['id', 'name', 'email']),
            'filtros' => [
                'origen' => isset(self::ORIGENES[$origen]) ? $origen : 'todos',
                'evento' => $evento,
                'usuario' => $usuario,
                'suscripcion' => $suscripcionId ?: null,
                'desde' => $desde ? $desde->toDateString() : null,
                'hasta' => $hasta ? $hasta->toDateString() : null,
            ],
        ]);
    }

    /** Órdenes de pago iniciadas desde la web. */
    public function pagos(Request $request)
    {
        $estado = $request->query('estado');
        $buscar = trim((string) $request->query('buscar'));

        $ordenes = OrdenPago::with('plan', 'persona', 'suscripcion', 'transacciones')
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

    /** Fecha AAAA-MM-DD de un filtro, o null si viene vacía o mal escrita. */
    private function fecha($valor): ?Carbon
    {
        if (! is_string($valor) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $valor)) {
            return null;
        }

        try {
            return Carbon::createFromFormat('Y-m-d', $valor)->startOfDay();
        } catch (\Throwable $e) {
            return null;
        }
    }
}
