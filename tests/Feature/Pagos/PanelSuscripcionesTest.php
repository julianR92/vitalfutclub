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
            ->assertSee('Débito activado')
            ->assertDontSee('tok_');
        $this->get(route('pagos.index'))->assertOk()->assertSee('aprobada');
        $this->get(route('suscripciones.auditoria', ['origen' => 'todos']))->assertOk()->assertSee('1090555666')->assertDontSee('tok_');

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
        $this->get(route('suscripciones.auditoria'))->assertStatus(403);
        $this->post(route('suscripciones.cobros.reintentar', $cobro))->assertStatus(403);
        // Recibir un pago y dar un descuento también mueven dinero.
        $this->post(route('suscripciones.pagos-en-sede', $this->suscripcion), ['cobro_id' => $cobro->id, 'medio' => 'efectivo'])->assertStatus(403);
        $this->post(route('suscripciones.cobros.descuento', $cobro), ['tipo' => 'porcentaje', 'cantidad' => 50, 'motivo' => 'Sin permiso'])->assertStatus(403);

        $this->assertCount($cobrosEnviados, $this->p2pCobros, 'no se debe enviar ningún cobro a la pasarela');
        $this->assertSame(SuscripcionCobro::ESTADO_PROGRAMADO, $cobro->fresh()->estado);
        $this->assertSame(0, (int) $cobro->fresh()->intentos);
        $this->assertSame(129900, $cobro->fresh()->monto);
        $this->assertNull($cobro->fresh()->medio_pago);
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

    /** Mensualidad 2 (10 de febrero, $129.900). */
    private function mensualidadDos(): SuscripcionCobro
    {
        return SuscripcionCobro::where('suscripcion_id', $this->suscripcion->id)
            ->where('concepto', 'mensualidad')->where('numero_ciclo', 2)->firstOrFail();
    }

    /** Corre el cron de cobros en cada fecha con la tarjeta rechazando. */
    private function rechazarEn(array $fechas): void
    {
        $this->p2pColaCobros = array_fill(0, count($fechas), 'REJECTED');

        foreach ($fechas as $fecha) {
            Carbon::setTestNow(Carbon::parse($fecha.' 06:00:00', 'America/Bogota'));
            $this->artisan('suscripciones:cobrar');
        }
    }

    public function test_cobrar_ahora_cuenta_dentro_de_los_tres_intentos_y_el_ultimo_rechazo_da_de_baja(): void
    {
        // Intento 1: el cron del día de cobro.
        $this->rechazarEn(['2027-02-10']);
        $cobro = $this->mensualidadDos();
        $this->assertSame('programado', $cobro->estado);
        $this->assertSame(1, $cobro->intentos);

        Carbon::setTestNow(Carbon::parse('2027-02-11 11:00:00', 'America/Bogota'));
        Sanctum::actingAs($this->admin);

        // El detalle avisa la suspensión, en qué intento va y qué pasa si se agotan.
        $this->get(route('suscripciones.show', $this->suscripcion))->assertOk()
            ->assertSee('el cliente no puede ingresar a clases')
            ->assertSee('intento 1 de 3')
            ->assertSee('Intento 2 de 3')
            ->assertSee('el débito se da de baja y la tarjeta se elimina')
            ->assertDontSee('La tarjeta sigue inscrita')
            ->assertSee('data-concepto="mensualidad"', false)
            ->assertSee('data-intentos="1"', false)
            ->assertSee('id="form-pago-sede"', false)
            ->assertSee('id="form-descuento"', false);

        // Intento 2 desde el panel: rechazado, queda un intento.
        $this->p2pColaCobros = ['REJECTED', 'REJECTED'];
        $this->post(route('suscripciones.cobros.reintentar', $cobro))->assertSessionHas('error');
        $cobro->refresh();
        $this->assertSame('programado', $cobro->estado);
        $this->assertSame(2, $cobro->intentos);
        $this->assertSame(Suscripcion::ESTADO_EN_MORA, $this->suscripcion->fresh()->estado);
        $this->assertSame(TokenPago::ESTADO_ACTIVO, TokenPago::firstOrFail()->estado);

        // Intento 3 desde el panel: último. Baja del débito e invalidación del token.
        $this->post(route('suscripciones.cobros.reintentar', $cobro))
            ->assertSessionHas('error', function ($mensaje) {
                return strpos($mensaje, 'el débito fue dado de baja y la tarjeta eliminada') !== false;
            });

        $cobro->refresh();
        $this->suscripcion->refresh();
        $this->assertSame('fallido', $cobro->estado);
        $this->assertSame(3, $cobro->intentos);
        $this->assertSame(Suscripcion::ESTADO_CANCELADA, $this->suscripcion->estado);
        $this->assertSame(Suscripcion::BAJA_MORA, $this->suscripcion->motivo_baja);
        $this->assertSame(TokenPago::ESTADO_INVALIDADO, TokenPago::firstOrFail()->estado);
        $this->assertSame(1, $this->p2pInvalidaciones);
        $this->assertCount(4, $this->p2pCobros, 'el alta, 1 intento del cron y 2 del panel');

        // Ya no existe un cuarto intento, ni pago en sede, ni descuento sobre ese cobro.
        $this->post(route('suscripciones.cobros.reintentar', $cobro))->assertSessionHas('error');
        $this->post(route('suscripciones.pagos-en-sede', $this->suscripcion), ['cobro_id' => $cobro->id, 'medio' => 'efectivo'])
            ->assertSessionHas('error');
        $this->post(route('suscripciones.cobros.descuento', $cobro), ['tipo' => 'porcentaje', 'cantidad' => 10, 'motivo' => 'Fuera de tiempo'])
            ->assertSessionHas('error');
        $this->assertCount(4, $this->p2pCobros);
        $this->assertSame(3, $cobro->fresh()->intentos);
        $this->assertSame('fallido', $cobro->fresh()->estado);

        // El detalle muestra la baja y su motivo, y no ofrece cobrar ni recibir el pago.
        $this->get(route('suscripciones.show', $this->suscripcion))->assertOk()
            ->assertSee('Débito dado de baja')
            ->assertSee('se agotaron los intentos de cobro')
            ->assertSee('Tarjeta eliminada.')
            ->assertDontSee('data-concepto=', false)
            ->assertDontSee('id="form-pago-sede"', false);

        // Queda quién lanzó cada cobro.
        $this->assertSame(2, \App\Models\PagoAuditoria::where('entidad_tipo', 'cobro')->where('entidad_id', $cobro->id)
            ->where('evento', 'intento_enviado')->where('origen', 'admin')->where('user_id', $this->admin->id)->count());
    }

    public function test_el_admin_cobra_desde_el_panel_un_cobro_en_reintento_y_reactiva_el_plan(): void
    {
        $this->rechazarEn(['2027-02-10', '2027-02-13']);
        $cobro = $this->mensualidadDos();
        $this->assertSame(2, $cobro->intentos);

        // El cliente fondea la tarjeta y el admin cobra el tercer intento sin esperar al cron.
        Carbon::setTestNow(Carbon::parse('2027-02-14 11:00:00', 'America/Bogota'));
        Sanctum::actingAs($this->admin);
        $this->get(route('suscripciones.show', $this->suscripcion))->assertOk()->assertSee('Intento 3 de 3');
        $this->post(route('suscripciones.cobros.reintentar', $cobro))->assertSessionHas('success');

        $this->suscripcion->refresh();
        $this->assertSame('aprobado', $cobro->fresh()->estado);
        $this->assertSame(3, $cobro->fresh()->intentos);
        $this->assertSame(Suscripcion::ESTADO_ACTIVA, $this->suscripcion->estado);
        $this->assertSame('2027-03-10', $this->suscripcion->proximo_cobro->toDateString(), 'conserva la fecha original');
        $this->assertSame(1, PerPLanes::where('suscripcion_id', $this->suscripcion->id)->where('estado', 1)->count());
        $this->assertSame(TokenPago::ESTADO_ACTIVO, TokenPago::firstOrFail()->estado);
        $this->assertSame(0, $this->p2pInvalidaciones);
    }

    public function test_despues_de_tres_rechazos_del_cron_el_panel_no_puede_cobrar_ni_recibir_el_pago(): void
    {
        $this->rechazarEn(['2027-02-10', '2027-02-13', '2027-02-16']);
        $cobro = $this->mensualidadDos();
        $this->assertSame('fallido', $cobro->estado);
        $this->assertSame(Suscripcion::ESTADO_CANCELADA, $this->suscripcion->fresh()->estado);
        $enviados = count($this->p2pCobros);

        Carbon::setTestNow(Carbon::parse('2027-02-20 11:00:00', 'America/Bogota'));
        Sanctum::actingAs($this->admin);

        $this->post(route('suscripciones.cobros.reintentar', $cobro))->assertSessionHas('error');
        $this->post(route('suscripciones.pagos-en-sede', $this->suscripcion), ['cobro_id' => $cobro->id, 'medio' => 'efectivo'])
            ->assertSessionHas('error');

        $this->assertCount($enviados, $this->p2pCobros, 'ningún cuarto intento posible desde el panel');
        $this->assertSame('fallido', $cobro->fresh()->estado);
        $this->assertNull($cobro->fresh()->medio_pago);
        $this->get(route('suscripciones.index'))->assertOk();
    }

    public function test_el_admin_recibe_un_pago_en_sede_y_pasa_a_la_siguiente_cuota(): void
    {
        $cobro = $this->mensualidadDos();
        Sanctum::actingAs($this->admin);

        // Antes del vencimiento no se recibe (no se adelantan cobros) ni se ofrece el formulario.
        $this->post(route('suscripciones.pagos-en-sede', $this->suscripcion), ['cobro_id' => $cobro->id, 'medio' => 'efectivo'])
            ->assertSessionHas('error');
        $this->assertSame('programado', $cobro->fresh()->estado);
        $this->get(route('suscripciones.show', $this->suscripcion))->assertOk()->assertDontSee('id="form-pago-sede"', false);

        // El día del cobro la tarjeta es rechazada: plan suspendido.
        $this->rechazarEn(['2027-02-10']);
        $this->assertSame(0, PerPLanes::where('suscripcion_id', $this->suscripcion->id)->where('estado', 1)->count());
        $cobrosEnviados = count($this->p2pCobros);

        Carbon::setTestNow(Carbon::parse('2027-02-11 16:00:00', 'America/Bogota'));
        Sanctum::actingAs($this->admin);
        $ruta = route('suscripciones.pagos-en-sede', $this->suscripcion);

        // Validaciones.
        $this->post($ruta, ['cobro_id' => $cobro->id, 'medio' => 'cheque'])->assertSessionHasErrors('medio');
        $this->post($ruta, ['cobro_id' => $cobro->id, 'medio' => 'otro'])->assertSessionHasErrors('observacion');
        $this->post($ruta, ['cobro_id' => 999999, 'medio' => 'efectivo'])->assertSessionHasErrors('cobro_id');
        $this->assertSame('programado', $cobro->fresh()->estado);

        $this->post($ruta, ['cobro_id' => $cobro->id, 'medio' => 'efectivo', 'referencia' => 'R-0045', 'observacion' => 'Pagó la mamá'])
            ->assertSessionHas('success');

        $cobro->refresh();
        $this->suscripcion->refresh();
        $this->assertSame('aprobado', $cobro->estado);
        $this->assertSame('efectivo', $cobro->medio_pago);
        $this->assertSame('R-0045', $cobro->pago_referencia);
        $this->assertSame('Pagó la mamá', $cobro->pago_observacion);
        $this->assertSame($this->admin->id, (int) $cobro->pago_registrado_por);
        $this->assertNull($cobro->transaccion_id);
        $this->assertCount($cobrosEnviados, $this->p2pCobros, 'recibir el pago no cobra la tarjeta');

        // Plan activo con el periodo original, factura y siguiente cuota programada.
        $this->assertSame(Suscripcion::ESTADO_ACTIVA, $this->suscripcion->estado);
        $this->assertSame(2, $this->suscripcion->ciclo_actual);
        $this->assertSame('2027-03-10', $this->suscripcion->proximo_cobro->toDateString());
        $periodo = PerPLanes::where('suscripcion_id', $this->suscripcion->id)->where('estado', 1)->firstOrFail();
        $this->assertSame('2027-02-10', (string) $periodo->fecha_inicio);
        $this->assertSame('2027-03-10', (string) $periodo->fecha_fin);
        $this->assertEquals(129900, $periodo->total_plan);
        $this->assertSame(1, \App\Models\Factura::where('per_plan_id', $periodo->id)->count());
        $siguiente = SuscripcionCobro::where('suscripcion_id', $this->suscripcion->id)->where('concepto', 'mensualidad')->where('numero_ciclo', 3)->firstOrFail();
        $this->assertSame('programado', $siguiente->estado);
        $this->assertSame('2027-03-10', $siguiente->fecha_programada->toDateString());
        $this->assertSame(TokenPago::ESTADO_ACTIVO, TokenPago::firstOrFail()->estado);

        $this->assertDatabaseHas('pagos_auditoria', [
            'entidad_tipo' => 'cobro', 'entidad_id' => $cobro->id, 'evento' => 'pago_manual',
            'origen' => 'admin', 'user_id' => $this->admin->id,
        ]);

        // No se puede registrar dos veces, ni el cron vuelve a cobrar esa cuota.
        $this->post($ruta, ['cobro_id' => $cobro->id, 'medio' => 'efectivo'])->assertSessionHas('error');
        Carbon::setTestNow(Carbon::parse('2027-02-13 06:00:00', 'America/Bogota'));
        $this->artisan('suscripciones:cobrar');
        $this->assertCount($cobrosEnviados, $this->p2pCobros);

        // El detalle muestra cómo se pagó y quién lo registró.
        Sanctum::actingAs($this->admin);
        $this->get(route('suscripciones.show', $this->suscripcion))->assertOk()
            ->assertSee('Pago en sede:')->assertSee('R-0045')->assertSee('Pago recibido en sede')
            ->assertDontSee('el cliente no puede ingresar a clases');
    }

    public function test_no_se_recibe_un_pago_de_un_cobro_de_otro_debito_ni_con_un_cobro_en_la_pasarela(): void
    {
        $cobro = $this->mensualidadDos();

        // Cobro enviado a la pasarela sin respuesta: recibir el pago podría duplicarlo.
        $this->p2pCobroSinRespuesta = true;
        Carbon::setTestNow(Carbon::parse('2027-02-10 06:00:00', 'America/Bogota'));
        $this->artisan('suscripciones:cobrar');
        $this->p2pCobroSinRespuesta = false;
        $this->assertSame('en_proceso', $cobro->fresh()->estado);

        Sanctum::actingAs($this->admin);
        $this->post(route('suscripciones.pagos-en-sede', $this->suscripcion), ['cobro_id' => $cobro->id, 'medio' => 'efectivo'])
            ->assertSessionHas('error');
        $this->post(route('suscripciones.cobros.descuento', $cobro), ['tipo' => 'porcentaje', 'cantidad' => 10, 'motivo' => 'Promo tardía'])
            ->assertSessionHas('error');

        $this->assertSame('en_proceso', $cobro->fresh()->estado);
        $this->assertSame(129900, $cobro->fresh()->monto);
        $this->assertNull($cobro->fresh()->medio_pago);
    }

    public function test_el_admin_aplica_un_descuento_al_siguiente_cobro_y_solo_a_ese(): void
    {
        $cobro = $this->mensualidadDos();
        Sanctum::actingAs($this->admin);
        $ruta = route('suscripciones.cobros.descuento', $cobro);

        // El formulario se ofrece desde antes del vencimiento.
        $this->get(route('suscripciones.show', $this->suscripcion))->assertOk()
            ->assertSee('id="form-descuento"', false)->assertSee('data-original="129900"', false);

        // Validaciones: motivo obligatorio, sin decimales, sin subir el precio ni dejarlo en cero.
        $this->post($ruta, ['tipo' => 'porcentaje', 'cantidad' => 20])->assertSessionHasErrors('motivo');
        $this->post($ruta, ['tipo' => 'valor', 'cantidad' => '20000.5', 'motivo' => 'Promo febrero'])->assertSessionHasErrors('cantidad');
        $this->post($ruta, ['tipo' => 'porcentaje', 'cantidad' => 100, 'motivo' => 'Promo febrero'])->assertSessionHas('error');
        $this->post($ruta, ['tipo' => 'valor', 'cantidad' => 129900, 'motivo' => 'Promo febrero'])->assertSessionHas('error');
        $this->assertSame(129900, $cobro->fresh()->monto);
        $this->assertNull($cobro->fresh()->monto_original);

        // 20 % de descuento.
        $this->post($ruta, ['tipo' => 'porcentaje', 'cantidad' => 20, 'motivo' => 'Promo febrero'])->assertSessionHas('success');

        $cobro->refresh();
        $this->assertSame(103920, $cobro->monto);
        $this->assertSame(129900, $cobro->monto_original);
        $this->assertSame('Promo febrero', $cobro->descuento_motivo);
        $this->assertSame($this->admin->id, (int) $cobro->descuento_por);
        $this->assertNotNull($cobro->descuento_at);
        $this->assertDatabaseHas('pagos_auditoria', [
            'entidad_tipo' => 'cobro', 'entidad_id' => $cobro->id, 'evento' => 'descuento_aplicado',
            'origen' => 'admin', 'user_id' => $this->admin->id,
        ]);
        Mail::assertQueued(\App\Mail\Notificaciones::class, function ($correo) {
            return strpos((string) $correo->detalleCorreo['mensaje'], 'pagarás $103.920 en vez de $129.900') !== false;
        });

        // Cambiarlo a un valor fijo parte del precio original, no del ya rebajado.
        // El formulario envía los pesos con formato colombiano ("$ 30.000").
        $this->post($ruta, ['tipo' => 'valor', 'cantidad' => '$ 30.000', 'motivo' => 'Convenio empresa'])->assertSessionHas('success');
        $this->assertSame(99900, $cobro->fresh()->monto);
        $this->assertSame(129900, $cobro->fresh()->monto_original);

        // El día del cobro se cobra el valor con descuento...
        Carbon::setTestNow(Carbon::parse('2027-02-10 06:00:00', 'America/Bogota'));
        $this->artisan('suscripciones:cobrar');
        $this->assertSame(99900, $this->p2pCobros[1]['total']);
        $this->assertSame('aprobado', $cobro->fresh()->estado);
        $this->assertEquals(99900, PerPLanes::where('suscripcion_id', $this->suscripcion->id)->where('estado', 1)->value('total_plan'));

        // ...y el mes siguiente vuelve a su tarifa.
        $siguiente = SuscripcionCobro::where('suscripcion_id', $this->suscripcion->id)->where('concepto', 'mensualidad')->where('numero_ciclo', 3)->firstOrFail();
        $this->assertSame(129900, $siguiente->monto);
        $this->assertNull($siguiente->monto_original);

        // Un cobro ya pagado no admite descuento.
        Sanctum::actingAs($this->admin);
        $this->post($ruta, ['tipo' => 'porcentaje', 'cantidad' => 10, 'motivo' => 'Fuera de tiempo'])->assertSessionHas('error');
        $this->assertSame(99900, $cobro->fresh()->monto);
    }

    public function test_el_admin_puede_retirar_el_descuento(): void
    {
        $cobro = $this->mensualidadDos();
        Sanctum::actingAs($this->admin);
        $ruta = route('suscripciones.cobros.descuento', $cobro);

        $this->post($ruta, ['tipo' => 'valor', 'cantidad' => 29900, 'motivo' => 'Promo amigos'])->assertSessionHas('success');
        $this->assertSame(100000, $cobro->fresh()->monto);
        $this->get(route('suscripciones.show', $this->suscripcion))->assertOk()->assertSee('Promo amigos')->assertSee('Quitar el descuento');

        $this->post($ruta, ['tipo' => 'quitar'])->assertSessionHas('success');

        $cobro->refresh();
        $this->assertSame(129900, $cobro->monto);
        $this->assertNull($cobro->monto_original);
        $this->assertNull($cobro->descuento_motivo);
        $this->assertNull($cobro->descuento_por);
        $this->assertDatabaseHas('pagos_auditoria', ['entidad_id' => $cobro->id, 'evento' => 'descuento_retirado', 'user_id' => $this->admin->id]);
    }

    public function test_la_auditoria_muestra_quien_hizo_cada_accion_y_se_puede_filtrar(): void
    {
        $cobro = $this->mensualidadDos();
        Sanctum::actingAs($this->admin);
        $this->post(route('suscripciones.cobros.descuento', $cobro), ['tipo' => 'porcentaje', 'cantidad' => 10, 'motivo' => 'Promo aniversario'])
            ->assertSessionHas('success');

        // Por defecto: acciones de los usuarios del panel, con nombre y cliente.
        $this->get(route('suscripciones.auditoria'))->assertOk()
            ->assertSee('Promo aniversario')
            ->assertSee($this->admin->name)
            ->assertSee($this->admin->email)
            ->assertSee('1090555666')
            ->assertSee('débito #'.$this->suscripcion->id);

        // Filtros: por usuario, por acción, por origen, por fecha y por débito.
        $otro = $this->crearUsuario(User::ROL_ADMIN);
        Sanctum::actingAs($this->admin);
        $this->get(route('suscripciones.auditoria', ['usuario' => $otro->id]))->assertOk()->assertDontSee('Promo aniversario');
        $this->get(route('suscripciones.auditoria', ['usuario' => $this->admin->id, 'evento' => 'descuento_aplicado']))->assertOk()->assertSee('Promo aniversario');
        $this->get(route('suscripciones.auditoria', ['evento' => 'pago_manual']))->assertOk()->assertDontSee('Promo aniversario');
        $this->get(route('suscripciones.auditoria', ['origen' => 'cron']))->assertOk()->assertDontSee('Promo aniversario');
        $this->get(route('suscripciones.auditoria', ['origen' => 'todos', 'suscripcion' => $this->suscripcion->id]))->assertOk()
            ->assertSee('Promo aniversario')->assertSee('Débito activado');
        $this->get(route('suscripciones.auditoria', ['desde' => '2027-01-11']))->assertOk()->assertDontSee('Promo aniversario');
        $this->get(route('suscripciones.auditoria', ['desde' => '2027-01-10', 'hasta' => '2027-01-10']))->assertOk()->assertSee('Promo aniversario');
        // Un filtro mal escrito no rompe la página.
        $this->get(route('suscripciones.auditoria', ['desde' => 'ayer', 'usuario' => 'x']))->assertOk();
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
