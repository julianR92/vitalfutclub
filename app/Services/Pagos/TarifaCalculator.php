<?php

namespace App\Services\Pagos;

/**
 * Cálculo del valor de cada mensualidad a partir de tramos de tarifa
 * (plan_tarifas o la copia guardada en suscripciones.tarifas).
 *
 * Un tramo es ['mes_desde' => int, 'mes_hasta' => int|null, 'valor' => int].
 */
class TarifaCalculator
{
    /**
     * Devuelve los tramos como arreglos planos ordenados por mes_desde.
     *
     * @param  iterable  $tarifas  modelos PlanTarifa o arreglos
     */
    public static function normalizar($tarifas): array
    {
        $tramos = [];

        foreach ($tarifas ?: [] as $t) {
            $desde = is_array($t) ? ($t['mes_desde'] ?? null) : $t->mes_desde;
            $hasta = is_array($t) ? ($t['mes_hasta'] ?? null) : $t->mes_hasta;
            $valor = is_array($t) ? ($t['valor'] ?? null) : $t->valor;

            if ($desde === null || $desde === '' || $valor === null || $valor === '') {
                continue;
            }

            $tramos[] = [
                'mes_desde' => (int) $desde,
                'mes_hasta' => ($hasta === null || $hasta === '') ? null : (int) $hasta,
                'valor' => (int) $valor,
            ];
        }

        usort($tramos, function ($a, $b) {
            return $a['mes_desde'] <=> $b['mes_desde'];
        });

        return $tramos;
    }

    /**
     * Valor de la mensualidad del mes indicado (1 = primer mes).
     * Sin tramos, o si el mes no cae en ninguno, se usa el valor por defecto.
     */
    public static function valorParaMes(array $tarifas, int $mes, int $porDefecto): int
    {
        foreach (self::normalizar($tarifas) as $tramo) {
            if ($mes >= $tramo['mes_desde'] && ($tramo['mes_hasta'] === null || $mes <= $tramo['mes_hasta'])) {
                return $tramo['valor'];
            }
        }

        return $porDefecto;
    }

    /** Valor "normal" del plan: el del último tramo (después de la promoción). */
    public static function valorRecurrente(array $tarifas, int $porDefecto): int
    {
        $tramos = self::normalizar($tarifas);

        if (empty($tramos)) {
            return $porDefecto;
        }

        return $tramos[count($tramos) - 1]['valor'];
    }

    /**
     * Cuánto se cobra desde el mes indicado en adelante, como tramos
     * consecutivos ['desde' => int, 'hasta' => int|null, 'valor' => int]
     * (hasta = null: sin fin). Une los tramos vecinos con el mismo valor y
     * respeta la duración del plan, si la tiene.
     *
     * Ej.: tramos [1-2 = 75.000, 3-∞ = 119.900], desde el mes 2
     *      => [[2, 2, 75.000], [3, null, 119.900]]
     */
    public static function segmentosDesde(array $tarifas, int $porDefecto, int $desdeMes = 1, ?int $duracionMeses = null): array
    {
        $tramos = self::normalizar($tarifas);

        if (empty($tramos)) {
            $tramos = [['mes_desde' => 1, 'mes_hasta' => null, 'valor' => $porDefecto]];
        }

        $segmentos = [];

        foreach ($tramos as $tramo) {
            $desde = max($tramo['mes_desde'], $desdeMes);
            $hasta = $tramo['mes_hasta'];

            if ($duracionMeses !== null) {
                $hasta = $hasta === null ? $duracionMeses : min($hasta, $duracionMeses);
            }

            if ($hasta !== null && $hasta < $desde) {
                continue;
            }

            $ultimo = count($segmentos) - 1;

            if ($ultimo >= 0 && $segmentos[$ultimo]['valor'] === $tramo['valor'] && $segmentos[$ultimo]['hasta'] === $desde - 1) {
                $segmentos[$ultimo]['hasta'] = $hasta;
            } else {
                $segmentos[] = ['desde' => $desde, 'hasta' => $hasta, 'valor' => $tramo['valor']];
            }
        }

        return $segmentos;
    }

    /**
     * Valida que los tramos cubran todos los meses sin huecos ni cruces.
     * Devuelve la lista de errores (vacía si son válidos).
     */
    public static function errores(array $tarifas, ?int $duracionMeses = null): array
    {
        $tramos = self::normalizar($tarifas);
        $errores = [];

        if (empty($tramos)) {
            return $errores;
        }

        if ($tramos[0]['mes_desde'] !== 1) {
            $errores[] = 'El primer tramo de tarifa debe empezar en el mes 1.';
        }

        $total = count($tramos);

        foreach ($tramos as $i => $tramo) {
            $numero = $i + 1;
            $esUltimo = $i === $total - 1;

            if ($tramo['valor'] <= 0) {
                $errores[] = "El valor del tramo {$numero} debe ser mayor que cero.";
            }

            if ($tramo['mes_hasta'] !== null && $tramo['mes_hasta'] < $tramo['mes_desde']) {
                $errores[] = "En el tramo {$numero} el mes final no puede ser menor que el inicial.";
            }

            if (! $esUltimo) {
                if ($tramo['mes_hasta'] === null) {
                    $errores[] = "Solo el último tramo puede quedar sin mes final (tramo {$numero}).";
                } elseif ($tramos[$i + 1]['mes_desde'] !== $tramo['mes_hasta'] + 1) {
                    $errores[] = "El tramo ".($numero + 1)." debe empezar en el mes ".($tramo['mes_hasta'] + 1).' (sin huecos ni cruces).';
                }
            } elseif ($tramo['mes_hasta'] !== null && ($duracionMeses === null || $tramo['mes_hasta'] < $duracionMeses)) {
                $errores[] = $duracionMeses === null
                    ? 'El último tramo debe quedar sin mes final porque el plan no tiene duración definida.'
                    : "El último tramo debe llegar al menos hasta el mes {$duracionMeses} o quedar sin mes final.";
            }
        }

        return $errores;
    }
}
