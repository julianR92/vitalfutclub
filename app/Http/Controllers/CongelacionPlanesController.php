<?php

namespace App\Http\Controllers;

use App\Models\Persona;
use App\Models\CongelacionPlanes;
use App\Models\PerPLanes;
use App\Models\Suscripcion;
use App\Services\Pagos\AuditoriaPagos;
use App\Services\Pagos\SuscripcionService;
use Illuminate\Http\Request;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

class CongelacionPlanesController extends Controller
{
	/** Tope de días por congelación (evita errores de digitación en las fechas). */
	const MAXIMO_DIAS = 365;

	public function getData()
	{
		$personas = Persona::select(['personas.*', 'users.estado'])
			->join('users', 'users.persona_id', '=', 'personas.id')
			->where('users.rol', 'cliente')
			->orderby('personas.id', 'desc')
			->get();

		return response()->json(['data' => $personas]);
	}

	public function index()
	{
		$datos = CongelacionPlanes::join('personas', 'personas.id', '=', 'congelacion_planes.persona_id')->get();

		$personas = Persona::leftJoin('per_planes', 'per_planes.persona_id', '=', 'personas.id')->where('per_planes.estado', 1)->get();
		return view('livewire/congelacion_planes.index', compact('datos', 'personas'));
	}

	/**
	 * Congela un plan (tipo I) o todos los activos (tipo M).
	 *
	 * Los días se calculan AQUÍ a partir de las fechas; el valor "diferencia"
	 * que envía el navegador se ignora. En débito automático la congelación
	 * también corre el próximo cobro, por eso no se permite mientras haya un
	 * cobro en curso (ver SuscripcionService::motivoNoCongelable).
	 */
	public function store(Request $request, SuscripcionService $suscripciones)
	{
		AuditoriaPagos::contexto('admin', $request->ip());

		$validador = Validator::make($request->all(), [
			'tipo' => 'required|in:I,M',
			'plan_id' => 'required_if:tipo,I|nullable|integer|min:1',
			'fecha_inicio' => 'required|date_format:Y-m-d',
			'fecha_fin' => 'required|date_format:Y-m-d|after:fecha_inicio',
			'observacion' => 'nullable|string|max:255',
		], [
			'tipo.required' => 'Selecciona el tipo de congelación.',
			'tipo.in' => 'El tipo de congelación no es válido.',
			'plan_id.required_if' => 'Selecciona la persona a la que se le congela el plan.',
			'plan_id.integer' => 'El plan seleccionado no es válido.',
			'fecha_inicio.required' => 'La fecha de inicio es obligatoria.',
			'fecha_inicio.date_format' => 'La fecha de inicio no es válida.',
			'fecha_fin.required' => 'La fecha fin es obligatoria.',
			'fecha_fin.date_format' => 'La fecha fin no es válida.',
			'fecha_fin.after' => 'La fecha fin debe ser posterior a la fecha de inicio.',
			'observacion.max' => 'La observación no puede superar 255 caracteres.',
		]);

		if ($validador->fails()) {
			return response()->json([
				'success' => false,
				'message' => $validador->errors()->first(),
				'errors' => $validador->errors(),
			], 422);
		}

		$datos = $validador->validated();
		$dias = Carbon::createFromFormat('Y-m-d', $datos['fecha_inicio'])->startOfDay()
			->diffInDays(Carbon::createFromFormat('Y-m-d', $datos['fecha_fin'])->startOfDay());

		if ($dias > self::MAXIMO_DIAS) {
			return response()->json([
				'success' => false,
				'message' => 'La congelación no puede superar '.self::MAXIMO_DIAS.' días (las fechas indicadas suman '.$dias.').',
			], 422);
		}

		$esMasiva = $datos['tipo'] === 'M';

		$planes = PerPLanes::with('persona')
			->where('estado', 1)
			->when(! $esMasiva, function ($q) use ($datos) {
				$q->where('id', $datos['plan_id']);
			})
			->get();

		if (! $esMasiva && $planes->isEmpty()) {
			return response()->json([
				'success' => false,
				'message' => 'El plan seleccionado ya no está activo.',
			], 422);
		}

		// Débito automático: qué planes no se pueden congelar ahora y por qué.
		$bloqueados = [];
		$suscripcionesPorPlan = [];

		foreach ($planes as $plan) {
			if (! $plan->suscripcion_id) {
				continue;
			}

			$suscripcion = Suscripcion::find($plan->suscripcion_id);

			if (! $suscripcion) {
				continue;
			}

			$motivo = $suscripciones->motivoNoCongelable($suscripcion);

			if ($motivo !== null) {
				$bloqueados[$plan->id] = $motivo;
			} else {
				$suscripcionesPorPlan[$plan->id] = $suscripcion;
			}
		}

		// Individual: se rechaza con el motivo. Masiva: esos planes se omiten.
		if (! $esMasiva && ! empty($bloqueados)) {
			return response()->json([
				'success' => false,
				'message' => 'No se puede congelar este plan: el débito automático '.reset($bloqueados).'. Inténtalo cuando el cobro se resuelva.',
			], 422);
		}

		$congelados = 0;

		try {
			DB::transaction(function () use ($planes, $bloqueados, $suscripcionesPorPlan, $suscripciones, $datos, $dias, &$congelados) {
				foreach ($planes as $plan) {
					if (isset($bloqueados[$plan->id])) {
						continue;
					}

					$plan->fecha_fin = Carbon::parse($plan->fecha_fin)->addDays($dias);
					$plan->save();

					// Débito automático: el próximo cobro se corre los mismos días.
					if (isset($suscripcionesPorPlan[$plan->id])) {
						$suscripciones->desplazarPorCongelacion($suscripcionesPorPlan[$plan->id], $dias);
					}

					$congelacion = new CongelacionPlanes();
					$congelacion->persona_id = $plan->persona_id;
					$congelacion->tipo = $datos['tipo'];
					$congelacion->fecha_inicio = $datos['fecha_inicio'];
					$congelacion->fecha_fin = $datos['fecha_fin'];
					$congelacion->dif_dias = $dias;
					$congelacion->observacion = $datos['observacion'] ?? null;
					$congelacion->user_id = auth()->id();
					$congelacion->save();

					$congelados++;
				}
			});
		} catch (\Exception $e) {
			Log::error('Error al congelar planes', ['error' => $e->getMessage()]);

			return response()->json(['success' => false, 'message' => 'Error en la operación: ' . $e->getMessage()], 500);
		}

		$omitidos = [];

		foreach ($planes as $plan) {
			if (isset($bloqueados[$plan->id])) {
				$omitidos[] = [
					'documento' => optional($plan->persona)->documento,
					'nombre' => trim(optional($plan->persona)->nombres.' '.optional($plan->persona)->apellidos),
					'motivo' => $bloqueados[$plan->id],
				];
			}
		}

		$mensaje = 'Operación realizada con éxito. Planes congelados: '.$congelados.' ('.$dias.' días).';

		if (! empty($omitidos)) {
			$nombres = array_map(function ($o) {
				return $o['nombre'].' ('.$o['documento'].')';
			}, array_slice($omitidos, 0, 10));

			$mensaje .= ' No se congelaron '.count($omitidos).' planes de débito automático con un cobro en curso: '
				.implode(', ', $nombres).(count($omitidos) > 10 ? ' y otros.' : '.');
		}

		return response()->json([
			'success' => true,
			'message' => $mensaje,
			'dias' => $dias,
			'congelados' => $congelados,
			'omitidos' => $omitidos,
		]);
	}
}
