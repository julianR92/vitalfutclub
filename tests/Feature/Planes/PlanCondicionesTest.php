<?php

namespace Tests\Feature\Planes;

use App\Models\Plan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreaDatosVitalfut;
use Tests\TestCase;

class PlanCondicionesTest extends TestCase
{
    use RefreshDatabase;
    use CreaDatosVitalfut;

    private function datosBase(array $extra = []): array
    {
        $sede = $this->crearSede();

        return array_merge([
            'nombre_plan' => 'Plan Vitalfutbolero',
            'tipo_plan' => 'suscripcion',
            'numero_clases' => 999,
            'valor' => '$ 149.000',
            'descuento' => 0,
            'sede_id' => $sede->id,
            'ciudad_id' => $sede->ciudad_id,
            'visible_web' => 1,
        ], $extra);
    }

    /** @var User|null */
    private $admin;

    /** Siempre el mismo administrador: la sesión del panel se invalida si cambia el usuario. */
    private function admin(): User
    {
        return $this->admin ?: ($this->admin = $this->crearUsuario(User::ROL_ADMIN));
    }

    private function crear(array $extra = [])
    {
        return $this->actingAs($this->admin())->post(route('planes.store'), $this->datosBase($extra));
    }

    private function tramos(string $nombre = 'Plan Vitalfutbolero'): array
    {
        return Plan::where('nombre_plan', $nombre)->with('tarifas')->firstOrFail()
            ->tarifas->map(function ($t) {
                return [$t->mes_desde, $t->mes_hasta, $t->valor];
            })->all();
    }

    public function test_admin_crea_plan_de_debito_con_promocion_seguro_y_permanencia(): void
    {
        // Como lo envía el formulario: dinero con formato colombiano.
        $respuesta = $this->crear([
            'permanencia_meses' => 6,
            'multa_cancelacion_valor' => '$ 0',
            'seguro_modo' => 'opcional',
            'seguro_valor' => '$ 59.000',
            'seguro_dias_cobro' => 15,
            'acceso_todas_sedes' => 1,
            'valor_mensual' => '$ 119.900',
            'promos' => [['meses' => 2, 'valor' => '$ 75.000']],
        ]);

        $respuesta->assertRedirect(route('planes.index'));
        $respuesta->assertSessionHasNoErrors();

        $plan = Plan::where('nombre_plan', 'Plan Vitalfutbolero')->with('tarifas')->firstOrFail();

        $this->assertSame(149000, $plan->valor);
        $this->assertSame(30, $plan->numero_dias, 'el débito ya no se fuerza a 365 días');
        $this->assertNull($plan->duracion_meses);
        $this->assertSame(6, $plan->permanencia_meses);
        $this->assertSame(30, $plan->preaviso_cancelacion_dias);
        $this->assertSame(0, $plan->multa_cancelacion_valor);
        $this->assertSame('opcional', $plan->seguro_modo);
        $this->assertSame(59000, $plan->seguro_valor);
        $this->assertTrue($plan->acceso_todas_sedes);

        // "Los primeros 2 meses a 75.000" + mensualidad 119.900.
        $this->assertSame([[1, 2, 75000], [3, null, 119900]], $this->tramos());
        $this->assertSame(75000, $plan->valorMes(1));
        $this->assertSame(75000, $plan->valorMes(2));
        $this->assertSame(119900, $plan->valorMes(3));
        $this->assertSame(119900, $plan->valorRecurrente());
    }

    public function test_un_solo_mes_con_precio_especial(): void
    {
        $this->crear(['valor_mensual' => '119.900', 'promos' => [['meses' => 1, 'valor' => '75000']]])
            ->assertSessionHasNoErrors();

        $this->assertSame([[1, 1, 75000], [2, null, 119900]], $this->tramos());
    }

    public function test_varios_precios_especiales_seguidos(): void
    {
        $this->crear([
            'valor_mensual' => '$ 119.900',
            'promos' => [
                ['meses' => 1, 'valor' => '$ 50.000'],
                ['meses' => 2, 'valor' => '$ 75.000'],
                ['meses' => '', 'valor' => ''], // fila vacía: se ignora
            ],
        ])->assertSessionHasNoErrors();

        $this->assertSame([[1, 1, 50000], [2, 3, 75000], [4, null, 119900]], $this->tramos());
    }

    public function test_sin_promocion_solo_la_mensualidad_o_el_valor_del_plan(): void
    {
        $this->crear(['nombre_plan' => 'Mes a mes', 'valor' => '$ 149.900', 'valor_mensual' => '$ 129.900'])
            ->assertSessionHasNoErrors();
        $this->assertSame([[1, null, 129900]], $this->tramos('Mes a mes'));

        // Sin mensualidad ni promoción no hay tramos: se cobra el valor con su descuento.
        $this->crear(['nombre_plan' => 'Con descuento', 'valor' => '$ 150.000', 'descuento' => 10])
            ->assertSessionHasNoErrors();
        $plan = Plan::where('nombre_plan', 'Con descuento')->with('tarifas')->firstOrFail();
        $this->assertCount(0, $plan->tarifas);
        $this->assertSame(135000, $plan->valorMes(1));
    }

    public function test_promocion_sin_mensualidad_usa_el_valor_del_plan_despues(): void
    {
        $this->crear(['valor' => '$ 119.900', 'promos' => [['meses' => 2, 'valor' => '$ 75.000']]])
            ->assertSessionHasNoErrors();

        $this->assertSame([[1, 2, 75000], [3, null, 119900]], $this->tramos());
    }

    public function test_promocion_frente_a_la_duracion_del_plan(): void
    {
        // La promoción cubre toda la duración: no hace falta mensualidad posterior.
        $this->crear(['nombre_plan' => 'Seis meses', 'duracion_meses' => 6, 'promos' => [['meses' => 6, 'valor' => '$ 90.000']]])
            ->assertSessionHasNoErrors();
        $this->assertSame([[1, 6, 90000]], $this->tramos('Seis meses'));

        // La promoción dura más que el plan.
        $this->crear(['nombre_plan' => 'Corto', 'duracion_meses' => 3, 'promos' => [['meses' => 4, 'valor' => '$ 90.000']]])
            ->assertSessionHasErrors('promos');
        $this->assertSame(0, Plan::where('nombre_plan', 'Corto')->count());
    }

    public function test_rechaza_precios_especiales_incompletos_y_valores_con_decimales(): void
    {
        $this->crear(['promos' => [['meses' => 2, 'valor' => '']]])->assertSessionHasErrors('promos');
        $this->crear(['promos' => [['meses' => '', 'valor' => '$ 75.000']]])->assertSessionHasErrors('promos');
        // "149900.50" no es un valor en pesos válido: no se interpreta como 14.990.050.
        $this->crear(['valor' => '149900.50'])->assertSessionHasErrors('valor');
        $this->crear(['valor_mensual' => '75,5'])->assertSessionHasErrors('valor_mensual');

        $this->assertSame(0, Plan::count());
    }

    public function test_el_formulario_de_edicion_muestra_la_promocion_guardada_y_la_actualiza(): void
    {
        $admin = $this->admin();
        $plan = $this->crearPlan(['nombre_plan' => 'Editable', 'valor' => 149000], [
            ['mes_desde' => 1, 'mes_hasta' => 2, 'valor' => 75000],
            ['mes_desde' => 3, 'mes_hasta' => null, 'valor' => 119900],
        ]);

        $this->actingAs($admin)->get(route('planes.edit', $plan))->assertOk()
            ->assertSee('name="valor_mensual"', false)
            ->assertSee('value="119900"', false)
            ->assertSee('name="promos[0][meses]"', false)
            ->assertSee('value="75000"', false)
            ->assertSee('Así se le cobra al cliente');

        // Se quita la promoción y se cambia la mensualidad.
        $this->actingAs($admin)->put(route('planes.update', $plan), [
            'nombre_plan' => 'Editable', 'tipo_plan' => 'suscripcion', 'numero_clases' => 999, 'valor' => '$ 149.000',
            'descuento' => 0, 'sede_id' => $plan->sede_id, 'ciudad_id' => $plan->ciudad_id, 'visible_web' => 1, 'status' => 1,
            'valor_mensual' => '$ 125.000',
        ])->assertSessionHasNoErrors();

        $this->assertSame([[1, null, 125000]], $this->tramos('Editable'));
    }

    public function test_plan_de_pago_unico_no_guarda_condiciones_de_debito(): void
    {
        $this->crear([
            'nombre_plan' => 'Mensualidad Básica',
            'tipo_plan' => 'prepago',
            'numero_clases' => 12,
            'numero_dias' => 30,
            'valor' => '$ 140.000',
            'permanencia_meses' => 6,
            'valor_mensual' => '$ 99.000',
            'promos' => [['meses' => 2, 'valor' => '$ 50.000']],
        ])->assertSessionHasNoErrors();

        $plan = Plan::where('nombre_plan', 'Mensualidad Básica')->with('tarifas')->firstOrFail();

        $this->assertSame(140000, $plan->valor);
        $this->assertSame(0, $plan->permanencia_meses);
        $this->assertCount(0, $plan->tarifas);
        $this->assertSame(140000, $plan->valorMes(1));
    }

    public function test_un_profesor_no_puede_crear_planes(): void
    {
        $profesor = $this->crearUsuario(User::ROL_PROFESOR);

        $this->actingAs($profesor)->post(route('planes.store'), $this->datosBase())->assertStatus(403);
    }
}
