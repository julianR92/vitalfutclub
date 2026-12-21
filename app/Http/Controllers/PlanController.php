<?php

namespace App\Http\Controllers;

use App\Models\Plan;
use App\Models\PlanDetalle;
use App\Models\Ciudad;
use App\Models\Sede;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use App\Services\Pagos\TarifaCalculator;

class PlanController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        return view('planes.index');
    }

    /**
     * Get data for DataTables
     */
    public function getData()
    {
        try {
            $planes = Plan::with(['ciudad', 'sede', 'detalles'])
                ->select('planes.*')
                ->get()
                ->sort(function ($a, $b) {
                    // 0. Primero por status (activos primero: 1, inactivos al final: 0)
                    $statusA = $a->status ?? 1;
                    $statusB = $b->status ?? 1;
                    if ($statusA != $statusB) {
                        return $statusB <=> $statusA;
                    }

                    // 1. Primero por visible_web (visibles primero: 1, luego 0)
                    if ($a->visible_web != $b->visible_web) {
                        return $b->visible_web <=> $a->visible_web;
                    }

                    // 2. Luego por tipo_plan (suscripción primero, prepago después)
                    if ($a->tipo_plan != $b->tipo_plan) {
                        // 'suscripcion' viene antes que 'prepago' alfabéticamente invertido
                        return $a->tipo_plan === 'suscripcion' ? -1 : 1;
                    }

                    // 3. Finalmente por orden ascendente (1, 2, 3... y 0 al final)
                    $ordenA = $a->orden == 0 ? PHP_INT_MAX : $a->orden;
                    $ordenB = $b->orden == 0 ? PHP_INT_MAX : $b->orden;

                    return $ordenA <=> $ordenB;
                })
                ->values()
                ->map(function ($plan) {
                    return [
                        'id' => $plan->id,
                        'nombre_plan' => $plan->nombre_plan,
                        'tipo_plan' => $plan->tipo_plan,
                        'ciudad' => $plan->ciudad->nombre ?? 'N/A',
                        'sede' => $plan->sede->nombre_sede ?? 'N/A',
                        'numero_dias' => $plan->numero_dias,
                        'valor' => '$' . number_format($plan->valor, 0, ',', '.'),
                        'precio_final' => '$' . number_format($plan->precio_final, 0, ',', '.'),
                        'descuento' => $plan->descuento > 0 ? $plan->descuento . '%' : '-',
                        'visible_web' => $plan->visible_web,
                        'orden' => $plan->orden,
                        'status' => $plan->status ?? 1,
                        'detalles_count' => $plan->detalles->count(),
                    ];
                });

            return response()->json(['data' => $planes]);
        } catch (\Exception $e) {
            return response()->json([
                'data' => [],
                'error' => 'Error al obtener los planes: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        $ciudades = Ciudad::where('estado', 1)->orderBy('nombre')->get();
        $sedes = Sede::orderBy('nombre_sede')->get();

        return view('planes.create', compact('ciudades', 'sedes'));
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        try {
            $validated = $this->validarPlan($request);
            $validated['status'] = 1; // Por defecto, los planes nuevos están activos
            $tarifas = $this->extraerTarifas($request, $validated);

            DB::transaction(function () use ($validated, $tarifas) {
                $plan = Plan::create($validated);
                $this->guardarTarifas($plan, $tarifas);
            });

            return redirect()->route('planes.index')
                ->with('success', 'Plan creado exitosamente.');
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Exception $e) {
            return redirect()->back()
                ->with('error', 'Error al crear el plan: ' . $e->getMessage())
                ->withInput();
        }
    }

    /**
     * Display the specified resource.
     */
    public function show(Plan $plan)
    {
        try {
            $plan->load(['ciudad', 'sede', 'tarifas', 'detalles' => function ($query) {
                $query->orderBy('orden');
            }]);

            // Contar clientes activos con este plan
            $clientesActivos = $plan->perPlanes()->where('estado', 1)->count();

            return view('planes.show', compact('plan', 'clientesActivos'));
        } catch (\Exception $e) {
            return redirect()->route('planes.index')
                ->with('error', 'Error al cargar el plan: ' . $e->getMessage());
        }
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(Plan $plan)
    {
        $ciudades = Ciudad::where('estado', 1)->orderBy('nombre')->get();
        $sedes = Sede::orderBy('nombre_sede')->get();

        $plan->load('tarifas');

        return view('planes.edit', compact('plan', 'ciudades', 'sedes'));
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, Plan $plan)
    {
        try {
            $validated = $this->validarPlan($request);
            $validated['status'] = $request->has('status') ? 1 : 0;
            $tarifas = $this->extraerTarifas($request, $validated);

            DB::transaction(function () use ($plan, $validated, $tarifas) {
                $plan->update($validated);
                $this->guardarTarifas($plan, $tarifas);
            });

            return redirect()->route('planes.index')
                ->with('success', 'Plan actualizado exitosamente.');
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Exception $e) {
            return redirect()->back()
                ->with('error', 'Error al actualizar el plan: ' . $e->getMessage())
                ->withInput();
        }
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Plan $plan)
    {
        try {
            // Verificar si tiene clientes activos
            $clientesActivos = $plan->perPlanes()->where('estado', 1)->count();

            if ($clientesActivos > 0) {
                return response()->json([
                    'success' => false,
                    'message' => 'No se puede eliminar el plan porque tiene ' . $clientesActivos . ' cliente(s) activo(s).'
                ], 400);
            }

            // Eliminar los detalles primero
            $plan->detalles()->delete();

            // Eliminar el plan
            $plan->delete();

            return response()->json([
                'success' => true,
                'message' => 'Plan eliminado exitosamente.'
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error al eliminar el plan: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Store a new detail for the plan
     */
    public function storeDetalle(Request $request, Plan $plan)
    {
        try {
            $validated = $request->validate([
                'titulo' => [
                    'required',
                    'string',
                    'max:255',
                    Rule::unique('planes_detalles', 'titulo')->where(function ($query) use ($plan) {
                        return $query->where('plan_id', $plan->id);
                    })
                ],
                'descripcion' => 'nullable|string|max:1000',
                'icono' => ['required', 'string', 'max:100', 'regex:'.PlanDetalle::ICONO_VALIDO],
                'orden' => 'nullable|integer|min:0',
                'tipo' => ['required', Rule::in(array_keys(PlanDetalle::TIPOS))],
            ], [
                'titulo.unique' => 'Ya existe un detalle con este título para este plan.',
                'icono.required' => 'Debe seleccionar un icono.',
                'icono.regex' => 'El icono seleccionado no es válido.',
                'tipo.required' => 'Debe seleccionar el tipo de detalle.',
                'tipo.in' => 'El tipo de detalle no es válido.',
            ]);

            $validated['plan_id'] = $plan->id;
            $validated['orden'] = $validated['orden'] ?? 0;

            PlanDetalle::create($validated);

            return redirect()->route('planes.show', $plan)
                ->with('success', 'Detalle agregado exitosamente.');
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Exception $e) {
            return redirect()->back()
                ->with('error', 'Error al agregar el detalle: ' . $e->getMessage())
                ->withInput();
        }
    }

    /**
     * Update the specified detail
     */
    public function updateDetalle(Request $request, Plan $plan, PlanDetalle $detalle)
    {
        try {
            // Verificar que el detalle pertenece al plan
            if ($detalle->plan_id != $plan->id) {
                abort(404);
            }

            $validated = $request->validate([
                'titulo' => [
                    'required',
                    'string',
                    'max:255',
                    Rule::unique('planes_detalles', 'titulo')->where(function ($query) use ($plan) {
                        return $query->where('plan_id', $plan->id);
                    })->ignore($detalle->id)
                ],
                'descripcion' => 'nullable|string|max:1000',
                'icono' => ['required', 'string', 'max:100', 'regex:'.PlanDetalle::ICONO_VALIDO],
                'orden' => 'nullable|integer|min:0',
                'tipo' => ['required', Rule::in(array_keys(PlanDetalle::TIPOS))],
            ], [
                'titulo.unique' => 'Ya existe un detalle con este título para este plan.',
                'icono.required' => 'Debe seleccionar un icono.',
                'icono.regex' => 'El icono seleccionado no es válido.',
                'tipo.required' => 'Debe seleccionar el tipo de detalle.',
                'tipo.in' => 'El tipo de detalle no es válido.',
            ]);

            $validated['orden'] = $validated['orden'] ?? 0;

            $detalle->update($validated);

            return redirect()->route('planes.show', $plan)
                ->with('success', 'Detalle actualizado exitosamente.');
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Exception $e) {
            return redirect()->back()
                ->with('error', 'Error al actualizar el detalle: ' . $e->getMessage())
                ->withInput();
        }
    }

    /**
     * Remove the specified detail
     */
    public function destroyDetalle(Plan $plan, PlanDetalle $detalle)
    {
        try {
            // Verificar que el detalle pertenece al plan
            if ($detalle->plan_id != $plan->id) {
                return response()->json([
                    'success' => false,
                    'message' => 'El detalle no pertenece a este plan.'
                ], 404);
            }

            $detalle->delete();

            return response()->json([
                'success' => true,
                'message' => 'Detalle eliminado exitosamente.'
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error al eliminar el detalle: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get sedes by ciudad
     */
    public function getSedesByCiudad($ciudadId)
    {
        try {
            $sedes = Sede::where('ciudad_id', $ciudadId)
                ->orderBy('nombre_sede')
                ->get(['id', 'nombre_sede']);

            return response()->json($sedes);
        } catch (\Exception $e) {
            return response()->json([
                'error' => 'Error al obtener las sedes: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Reglas comunes de creación y edición de un plan.
     */
    private function validarPlan(Request $request): array
    {
        $this->normalizarDinero($request);

        $validated = $request->validate([
            'nombre_plan' => 'required|string|max:100',
            'numero_clases' => 'required|integer|min:1|max:32000',
            'numero_dias' => 'nullable|integer|min:1',
            'valor' => 'required|integer|min:0',
            'sede_id' => 'required|exists:sedes,id',
            'ciudad_id' => 'required|exists:ciudades,id',
            'descripcion_corta' => 'nullable|string|max:255',
            'visible_web' => 'boolean',
            'orden' => 'nullable|integer|min:0',
            'descuento' => 'nullable|numeric|min:0|max:100',
            'tipo_plan' => 'required|in:suscripcion,prepago',
            'status' => 'nullable|boolean',
            // Débito automático
            'duracion_meses' => 'nullable|integer|min:1|max:120',
            'permanencia_meses' => 'nullable|integer|min:0|max:120',
            'preaviso_cancelacion_dias' => 'nullable|integer|min:0|max:365',
            'multa_cancelacion_valor' => 'nullable|integer|min:0',
            // Seguro
            'seguro_modo' => 'nullable|in:no_aplica,opcional,obligatorio',
            'seguro_valor' => 'nullable|integer|min:0',
            'seguro_dias_cobro' => 'nullable|integer|min:0|max:365',
            'seguro_vigencia_meses' => 'nullable|integer|min:1|max:60',
            'acceso_todas_sedes' => 'nullable|boolean',
            // Precios por mes (débito automático)
            'valor_mensual' => 'nullable|integer|min:1',
            'promos' => 'nullable|array|max:12',
            'promos.*.meses' => 'nullable|integer|min:1|max:120',
            'promos.*.valor' => 'nullable|integer|min:1',
        ], [
            'valor.integer' => 'El valor debe ser un número entero en pesos, sin decimales.',
            'valor_mensual.integer' => 'El valor de la mensualidad debe ser un número entero en pesos, sin decimales.',
            'promos.*.meses.integer' => 'Los meses de cada precio especial deben ser un número entero.',
            'promos.*.meses.min' => 'Cada precio especial debe durar al menos 1 mes.',
            'promos.*.valor.integer' => 'El valor de cada precio especial debe ser un número entero en pesos.',
            'promos.*.valor.min' => 'El valor de cada precio especial debe ser mayor que cero.',
        ], [
            'valor_mensual' => 'valor de la mensualidad',
            'duracion_meses' => 'duración en meses',
            'permanencia_meses' => 'permanencia mínima',
            'preaviso_cancelacion_dias' => 'días de preaviso',
            'multa_cancelacion_valor' => 'multa por cancelación',
            'seguro_valor' => 'valor del seguro',
            'seguro_dias_cobro' => 'días para el cobro del seguro',
            'seguro_vigencia_meses' => 'vigencia del seguro',
        ]);

        unset($validated['valor_mensual'], $validated['promos']);

        $esSuscripcion = $validated['tipo_plan'] === Plan::TIPO_SUSCRIPCION;

        $validated['visible_web'] = $request->has('visible_web') ? 1 : 0;
        $validated['acceso_todas_sedes'] = $request->has('acceso_todas_sedes') ? 1 : 0;
        $validated['orden'] = $validated['orden'] ?? 0;
        $validated['descuento'] = $validated['descuento'] ?? 0;
        $validated['seguro_modo'] = $validated['seguro_modo'] ?? Plan::SEGURO_NO_APLICA;
        $validated['seguro_valor'] = $validated['seguro_valor'] ?? 59000;
        $validated['seguro_dias_cobro'] = $validated['seguro_dias_cobro'] ?? 15;
        $validated['seguro_vigencia_meses'] = $validated['seguro_vigencia_meses'] ?? 12;

        if ($esSuscripcion) {
            // El débito automático se cobra por ciclos mensuales (aniversario):
            // numero_dias queda solo como referencia del ciclo.
            $validated['numero_dias'] = 30;
            $validated['duracion_meses'] = $validated['duracion_meses'] ?? null;
            $validated['permanencia_meses'] = $validated['permanencia_meses'] ?? 0;
            $validated['preaviso_cancelacion_dias'] = $validated['preaviso_cancelacion_dias'] ?? 30;
            $validated['multa_cancelacion_valor'] = $validated['multa_cancelacion_valor'] ?? 0;

            if ($validated['duracion_meses'] !== null && $validated['permanencia_meses'] > $validated['duracion_meses']) {
                throw ValidationException::withMessages([
                    'permanencia_meses' => 'La permanencia mínima no puede superar la duración del plan.',
                ]);
            }
        } else {
            if (empty($validated['numero_dias'])) {
                throw ValidationException::withMessages([
                    'numero_dias' => 'El número de días es obligatorio en los planes de pago único.',
                ]);
            }

            $validated['duracion_meses'] = null;
            $validated['permanencia_meses'] = 0;
            $validated['preaviso_cancelacion_dias'] = 30;
            $validated['multa_cancelacion_valor'] = 0;
        }

        if ($validated['seguro_modo'] !== Plan::SEGURO_NO_APLICA && $validated['seguro_valor'] <= 0) {
            throw ValidationException::withMessages([
                'seguro_valor' => 'Indica el valor del seguro o marca el seguro como "No aplica".',
            ]);
        }

        return $validated;
    }

    /**
     * Convierte "$ 149.900" (formato colombiano que muestra el formulario) en
     * 149900 antes de validar. Un valor con decimales u otro formato se deja
     * igual para que la validación lo rechace en vez de malinterpretarlo.
     */
    private function normalizarDinero(Request $request): void
    {
        $limpiar = function ($valor) {
            if (! is_string($valor)) {
                return $valor;
            }

            $texto = trim($valor);

            if ($texto === '') {
                return null;
            }

            // "$ 149.900", "149.900", "149900"
            if (preg_match('/^\$?\s*(\d{1,3}(\.\d{3})+|\d+)$/', $texto, $coincidencia)) {
                return str_replace('.', '', $coincidencia[1]);
            }

            return $valor;
        };

        $datos = [];

        foreach (['valor', 'multa_cancelacion_valor', 'seguro_valor', 'valor_mensual'] as $campo) {
            if ($request->has($campo)) {
                $datos[$campo] = $limpiar($request->input($campo));
            }
        }

        if (is_array($request->input('promos'))) {
            $promos = [];

            foreach ($request->input('promos') as $clave => $promo) {
                if (is_array($promo)) {
                    $promo['valor'] = $limpiar($promo['valor'] ?? null);
                    $promos[$clave] = $promo;
                }
            }

            $datos['promos'] = $promos;
        }

        $request->merge($datos);
    }

    /**
     * Precios por mes del débito automático, convertidos a tramos
     * (mes_desde / mes_hasta / valor) y validados.
     *
     * El formulario pide el "valor de la mensualidad" y, si hay promoción,
     * precios especiales del tipo "los primeros N meses a $X":
     *
     *   mensualidad 119.900 + [2 meses a 75.000]
     *     => meses 1-2 = 75.000 ; mes 3 en adelante = 119.900
     *
     * Sin mensualidad ni promociones no se guardan tramos y se cobra el
     * valor del plan con su descuento.
     */
    private function extraerTarifas(Request $request, array $validated): array
    {
        if ($validated['tipo_plan'] !== Plan::TIPO_SUSCRIPCION) {
            return [];
        }

        $mensualidad = (int) $request->input('valor_mensual');
        $promos = [];

        foreach ((array) $request->input('promos', []) as $promo) {
            $meses = isset($promo['meses']) && $promo['meses'] !== '' ? (int) $promo['meses'] : null;
            $valor = isset($promo['valor']) && $promo['valor'] !== '' ? (int) $promo['valor'] : null;

            if ($meses === null && $valor === null) {
                continue; // fila vacía
            }

            if (! $meses || ! $valor) {
                throw ValidationException::withMessages([
                    'promos' => 'Completa los meses y el valor de cada precio especial, o quítalo.',
                ]);
            }

            $promos[] = ['meses' => $meses, 'valor' => $valor];
        }

        if (empty($promos)) {
            return $mensualidad > 0 ? [['mes_desde' => 1, 'mes_hasta' => null, 'valor' => $mensualidad]] : [];
        }

        $duracion = $validated['duracion_meses'];
        $mesesPromo = array_sum(array_column($promos, 'meses'));

        if ($duracion !== null && $mesesPromo > $duracion) {
            throw ValidationException::withMessages([
                'promos' => "Los precios especiales suman {$mesesPromo} meses y el plan dura solo {$duracion}. Reduce los meses o amplía la duración.",
            ]);
        }

        $tarifas = [];
        $mes = 1;

        foreach ($promos as $promo) {
            $tarifas[] = ['mes_desde' => $mes, 'mes_hasta' => $mes + $promo['meses'] - 1, 'valor' => $promo['valor']];
            $mes += $promo['meses'];
        }

        // Después de la promoción se cobra la mensualidad normal (salvo que
        // la promoción cubra toda la duración del plan).
        if ($duracion === null || $mes <= $duracion) {
            if ($mensualidad <= 0) {
                $mensualidad = (int) round($validated['valor'] - $validated['valor'] * ($validated['descuento'] / 100));
            }

            if ($mensualidad <= 0) {
                throw ValidationException::withMessages([
                    'valor_mensual' => 'Indica el valor de la mensualidad que se cobra después de la promoción.',
                ]);
            }

            $tarifas[] = ['mes_desde' => $mes, 'mes_hasta' => null, 'valor' => $mensualidad];
        }

        $errores = TarifaCalculator::errores($tarifas, $duracion);

        if (! empty($errores)) {
            throw ValidationException::withMessages(['tarifas' => $errores]);
        }

        return $tarifas;
    }

    /**
     * Reemplaza los tramos de tarifa del plan. Las suscripciones ya
     * contratadas conservan la copia que guardaron al momento de la compra.
     */
    private function guardarTarifas(Plan $plan, array $tarifas): void
    {
        $plan->tarifas()->delete();

        foreach ($tarifas as $tramo) {
            $plan->tarifas()->create($tramo);
        }
    }
}
