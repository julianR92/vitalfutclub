<?php

namespace Tests\Feature\Ventas;

use App\Http\Livewire\PerPlanes\Modal;
use App\Mail\Notificaciones;
use App\Models\Empresa;
use App\Models\Factura;
use App\Models\PerPLanes;
use App\Models\Plan;
use App\Models\User;
use App\Services\Pagos\ElegibilidadService;
use App\Services\Ventas\VentaPlanService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Concerns\CreaDatosVitalfut;
use Tests\TestCase;

class VentaPlanServiceTest extends TestCase
{
    use RefreshDatabase;
    use CreaDatosVitalfut;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Mail::fake();

        Empresa::create([
            'nit' => '900000000-1', 'razon_social' => 'VitalFut SAS', 'direccion' => 'Calle 1',
            'representante' => 'Rep Legal', 'telefono' => '3000000000', 'correo' => 'empresa@example.com',
        ]);
    }

    public function test_venta_de_pago_unico_calcula_fechas_clases_y_total_como_el_panel(): void
    {
        $persona = $this->crearPersona();
        $plan = $this->crearPlan(['tipo_plan' => Plan::TIPO_PREPAGO, 'numero_clases' => 12, 'numero_dias' => 30, 'valor' => 140000, 'descuento' => 10]);

        $ventas = app(VentaPlanService::class);
        $perPlan = $ventas->venderPagoUnico($persona, $plan, $plan->sede_id, '2026-12-01', 2);

        $this->assertSame('2027-01-30', (string) $perPlan->fecha_fin);
        $this->assertEquals(24, $perPlan->numero_clase);
        $this->assertEquals(252000, $perPlan->total_plan);
        $this->assertEquals(1, $perPlan->estado);
        $this->assertSame('panel', $perPlan->origen);
    }

    public function test_factura_es_del_plan_vendido_y_se_notifica_a_cliente_y_administracion(): void
    {
        config(['pagos.correo_admin' => 'admin@example.com']);

        $persona = $this->crearPersona(['correo' => 'cliente@example.com', 'documento' => '1098765432']);
        $plan = $this->crearPlan(['tipo_plan' => Plan::TIPO_PREPAGO, 'numero_clases' => 8, 'valor' => 119000]);

        $ventas = app(VentaPlanService::class);
        $perPlan = $ventas->venderPagoUnico($persona, $plan, $plan->sede_id, '2026-12-01');
        $factura = $ventas->emitirFactura($perPlan, [
            'lineas_extra' => [['descripcion' => 'Seguro anual', 'valor' => 59000]],
        ]);

        Storage::disk('public')->assertExists('facturas/1098765432/Factura-de-venta-'.$perPlan->id.'.pdf');
        $this->assertSame($perPlan->id, (int) $factura->per_plan_id);
        $this->assertSame(1, Factura::count());

        Mail::assertQueued(Notificaciones::class, function (Notificaciones $correo) use ($perPlan) {
            return $correo->hasTo('cliente@example.com')
                && $correo->hasTo('admin@example.com')
                && $correo->detalleCorreo['numero_factura'] === $perPlan->id;
        });
    }

    public function test_el_panel_no_vende_a_quien_ya_tiene_plan_activo(): void
    {
        $admin = $this->crearUsuario(User::ROL_ADMIN);
        $persona = $this->crearPersona();
        $plan = $this->crearPlan(['tipo_plan' => Plan::TIPO_PREPAGO, 'numero_clases' => 8, 'valor' => 119000]);

        $componente = Livewire::actingAs($admin)->test(Modal::class)
            ->call('abrirModal', $persona->id)
            ->set('plan_id', $plan->id)
            ->set('sede_id', $plan->sede_id)
            ->set('fecha_inicio', '2026-12-10')
            ->set('cantidad_plan', 1)
            ->call('guardar');

        $componente->assertHasNoErrors();
        $this->assertSame(1, PerPLanes::where('persona_id', $persona->id)->count());
        $this->assertSame(1, Factura::count());

        Livewire::actingAs($admin)->test(Modal::class)
            ->call('abrirModal', $persona->id)
            ->set('plan_id', $plan->id)
            ->set('sede_id', $plan->sede_id)
            ->set('fecha_inicio', '2026-12-10')
            ->call('guardar')
            ->assertHasErrors('plan_id');

        $this->assertSame(1, PerPLanes::where('persona_id', $persona->id)->count());
    }

    public function test_el_panel_no_vende_planes_de_debito_automatico(): void
    {
        $admin = $this->crearUsuario(User::ROL_ADMIN);
        $persona = $this->crearPersona();
        $debito = $this->crearPlan(['tipo_plan' => Plan::TIPO_SUSCRIPCION]);

        Livewire::actingAs($admin)->test(Modal::class)
            ->call('abrirModal', $persona->id)
            ->set('plan_id', $debito->id)
            ->set('sede_id', $debito->sede_id)
            ->set('fecha_inicio', '2026-12-10')
            ->call('guardar')
            ->assertHasErrors('plan_id');

        $this->assertSame(0, PerPLanes::count());
    }

    public function test_elegibilidad_por_documento(): void
    {
        $elegibilidad = app(ElegibilidadService::class);
        $persona = $this->crearPersona(['documento' => '1000111222']);
        $plan = $this->crearPlan(['tipo_plan' => Plan::TIPO_PREPAGO, 'numero_clases' => 8]);

        $this->assertNull($elegibilidad->bloqueoPorDocumento('1000111222'));
        $this->assertNull($elegibilidad->bloqueoPorDocumento('9999999999'), 'documento desconocido puede comprar');

        app(VentaPlanService::class)->venderPagoUnico($persona, $plan, $plan->sede_id, '2026-12-01');

        $bloqueo = $elegibilidad->bloqueoPorDocumento('1000111222');
        $this->assertSame(ElegibilidadService::PLAN_ACTIVO, $bloqueo['codigo']);
    }
}
