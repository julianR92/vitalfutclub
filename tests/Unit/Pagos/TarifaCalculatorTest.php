<?php

namespace Tests\Unit\Pagos;

use App\Services\Pagos\TarifaCalculator;
use PHPUnit\Framework\TestCase;

class TarifaCalculatorTest extends TestCase
{
    /** Vitalfutbolero: 75.000 los dos primeros meses y luego 119.900. */
    private function promo(): array
    {
        return [
            ['mes_desde' => 3, 'mes_hasta' => null, 'valor' => 119900],
            ['mes_desde' => 1, 'mes_hasta' => 2, 'valor' => 75000],
        ];
    }

    public function test_valor_por_mes_respeta_los_tramos(): void
    {
        $this->assertSame(75000, TarifaCalculator::valorParaMes($this->promo(), 1, 149000));
        $this->assertSame(75000, TarifaCalculator::valorParaMes($this->promo(), 2, 149000));
        $this->assertSame(119900, TarifaCalculator::valorParaMes($this->promo(), 3, 149000));
        $this->assertSame(119900, TarifaCalculator::valorParaMes($this->promo(), 40, 149000));
    }

    public function test_sin_tramos_se_cobra_el_valor_por_defecto(): void
    {
        $this->assertSame(129900, TarifaCalculator::valorParaMes([], 1, 129900));
        $this->assertSame(129900, TarifaCalculator::valorRecurrente([], 129900));
    }

    public function test_valor_recurrente_es_el_ultimo_tramo(): void
    {
        $this->assertSame(119900, TarifaCalculator::valorRecurrente($this->promo(), 149000));
    }

    public function test_tramos_validos_no_generan_errores(): void
    {
        $this->assertSame([], TarifaCalculator::errores($this->promo(), null));
        $this->assertSame([], TarifaCalculator::errores($this->promo(), 12));
        $this->assertSame([], TarifaCalculator::errores([
            ['mes_desde' => 1, 'mes_hasta' => 6, 'valor' => 100000],
        ], 6));
    }

    public function test_detecta_huecos_cruces_y_tramos_incompletos(): void
    {
        $this->assertNotEmpty(TarifaCalculator::errores([
            ['mes_desde' => 2, 'mes_hasta' => null, 'valor' => 100000],
        ]), 'debe empezar en el mes 1');

        $this->assertNotEmpty(TarifaCalculator::errores([
            ['mes_desde' => 1, 'mes_hasta' => 2, 'valor' => 75000],
            ['mes_desde' => 4, 'mes_hasta' => null, 'valor' => 119900],
        ]), 'hueco en el mes 3');

        $this->assertNotEmpty(TarifaCalculator::errores([
            ['mes_desde' => 1, 'mes_hasta' => 3, 'valor' => 75000],
            ['mes_desde' => 3, 'mes_hasta' => null, 'valor' => 119900],
        ]), 'cruce en el mes 3');

        $this->assertNotEmpty(TarifaCalculator::errores([
            ['mes_desde' => 1, 'mes_hasta' => 2, 'valor' => 75000],
        ], null), 'plan indefinido necesita un tramo abierto');

        $this->assertNotEmpty(TarifaCalculator::errores([
            ['mes_desde' => 1, 'mes_hasta' => 2, 'valor' => 75000],
        ], 6), 'no cubre los 6 meses');

        $this->assertNotEmpty(TarifaCalculator::errores([
            ['mes_desde' => 1, 'mes_hasta' => null, 'valor' => 0],
        ]), 'valor en cero');
    }

    public function test_segmentos_desde_un_mes_unen_valores_iguales_y_respetan_la_duracion(): void
    {
        // Promoción de 2 meses: desde el mes 2 queda un mes de promoción y luego el valor normal.
        $this->assertSame(
            [['desde' => 2, 'hasta' => 2, 'valor' => 75000], ['desde' => 3, 'hasta' => null, 'valor' => 119900]],
            TarifaCalculator::segmentosDesde($this->promo(), 149000, 2)
        );

        // Promoción de 1 mes: desde el mes 2 solo queda el valor normal.
        $this->assertSame(
            [['desde' => 2, 'hasta' => null, 'valor' => 90000]],
            TarifaCalculator::segmentosDesde([['mes_desde' => 1, 'mes_hasta' => 1, 'valor' => 50000], ['mes_desde' => 2, 'mes_hasta' => null, 'valor' => 90000]], 100000, 2)
        );

        // Sin tramos se usa el valor por defecto; con duración, hasta el último mes.
        $this->assertSame([['desde' => 2, 'hasta' => null, 'valor' => 119000]], TarifaCalculator::segmentosDesde([], 119000, 2));
        $this->assertSame([['desde' => 2, 'hasta' => 6, 'valor' => 100000]], TarifaCalculator::segmentosDesde([], 100000, 2, 6));
        $this->assertSame([], TarifaCalculator::segmentosDesde([], 100000, 2, 1), 'plan de un solo mes: no hay más cobros');

        // Tramos vecinos con el mismo valor se muestran como uno solo.
        $this->assertSame(
            [['desde' => 2, 'hasta' => null, 'valor' => 80000]],
            TarifaCalculator::segmentosDesde([['mes_desde' => 1, 'mes_hasta' => 3, 'valor' => 80000], ['mes_desde' => 4, 'mes_hasta' => null, 'valor' => 80000]], 99000, 2)
        );
    }

    public function test_normalizar_ignora_filas_vacias_del_formulario(): void
    {
        $tramos = TarifaCalculator::normalizar([
            ['mes_desde' => '', 'mes_hasta' => '', 'valor' => ''],
            ['mes_desde' => '1', 'mes_hasta' => '', 'valor' => '129900'],
        ]);

        $this->assertSame([['mes_desde' => 1, 'mes_hasta' => null, 'valor' => 129900]], $tramos);
    }
}
