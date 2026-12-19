<?php

namespace Tests\Feature\Ventas;

use App\Http\Livewire\PerPlanes\Editar;
use App\Models\Empresa;
use App\Models\Factura;
use App\Models\OrdenPago;
use App\Models\PagoAuditoria;
use App\Models\PerPLanes;
use App\Models\Plan;
use App\Models\Suscripcion;
use App\Models\TransaccionPago;
use App\Models\User;
use App\Services\Ventas\VentaPlanService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Tests\Concerns\CreaDatosVitalfut;
use Tests\Concerns\SimulaPlacetoPay;
use Tests\TestCase;

/**
 * Eliminar un plan asignado desde el detalle de la persona
 * (Livewire PerPlanes\Editar::eliminar).
 */
class EliminarPlanAsignadoTest extends TestCase
{
    use RefreshDatabase;
    use CreaDatosVitalfut;
    use SimulaPlacetoPay;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::create(2027, 1, 31, 10, 0, 0, 'America/Bogota'));
        Storage::fake('public');
        Mail::fake();
        Notification::fake();
        $this->simularPasarela();

        Empresa::create([
            'nit' => '900000000-1', 'razon_social' => 'VitalFut SAS', 'direccion' => 'Calle 1',
            'representante' => 'Rep Legal', 'telefono' => '3000000000', 'correo' => 'empresa@example.com',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Compra aprobada por la API con el usuario de servicio de la landing. */
    private function comprarPorLaWeb(Plan $plan, array $extra = []): OrdenPago
    {
        Sanctum::actingAs($this->crearUsuario(User::ROL_CLIENTE));

        $uuid = $this->postJson('/api/checkout/ordenes', array_merge([
            'plan_id' => $plan->id,
            'documento' => (string) random_int(1000000000, 1999999999),
            'tipo_doc' => 'CC',
            'cliente' => [
                'nombres' => 'Laura', 'apellidos' => 'Web', 'correo' => Str::lower(Str::random(8)).'@example.com',
                'telefono' => '3001112233', 'fecha_nacimiento' => '1999-01-01',
            ],
            'acepta_terminos' => true, 'acepta_tratamiento_datos' => true, 'acepta_debito_automatico' => true,
        ], $extra), ['Idempotency-Key' => Str::random(32)])->assertStatus(201)->json('data.orden');

        $this->p2pEstadoSesion = 'APPROVED';
        Carbon::setTestNow(Carbon::now()->addSeconds(10));
        $this->getJson("/api/checkout/ordenes/{$uuid}")->assertOk()->assertJsonPath('data.estado', 'aprobada');

        return OrdenPago::where('uuid', $uuid)->firstOrFail();
    }

    public function test_elimina_un_plan_de_pago_unico_comprado_por_la_web_y_conserva_el_rastro_del_pago(): void
    {
        config(['pagos.tipos_web' => ['suscripcion', 'prepago']]);
        $plan = $this->crearPlan(['tipo_plan' => Plan::TIPO_PREPAGO, 'numero_clases' => 12, 'numero_dias' => 30, 'valor' => 140000]);

        $orden = $this->comprarPorLaWeb($plan, ['fecha_inicio' => '2027-02-05']);
        $perPlan = PerPLanes::findOrFail($orden->per_plan_id);

        $this->assertTrue(TransaccionPago::where('per_plan_id', $perPlan->id)->exists(), 'el pago apunta al plan');
        $this->assertSame(1, Factura::where('per_plan_id', $perPlan->id)->count());
        $transacciones = TransaccionPago::count();

        Livewire::actingAs($this->crearUsuario(User::ROL_ADMIN))->test(Editar::class)
            ->call('eliminar', $perPlan->id)
            ->assertEmitted('planEliminado');

        $this->assertNull(PerPLanes::find($perPlan->id));
        $this->assertSame(0, Factura::where('per_plan_id', $perPlan->id)->count());

        // El pago no se borra: queda la orden aprobada y sus transacciones, sin plan.
        $orden->refresh();
        $this->assertSame(OrdenPago::ESTADO_APROBADA, $orden->estado);
        $this->assertNull($orden->per_plan_id);
        $this->assertSame($transacciones, TransaccionPago::count());
        $this->assertSame(0, TransaccionPago::whereNotNull('per_plan_id')->count());

        $rastro = PagoAuditoria::where('entidad_tipo', 'orden')->where('entidad_id', $orden->id)
            ->where('evento', 'plan_eliminado')->firstOrFail();
        $this->assertSame('admin', $rastro->origen);
        $this->assertEquals($perPlan->id, $rastro->detalle['per_plan_id']);
    }

    public function test_no_elimina_el_periodo_de_un_debito_automatico_vigente(): void
    {
        $plan = $this->crearPlan(['nombre_plan' => 'Mes a mes', 'valor' => 149900]);
        $this->comprarPorLaWeb($plan);

        $suscripcion = Suscripcion::firstOrFail();
        $perPlan = PerPLanes::where('suscripcion_id', $suscripcion->id)->firstOrFail();

        Livewire::actingAs($this->crearUsuario(User::ROL_ADMIN))->test(Editar::class)
            ->call('eliminar', $perPlan->id)
            ->assertEmitted('alert')
            ->assertNotEmitted('planEliminado');

        $this->assertNotNull(PerPLanes::find($perPlan->id));
        $this->assertSame(1, Factura::where('per_plan_id', $perPlan->id)->count(), 'no se borra nada a medias');
    }

    public function test_elimina_el_periodo_de_un_debito_ya_cancelado(): void
    {
        $plan = $this->crearPlan(['nombre_plan' => 'Mes a mes', 'valor' => 149900]);
        $this->comprarPorLaWeb($plan);

        $suscripcion = Suscripcion::firstOrFail();
        $suscripcion->forceFill(['estado' => Suscripcion::ESTADO_CANCELADA])->save();
        $perPlan = PerPLanes::where('suscripcion_id', $suscripcion->id)->firstOrFail();

        Livewire::actingAs($this->crearUsuario(User::ROL_ADMIN))->test(Editar::class)
            ->call('eliminar', $perPlan->id)
            ->assertEmitted('planEliminado');

        $this->assertNull(PerPLanes::find($perPlan->id));
        $this->assertSame(0, $suscripcion->cobros()->whereNotNull('per_plan_id')->count());
        $this->assertTrue($suscripcion->cobros()->exists(), 'los cobros se conservan');
    }

    public function test_elimina_un_plan_vendido_en_el_panel(): void
    {
        $persona = $this->crearPersona();
        $plan = $this->crearPlan(['tipo_plan' => Plan::TIPO_PREPAGO, 'numero_clases' => 8, 'valor' => 119000]);

        $ventas = app(VentaPlanService::class);
        $perPlan = $ventas->venderPagoUnico($persona, $plan, $plan->sede_id, '2027-02-01');
        $ventas->emitirFactura($perPlan);

        Livewire::actingAs($this->crearUsuario(User::ROL_ADMIN))->test(Editar::class)
            ->call('eliminar', $perPlan->id)
            ->assertEmitted('planEliminado');

        $this->assertSame(0, PerPLanes::count());
        $this->assertSame(0, Factura::count());
        $this->assertSame(0, PagoAuditoria::where('evento', 'plan_eliminado')->count(), 'sin pago en línea no hay rastro de pagos');
    }

    public function test_un_profesor_no_puede_eliminar_planes(): void
    {
        $persona = $this->crearPersona();
        $plan = $this->crearPlan(['tipo_plan' => Plan::TIPO_PREPAGO, 'numero_clases' => 8, 'valor' => 119000]);
        $perPlan = app(VentaPlanService::class)->venderPagoUnico($persona, $plan, $plan->sede_id, '2027-02-01');

        Livewire::actingAs($this->crearUsuario(User::ROL_PROFESOR))->test(Editar::class)
            ->call('eliminar', $perPlan->id)
            ->assertForbidden();

        $this->assertNotNull(PerPLanes::find($perPlan->id));
    }
}
