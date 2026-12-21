<?php

namespace Tests\Feature\Planes;

use App\Models\PlanDetalle;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreaDatosVitalfut;
use Tests\TestCase;

/** Detalles del plan (panel → Planes → ver): lo que la landing pinta en la tarjeta. */
class PlanDetallesTest extends TestCase
{
    use RefreshDatabase;
    use CreaDatosVitalfut;

    /** @var User|null */
    private $admin;

    private function admin(): User
    {
        return $this->admin ?: ($this->admin = $this->crearUsuario(User::ROL_ADMIN));
    }

    private function datos(array $extra = []): array
    {
        return array_merge([
            'titulo' => 'Participa en nuestros torneos',
            'descripcion' => "Torneos internos\ncada trimestre",
            'icono' => 'fas fa-trophy',
            'orden' => 1,
            'tipo' => 'beneficio',
        ], $extra);
    }

    public function test_guarda_el_detalle_con_su_icono_y_tipo_y_la_vista_lo_muestra(): void
    {
        $plan = $this->crearPlan();

        $this->actingAs($this->admin())
            ->post(route('planes.detalles.store', $plan), $this->datos(['titulo' => "Entrena con 'los mejores'"]))
            ->assertRedirect(route('planes.show', $plan))
            ->assertSessionHas('success');

        $detalle = PlanDetalle::where('plan_id', $plan->id)->firstOrFail();
        $this->assertSame('fas fa-trophy', $detalle->icono);
        $this->assertSame('beneficio', $detalle->tipo);

        // Apóstrofos y saltos de línea no rompen el botón de editar.
        $this->actingAs($this->admin())->get(route('planes.show', $plan))
            ->assertOk()
            ->assertSee('Beneficio')
            ->assertSee('data-detalle=', false);
    }

    public function test_sin_icono_o_con_tipo_desconocido_vuelve_al_formulario_con_el_error(): void
    {
        $plan = $this->crearPlan();

        $this->actingAs($this->admin())
            ->from(route('planes.show', $plan))
            ->post(route('planes.detalles.store', $plan), $this->datos(['icono' => '']))
            ->assertRedirect(route('planes.show', $plan))
            ->assertSessionHasErrors(['icono' => 'Debe seleccionar un icono.']);

        $this->actingAs($this->admin())
            ->from(route('planes.show', $plan))
            ->post(route('planes.detalles.store', $plan), $this->datos(['tipo' => 'premium', 'icono' => 'fas fa-star" onclick="x']))
            ->assertSessionHasErrors(['tipo', 'icono']);

        $this->assertSame(0, PlanDetalle::count());

        // El modal se reabre con lo que se había escrito.
        $this->actingAs($this->admin())
            ->withSession(['errors' => (new \Illuminate\Support\ViewErrorBag())->put('default', new \Illuminate\Support\MessageBag(['icono' => ['Debe seleccionar un icono.']]))])
            ->get(route('planes.show', $plan))
            ->assertOk()
            ->assertSee('abrirModalDetalle(', false);
    }

    public function test_actualiza_el_tipo_y_el_icono(): void
    {
        $plan = $this->crearPlan();
        $detalle = PlanDetalle::create($this->datos(['plan_id' => $plan->id]));

        $this->actingAs($this->admin())
            ->put(route('planes.detalles.update', [$plan, $detalle]), $this->datos(['tipo' => 'restriccion', 'icono' => 'fas fa-shield-alt']))
            ->assertRedirect(route('planes.show', $plan));

        $detalle->refresh();
        $this->assertSame('restriccion', $detalle->tipo);
        $this->assertSame('fas fa-shield-alt', $detalle->icono);
    }
}
