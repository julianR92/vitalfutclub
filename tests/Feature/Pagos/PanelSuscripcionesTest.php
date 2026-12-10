<?php

namespace Tests\Feature\Pagos;

use App\Models\Empresa;
use App\Models\PerPLanes;
use App\Models\Suscripcion;
use App\Models\SuscripcionCobro;
use App\Models\TokenPago;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreaDatosVitalfut;
use Tests\Concerns\SimulaPlacetoPay;
use Tests\TestCase;

class PanelSuscripcionesTest extends TestCase
{
    use RefreshDatabase;
    use CreaDatosVitalfut;
    use SimulaPlacetoPay;

    /** @var User */
    private $admin;

    /** @var Suscripcion */
    private $suscripcion;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::create(2027, 1, 10, 10, 0, 0, 'America/Bogota'));
        Storage::fake('public');
        Mail::fake();
        Notification::fake();
        $this->simularPasarela();

        Empresa::create([
            'nit' => '900000000-1', 'razon_social' => 'VitalFut SAS', 'direccion' => 'Calle 1',
            'representante' => 'Rep Legal', 'telefono' => '3000000000', 'correo' => 'empresa@example.com',
        ]);

        $plan = $this->crearPlan(['nombre_plan' => 'Mes a mes', 'valor' => 149900], [
            ['mes_desde' => 1, 'mes_hasta' => null, 'valor' => 129900],
        ]);

        // Compra por la API con el usuario de servicio.
        Sanctum::actingAs($this->crearUsuario(User::ROL_CLIENTE));
        $uuid = $this->postJson('/api/checkout/ordenes', [
            'plan_id' => $plan->id, 'documento' => '1090555666', 'tipo_doc' => 'CC',
            'cliente' => ['nombres' => 'Sofía', 'apellidos' => 'Panel', 'correo' => 'sofia.panel@example.com', 'telefono' => '3004445566', 'fecha_nacimiento' => '2000-02-02'],
            'acepta_terminos' => true, 'acepta_tratamiento_datos' => true, 'acepta_debito_automatico' => true,
        ], ['Idempotency-Key' => Str::random(32)])->json('data.orden');
        $this->p2pEstadoSesion = 'APPROVED';
        Carbon::setTestNow(Carbon::now()->addSeconds(10));
        $this->getJson("/api/checkout/ordenes/{$uuid}")->assertJsonPath('data.estado', 'aprobada');

        $this->suscripcion = Suscripcion::firstOrFail();
        $this->admin = $this->crearUsuario(User::ROL_ADMIN);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_solo_el_admin_ve_el_modulo(): void
    {
        Sanctum::actingAs($this->admin);

        $this->get(route('suscripciones.index'))->assertOk()->assertSee('1090555666')->assertSee('Mes a mes');
        $this->get(route('suscripciones.show', $this->suscripcion))->assertOk()
            ->assertSee('Visa terminada en 1111')
            ->assertSee('Cobro con tarjeta inscrita')
            ->assertSee('activada')
            ->assertDontSee('tok_');
        $this->get(route('pagos.index'))->assertOk()->assertSee('aprobada');

        // La web envió "CC": se guarda con la misma etiqueta que usa el panel.
        $this->assertDatabaseHas('personas', ['documento' => '1090555666', 'tipo_doc' => 'Cedula de ciudadanía']);
    }

    public function test_un_profesor_no_puede_ver_ni_cancelar_suscripciones(): void
    {
        Sanctum::actingAs($this->crearUsuario(User::ROL_PROFESOR));

        $this->get(route('suscripciones.index'))->assertStatus(403);
        $this->get(route('pagos.index'))->assertStatus(403);
        $this->post(route('suscripciones.cancelar', $this->suscripcion), ['modo' => 'inmediata', 'observacion' => 'no autorizado'])->assertStatus(403);

        $this->assertSame(Suscripcion::ESTADO_ACTIVA, $this->suscripcion->fresh()->estado);
    }

    /**
     * "Cobrar ahora" mueve dinero: solo el rol admin. Se prueba con un cobro
     * ya vencido, que un admin sí podría cobrar.
     *
     * @dataProvider rolesSinAccesoAlDebito
     */
    public function test_solo_el_admin_puede_cobrar_ahora(string $rol): void
    {
        $cobro = SuscripcionCobro::where('suscripcion_id', $this->suscripcion->id)
            ->where('estado', SuscripcionCobro::ESTADO_PROGRAMADO)
            ->where('concepto', SuscripcionCobro::CONCEPTO_MENSUALIDAD)
            ->firstOrFail();
        $cobro->forceFill(['fecha_programada' => Carbon::today()->toDateString()])->save();
        $cobrosEnviados = count($this->p2pCobros);

        Sanctum::actingAs($this->crearUsuario($rol));

        $this->get(route('suscripciones.show', $this->suscripcion))->assertStatus(403);
        $this->post(route('suscripciones.cobros.reintentar', $cobro))->assertStatus(403);

        $this->assertCount($cobrosEnviados, $this->p2pCobros, 'no se debe enviar ningún cobro a la pasarela');
        $this->assertSame(SuscripcionCobro::ESTADO_PROGRAMADO, $cobro->fresh()->estado);
        $this->assertSame(0, (int) $cobro->fresh()->intentos);
    }

    public function rolesSinAccesoAlDebito(): array
    {
        return [
            'profesor' => [User::ROL_PROFESOR],
            'recepcion' => [User::ROL_RECEPCION],
            'cliente' => [User::ROL_CLIENTE],
        ];
    }

    public function test_el_admin_cancela_con_baja_inmediata_y_queda_auditado(): void
    {
        Sanctum::actingAs($this->admin);

        $this->post(route('suscripciones.cancelar', $this->suscripcion), ['modo' => 'inmediata'])
            ->assertSessionHasErrors('observacion');

        $this->post(route('suscripciones.cancelar', $this->suscripcion), ['modo' => 'inmediata', 'observacion' => 'Solicitud del acudiente'])
            ->assertSessionHas('success');

        $this->suscripcion->refresh();
        $this->assertSame(Suscripcion::ESTADO_CANCELADA, $this->suscripcion->estado);
        $this->assertSame(Suscripcion::BAJA_ADMIN, $this->suscripcion->motivo_baja);
        $this->assertSame($this->admin->id, (int) $this->suscripcion->cancelada_por);
        $this->assertSame(TokenPago::ESTADO_INVALIDADO, TokenPago::firstOrFail()->estado);
        $this->assertEquals(0, PerPLanes::where('suscripcion_id', $this->suscripcion->id)->value('estado'));
        $this->assertDatabaseHas('pagos_auditoria', ['entidad_tipo' => 'suscripcion', 'evento' => 'baja', 'origen' => 'admin', 'user_id' => $this->admin->id]);
    }

    public function test_cobrar_ahora_solo_aplica_a_cobros_vencidos(): void
    {
        Sanctum::actingAs($this->admin);
        $cobro = SuscripcionCobro::where('concepto', 'mensualidad')->where('numero_ciclo', 2)->firstOrFail();

        $this->post(route('suscripciones.cobros.reintentar', $cobro))->assertSessionHas('error');
        $this->assertCount(1, $this->p2pCobros, 'no se adelantan cobros');

        // Antes del vencimiento la página no ofrece el botón.
        $this->get(route('suscripciones.show', $this->suscripcion))->assertOk()->assertDontSee('data-concepto=', false);

        Carbon::setTestNow(Carbon::parse('2027-02-10 12:00:00', 'America/Bogota'));

        // Con el cobro vencido aparece "Cobrar ahora" con los datos para la confirmación.
        $this->get(route('suscripciones.show', $this->suscripcion))->assertOk()
            ->assertSee('data-concepto="mensualidad"', false)
            ->assertSee('data-monto="129900"', false)
            ->assertSee('data-intentos="0"', false)
            ->assertSee('form-cancelar-debito', false);

        $this->post(route('suscripciones.cobros.reintentar', $cobro))->assertSessionHas('success');
        $this->assertSame('aprobado', $cobro->fresh()->estado);
        $this->assertSame(129900, $this->p2pCobros[1]['total']);
    }

    public function test_la_congelacion_corre_el_proximo_cobro(): void
    {
        Sanctum::actingAs($this->admin);
        $perPlan = PerPLanes::where('suscripcion_id', $this->suscripcion->id)->firstOrFail();

        $this->postJson(route('congelacion.store'), [
            'tipo' => 'I', 'plan_id' => $perPlan->id, 'diferencia' => 7,
            'fecha_inicio' => '2027-01-15', 'fecha_fin' => '2027-01-22', 'observacion' => 'Lesión',
        ])->assertOk()->assertJsonPath('success', true);

        $this->suscripcion->refresh();
        $cobro = SuscripcionCobro::where('concepto', 'mensualidad')->where('numero_ciclo', 2)->firstOrFail();

        $this->assertSame('2027-02-17', $this->suscripcion->proximo_cobro->toDateString());
        $this->assertSame(17, $this->suscripcion->dia_cobro);
        $this->assertSame('2027-02-17', $cobro->fecha_programada->toDateString());
        $this->assertSame('2027-03-17', $cobro->periodo_hasta->toDateString());
        $this->assertSame('2027-02-17', Carbon::parse($perPlan->fresh()->fecha_fin)->toDateString());

        // El día original ya no se cobra.
        Carbon::setTestNow(Carbon::parse('2027-02-10 06:00:00', 'America/Bogota'));
        $this->artisan('suscripciones:cobrar');
        $this->assertCount(1, $this->p2pCobros);
    }
}
