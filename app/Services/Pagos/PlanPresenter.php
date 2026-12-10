<?php

namespace App\Services\Pagos;

use App\Models\Plan;

/**
 * Forma en que un plan se entrega a la landing (ver docs/API_PAGOS.md y
 * src/app/shared/types/plan-detail.ts en el repositorio de la landing).
 */
class PlanPresenter
{
    /** El plan debe traer cargadas las relaciones tarifas, sede y detalles. */
    public static function paraLanding(Plan $plan, bool $conCiudad = false): array
    {
        $esSuscripcion = $plan->esSuscripcion();
        $precioFinal = $plan->precio_final;
        $descuento = $plan->descuento;
        $tieneDescuento = $plan->tiene_descuento;
        $ahorro = $plan->ahorro;

        // Débito automático: el precio que ve el cliente es la mensualidad que
        // realmente se cobra (puede haberse fijado un valor distinto a
        // "valor menos descuento"). Así la web nunca muestra un precio que no
        // coincide con el cobro.
        if ($esSuscripcion) {
            $recurrente = $plan->valorRecurrente();
            $precioFinal = $recurrente;
            $ahorro = max(0, (int) $plan->valor - $recurrente);
            $tieneDescuento = $ahorro > 0;
            $descuento = number_format($plan->valor > 0 ? ($ahorro / $plan->valor) * 100 : 0, 2, '.', '');
        }

        $datos = [
            'id' => $plan->id,
            'nombre_plan' => $plan->nombre_plan,
            'numero_clases' => $plan->numero_clases,
            'numero_dias' => $plan->numero_dias,
            'valor' => $plan->valor,
            'precio_final' => $precioFinal,
            'descuento' => $descuento,
            'tiene_descuento' => $tieneDescuento,
            'ahorro' => $ahorro,
            'tipo_plan' => $plan->tipo_plan,
            'descripcion_corta' => $plan->descripcion_corta,
            'visible_web' => $plan->visible_web,
            'orden' => $plan->orden,

            // --- Pagos en línea ---
            'comprable_en_linea' => in_array($plan->tipo_plan, (array) config('pagos.tipos_web', []), true),
            // Lo que se cobra al comprar: mes 1 (débito) o precio final (pago único).
            'cobro_hoy' => $esSuscripcion ? $plan->valorMes(1) : (int) round($precioFinal),
            // Valor mensual una vez termina la promoción (solo débito automático).
            'valor_recurrente' => $esSuscripcion ? $plan->valorRecurrente() : null,
            'tarifas' => $esSuscripcion ? $plan->tarifasNormalizadas() : [],
            'duracion_meses' => $esSuscripcion ? $plan->duracion_meses : null,
            'permanencia_meses' => $esSuscripcion ? (int) $plan->permanencia_meses : 0,
            'preaviso_cancelacion_dias' => $esSuscripcion ? (int) $plan->preaviso_cancelacion_dias : 0,
            'acceso_todas_sedes' => (bool) $plan->acceso_todas_sedes,
            'clases_ilimitadas' => $plan->numero_clases >= (int) config('pagos.clases_ilimitadas', 999),
            'seguro' => [
                'modo' => $plan->tieneSeguro() ? $plan->seguro_modo : Plan::SEGURO_NO_APLICA,
                'valor' => $plan->tieneSeguro() ? (int) $plan->seguro_valor : 0,
                // Débito: días después del primer pago. Pago único: se suma al pago inicial.
                'dias_cobro' => $plan->tieneSeguro() && $esSuscripcion ? (int) $plan->seguro_dias_cobro : 0,
                'vigencia_meses' => $plan->tieneSeguro() ? (int) $plan->seguro_vigencia_meses : 0,
            ],
        ];

        if ($conCiudad) {
            $datos['ciudad'] = $plan->ciudad ? [
                'id' => $plan->ciudad->id,
                'nombre' => $plan->ciudad->nombre,
                'codigo' => $plan->ciudad->codigo,
            ] : null;
        }

        $datos['sede'] = $plan->sede ? [
            'id' => $plan->sede->id,
            'nombre_sede' => $plan->sede->nombre_sede,
            'direccion' => $plan->sede->direccion,
            'telefono' => $plan->sede->telefono,
            'persona_cargo' => $plan->sede->persona_cargo,
        ] : null;

        $datos['detalles'] = $plan->detalles->map(function ($detalle) {
            return [
                'id' => $detalle->id,
                'plan_id' => $detalle->plan_id,
                'titulo' => $detalle->titulo,
                'descripcion' => $detalle->descripcion,
                'icono' => $detalle->icono,
                'orden' => $detalle->orden,
                'tipo' => $detalle->tipo,
            ];
        })->values();

        return $datos;
    }
}
