<?php

namespace Tests\Feature\Pagos;

use App\Models\Plan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreaDatosVitalfut;
use Tests\Concerns\SimulaPlacetoPay;
use Tests\TestCase;

/**
 * En el débito automático la pasarela no muestra ningún valor (solo inscribe
 * la tarjeta), así que el texto de la sesión le dice al cliente cuánto se le
 * cobra hoy y cuánto después.
 */
class DescripcionPasarelaTest extends TestCase
{
    use RefreshDatabase;
    use CreaDatosVitalfut;
    use SimulaPlacetoPay;

    protected function setUp(): void
    {
        parent::setUp();
        $this->simularPasarela();
        Sanctum::actingAs($this->crearUsuario(User::ROL_CLIENTE));
    }

    /** Crea la orden y devuelve la descripción enviada a la pasarela. */
    private function descripcion(Plan $plan, array $extra = []): string
    {
        $documento = (string) random_int(1000000000, 1999999999);

        $this->postJson('/api/checkout/ordenes', array_merge([
            'plan_id' => $plan->id, 'documento' => $documento, 'tipo_doc' => 'CC',
            'cliente' => ['nombres' => 'Ana', 'apellidos' => 'Pruebas', 'correo' => Str::lower(Str::random(8)).'@example.com', 'telefono' => '3001112233', 'fecha_nacimiento' => '1999-01-01'],
            'acepta_terminos' => true, 'acepta_tratamiento_datos' => true, 'acepta_debito_automatico' => true,
        ], $extra), ['Idempotency-Key' => Str::random(32)])->assertStatus(201);

        $sesion = Http::recorded(function ($peticion) {
            return Str::endsWith($peticion->url(), '/api/session');
        })->last()[0]->data();

        return $sesion['subscription']['description'] ?? $sesion['payment']['description'];
    }

    public function test_sin_promocion_dice_el_valor_de_hoy_y_el_mensual(): void
    {
        $plan = $this->crearPlan(['nombre_plan' => 'Plan premium Vital', 'valor' => 119000]);

        $this->assertSame(
            'VitalFut - Plan premium Vital. Al inscribir tu tarjeta se cobran $ 119.000 hoy y luego $ 119.000 cada mes.',
            $this->descripcion($plan)
        );
    }

    public function test_con_promocion_de_dos_meses_y_seguro(): void
    {
        $plan = $this->crearPlan([
            'nombre_plan' => 'Vitalfutbolero', 'valor' => 149000,
            'seguro_modo' => 'opcional', 'seguro_valor' => 59000, 'seguro_dias_cobro' => 15,
        ], [
            ['mes_desde' => 1, 'mes_hasta' => 2, 'valor' => 75000],
            ['mes_desde' => 3, 'mes_hasta' => null, 'valor' => 119900],
        ]);

        $this->assertSame(
            'VitalFut - Vitalfutbolero. Al inscribir tu tarjeta se cobran $ 75.000 hoy y luego: mes 2 a $ 75.000; desde el mes 3, $ 119.900 cada mes. Seguro: $ 59.000 a los 15 días.',
            $this->descripcion($plan, ['incluir_seguro' => true])
        );

        // Sin tomar el seguro opcional no se menciona.
        $this->assertStringNotContainsString('Seguro', $this->descripcion($plan, ['incluir_seguro' => false]));
    }

    public function test_con_promocion_de_un_solo_mes(): void
    {
        $plan = $this->crearPlan(['nombre_plan' => 'Mes a mes', 'valor' => 100000], [
            ['mes_desde' => 1, 'mes_hasta' => 1, 'valor' => 50000],
            ['mes_desde' => 2, 'mes_hasta' => null, 'valor' => 90000],
        ]);

        $this->assertSame(
            'VitalFut - Mes a mes. Al inscribir tu tarjeta se cobran $ 50.000 hoy y luego $ 90.000 cada mes.',
            $this->descripcion($plan)
        );
    }

    public function test_con_duracion_fija_y_plan_de_un_solo_mes(): void
    {
        $seisMeses = $this->crearPlan(['nombre_plan' => 'Semestre', 'valor' => 100000, 'duracion_meses' => 6]);
        $this->assertSame(
            'VitalFut - Semestre. Al inscribir tu tarjeta se cobran $ 100.000 hoy y luego $ 100.000 cada mes hasta el mes 6.',
            $this->descripcion($seisMeses)
        );

        $unMes = $this->crearPlan(['nombre_plan' => 'Un mes', 'valor' => 100000, 'duracion_meses' => 1]);
        $this->assertSame(
            'VitalFut - Un mes. Al inscribir tu tarjeta se cobran $ 100.000 hoy (único cobro).',
            $this->descripcion($unMes)
        );
    }

    public function test_nunca_supera_los_250_caracteres_que_admite_la_pasarela(): void
    {
        $plan = $this->crearPlan([
            'nombre_plan' => str_repeat('Plan con un nombre larguísimo ', 3), 'valor' => 149000,
            'seguro_modo' => 'obligatorio', 'seguro_valor' => 59000,
        ], [
            ['mes_desde' => 1, 'mes_hasta' => 1, 'valor' => 50000],
            ['mes_desde' => 2, 'mes_hasta' => 3, 'valor' => 75000],
            ['mes_desde' => 4, 'mes_hasta' => 6, 'valor' => 99000],
            ['mes_desde' => 7, 'mes_hasta' => null, 'valor' => 119900],
        ]);

        $texto = $this->descripcion($plan);

        $this->assertLessThanOrEqual(250, mb_strlen($texto));
        $this->assertStringContainsString('se cobran $ 50.000 hoy', $texto, 'lo esencial va primero y nunca se corta');
    }

    public function test_el_pago_unico_conserva_la_descripcion_simple_porque_la_pasarela_ya_muestra_el_valor(): void
    {
        config(['pagos.tipos_web' => ['suscripcion', 'prepago']]);
        $plan = $this->crearPlan(['nombre_plan' => 'Mensualidad Básica', 'tipo_plan' => Plan::TIPO_PREPAGO, 'numero_clases' => 12, 'valor' => 140000]);

        $this->assertSame('VitalFut - Mensualidad Básica', $this->descripcion($plan, ['acepta_debito_automatico' => false]));
    }
}
