<?php

namespace Tests\Feature\Pagos;

use App\Models\Empresa;
use App\Models\Factura;
use App\Models\OrdenPago;
use App\Models\PagoAuditoria;
use App\Models\PerPLanes;
use App\Models\Persona;
use App\Models\Plan;
use App\Models\Seguro;
use App\Models\Suscripcion;
use App\Models\SuscripcionCobro;
use App\Models\TokenPago;
use App\Models\TransaccionPago;
use App\Models\User;
use App\Services\Pagos\SuscripcionService;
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

class CicloSuscripcionTest extends TestCase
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

        Sanctum::actingAs($this->crearUsuario(User::ROL_CLIENTE));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function planDebito(array $atributos = [], ?array $tarifas = null): Plan
    {
        return $this->crearPlan(array_merge(['nombre_plan' => 'Vitalfutbolero', 'valor' => 149000], $atributos), $tarifas ?? [
            ['mes_desde' => 1, 'mes_hasta' => 2, 'valor' => 75000],
            ['mes_desde' => 3, 'mes_hasta' => null, 'valor' => 119900],
        ]);
    }

    /** Compra completa por la API: tarjeta inscrita y mes 1 cobrado. */
    private function contratar(Plan $plan, array $extra = []): Suscripcion
    {
        $this->p2pEstadoSesion = 'PENDING';

        $uuid = $this->postJson('/api/checkout/ordenes', array_merge([
            'plan_id' => $plan->id,
            'documento' => (string) random_int(1000000000, 1999999999),
            'tipo_doc' => 'CC',
            'cliente' => [
                'nombres' => 'Laura', 'apellidos' => 'Débito', 'correo' => Str::lower(Str::random(8)).'@example.com',
                'telefono' => '3001112233', 'fecha_nacimiento' => '1999-01-01',
            ],
            'acepta_terminos' => true, 'acepta_tratamiento_datos' => true, 'acepta_debito_automatico' => true,
        ], $extra), ['Idempotency-Key' => Str::random(32)])->assertStatus(201)->json('data.orden');

        $this->p2pEstadoSesion = 'APPROVED';
        Carbon::setTestNow(Carbon::now()->addSeconds(10));
        $this->getJson("/api/checkout/ordenes/{$uuid}")->assertOk()->assertJsonPath('data.estado', 'aprobada');

        return Suscripcion::where('orden_id', OrdenPago::where('uuid', $uuid)->value('id'))->firstOrFail();
    }

    private function irA(string $fecha): void
    {
        Carbon::setTestNow(Carbon::parse($fecha.' 06:00:00', 'America/Bogota'));
    }

    public function test_cobra_cada_mes_con_la_tarifa_del_mes_y_abre_un_nuevo_periodo(): void
    {
        // Inicia el 31 de enero: el cobro se ancla al día 31 (o al último día del mes).
        $suscripcion = $this->contratar($this->planDebito());
        $this->assertSame('2027-02-28', $suscripcion->proximo_cobro->toDateString());

        // Antes de la fecha no se cobra nada.
        $this->irA('2027-02-27');
        $this->artisan('suscripciones:cobrar')->assertExitCode(0);
        $this->assertCount(1, $this->p2pCobros);

        // Mes 2: todavía tarifa promocional.
        $this->irA('2027-02-28');
        $this->artisan('suscripciones:cobrar')->assertExitCode(0);
        $this->assertCount(2, $this->p2pCobros);
        $this->assertSame(75000, $this->p2pCobros[1]['total']);

        $suscripcion->refresh();
        $this->assertSame(2, $suscripcion->ciclo_actual);
        $this->assertSame('2027-03-31', $suscripcion->proximo_cobro->toDateString(), 'vuelve al día 31');
        $this->assertSame(1, PerPLanes::where('suscripcion_id', $suscripcion->id)->where('estado', 1)->count(), 'un solo periodo activo');
        $this->assertSame(2, PerPLanes::where('suscripcion_id', $suscripcion->id)->count());
        $this->assertSame(2, Factura::count());

        $periodo = PerPLanes::where('suscripcion_id', $suscripcion->id)->where('estado', 1)->first();
        $this->assertSame('2027-02-28', (string) $periodo->fecha_inicio);
        $this->assertSame('2027-03-31', (string) $periodo->fecha_fin);

        // Repetir el comando el mismo día no vuelve a cobrar.
        $this->artisan('suscripciones:cobrar')->assertExitCode(0);
        $this->assertCount(2, $this->p2pCobros);

        // Mes 3: termina la promoción.
        $this->irA('2027-03-31');
        $this->artisan('suscripciones:cobrar')->assertExitCode(0);
        $this->assertSame(119900, $this->p2pCobros[2]['total']);
        $this->assertEquals(119900, PerPLanes::where('suscripcion_id', $suscripcion->id)->where('estado', 1)->value('total_plan'));
        $this->assertSame('2027-04-30', $suscripcion->fresh()->proximo_cobro->toDateString());
    }

    public function test_el_primer_rechazo_suspende_el_plan_y_al_tercero_se_da_de_baja_y_se_invalida_la_tarjeta(): void
    {
        $suscripcion = $this->contratar($this->planDebito());
        $periodo = PerPLanes::where('suscripcion_id', $suscripcion->id)->first();
        $this->p2pColaCobros = ['REJECTED', 'REJECTED', 'REJECTED'];

        // Intento 1 (día del cobro): el plan se suspende de inmediato.
        $this->irA('2027-02-28');
        $this->artisan('suscripciones:cobrar');
        $this->artisan('control:diario');
        $cobro = SuscripcionCobro::where('concepto', 'mensualidad')->where('numero_ciclo', 2)->firstOrFail();
        $this->assertSame(1, $cobro->intentos);
        $this->assertSame('programado', $cobro->estado);
        $this->assertSame('2027-03-03', $cobro->proximo_intento->toDateString(), 'el reintento es a los 3 días');
        // Motivo en palabras para el panel y para el correo al cliente.
        $this->assertSame('Fondos o cupo insuficiente en la tarjeta', $cobro->mensaje);
        Mail::assertQueued(\App\Mail\Notificaciones::class, function ($correo) {
            $mensaje = (string) $correo->detalleCorreo['mensaje'];

            return strpos($mensaje, '(intento 1 de 3)') !== false
                && strpos($mensaje, 'Motivo: Fondos o cupo insuficiente en la tarjeta.') !== false
                && strpos($mensaje, 'Tu plan queda suspendido') !== false
                && strpos($mensaje, 'Volveremos a intentarlo el 2027-03-03') !== false
                && strpos($mensaje, 'Si los 3 intentos fallan daremos de baja el plan y eliminaremos los datos de tu tarjeta') !== false;
        });
        $this->assertSame(Suscripcion::ESTADO_EN_MORA, $suscripcion->fresh()->estado);
        $this->assertEquals(0, $periodo->fresh()->estado, 'sin pago no hay acceso desde el primer rechazo');
        $this->assertSame(TokenPago::ESTADO_ACTIVO, TokenPago::firstOrFail()->estado, 'mientras queden intentos la tarjeta sigue inscrita');
        $this->assertTrue(PagoAuditoria::where('entidad_tipo', 'suscripcion')->where('evento', 'plan_suspendido')->exists());

        // En mora el cliente no puede comprar otro plan.
        $persona = Persona::findOrFail($suscripcion->persona_id);
        $this->postJson('/api/checkout/cliente', ['documento' => $persona->documento])->assertJsonPath('data.puede_comprar', false);

        // Entre un intento y otro no se cobra.
        foreach (['2027-03-01', '2027-03-02'] as $dia) {
            $this->irA($dia);
            $this->artisan('suscripciones:cobrar');
        }
        $this->assertCount(2, $this->p2pCobros);

        // Intento 2, a los 3 días.
        $this->irA('2027-03-03');
        $this->artisan('suscripciones:cobrar');
        $this->assertSame(2, $cobro->fresh()->intentos);
        $this->assertSame('2027-03-06', $cobro->fresh()->proximo_intento->toDateString());
        $this->assertSame(0, $this->p2pInvalidaciones);

        // Intento 3: último permitido. Baja total e invalidación del token en la pasarela.
        $this->irA('2027-03-06');
        $this->artisan('suscripciones:cobrar');

        $suscripcion->refresh();
        $cobro->refresh();
        $this->assertSame('fallido', $cobro->estado);
        $this->assertSame(3, $cobro->intentos);
        $this->assertNull($cobro->proximo_intento);
        $this->assertSame(Suscripcion::ESTADO_CANCELADA, $suscripcion->estado);
        $this->assertSame(Suscripcion::BAJA_MORA, $suscripcion->motivo_baja);
        $this->assertNull($suscripcion->proximo_cobro);
        $this->assertSame('2027-03-06', $suscripcion->fecha_fin->toDateString());
        $this->assertEquals(0, $periodo->fresh()->estado);
        $this->assertSame(TokenPago::ESTADO_INVALIDADO, TokenPago::firstOrFail()->estado, 'al tercer rechazo se invalida el token');
        $this->assertSame(1, $this->p2pInvalidaciones);
        Mail::assertQueued(\App\Mail\Notificaciones::class, function ($correo) {
            $mensaje = (string) $correo->detalleCorreo['mensaje'];

            return strpos($mensaje, 'después de 3 intentos no fue posible cobrar') !== false
                && strpos($mensaje, 'eliminamos los datos de tu tarjeta') !== false
                && strpos($mensaje, 'Puedes inscribirte de nuevo') !== false;
        });

        // Tres intentos, tres referencias distintas, una invalidación aprobada: todo auditado.
        $intentos = TransaccionPago::where('suscripcion_cobro_id', $cobro->id)->orderBy('id')->get();
        $this->assertCount(3, $intentos);
        $this->assertCount(3, $intentos->pluck('referencia')->unique());
        $this->assertSame(['rechazado', 'rechazado', 'rechazado'], $intentos->pluck('estado')->all());
        $this->assertSame(1, TransaccionPago::where('operacion', 'invalidate')->where('estado', 'aprobado')->count());
        $this->assertSame(2, PagoAuditoria::where('entidad_tipo', 'cobro')->where('evento', 'rechazado_reintento')->count());
        $fallido = PagoAuditoria::where('entidad_tipo', 'cobro')->where('evento', 'fallido')->firstOrFail();
        $this->assertSame('51', $fallido->detalle['razon']);
        $this->assertSame(3, $fallido->detalle['intento']);
        $this->assertFalse($fallido->detalle['no_recuperable']);
        $this->assertTrue(PagoAuditoria::where('entidad_tipo', 'suscripcion')->where('evento', 'baja')->exists());
        $this->assertTrue(PagoAuditoria::where('entidad_tipo', 'token')->where('evento', 'invalidado')->exists());

        // No existe un cuarto intento: ni el cron ni control:diario tocan nada más.
        foreach (['2027-03-09', '2027-03-12', '2027-04-06'] as $dia) {
            $this->irA($dia);
            $this->artisan('suscripciones:cobrar');
            $this->artisan('control:diario');
            $this->artisan('pagos:sonda');
        }
        $this->assertCount(4, $this->p2pCobros, 'el alta y los 3 intentos: ni uno más');
        $this->assertSame('fallido', $cobro->fresh()->estado);
        $this->assertSame(1, $this->p2pInvalidaciones);

        // Dado de baja, el cliente puede inscribirse de nuevo por la web.
        $this->postJson('/api/checkout/cliente', ['documento' => $persona->documento])->assertJsonPath('data.puede_comprar', true);
    }

    /**
     * @dataProvider rechazosNoRecuperables
     */
    public function test_un_rechazo_no_recuperable_da_de_baja_e_invalida_el_token_al_primer_intento(string $resultado, string $razon): void
    {
        $suscripcion = $this->contratar($this->planDebito());
        $this->p2pColaCobros = [$resultado];

        $this->irA('2027-02-28');
        $this->artisan('suscripciones:cobrar');

        $suscripcion->refresh();
        $cobro = SuscripcionCobro::where('concepto', 'mensualidad')->where('numero_ciclo', 2)->firstOrFail();
        $this->assertSame('fallido', $cobro->estado);
        $this->assertSame(1, $cobro->intentos, 'no se reintenta una tarjeta que el banco dio por inservible');
        $this->assertNull($cobro->proximo_intento);
        $this->assertSame(Suscripcion::ESTADO_CANCELADA, $suscripcion->estado);
        $this->assertSame(Suscripcion::BAJA_TARJETA, $suscripcion->motivo_baja);
        $this->assertSame(TokenPago::ESTADO_INVALIDADO, TokenPago::firstOrFail()->estado);
        $this->assertSame(1, $this->p2pInvalidaciones, 'invalidación inmediata');
        $this->assertSame(0, PerPLanes::where('suscripcion_id', $suscripcion->id)->where('estado', 1)->count());

        $fallido = PagoAuditoria::where('entidad_tipo', 'cobro')->where('evento', 'fallido')->firstOrFail();
        $this->assertTrue($fallido->detalle['no_recuperable']);
        $this->assertSame($razon, $fallido->detalle['razon']);
        $this->assertFalse(PagoAuditoria::where('evento', 'rechazado_reintento')->exists());

        // Al cliente no se le detalla robo, pérdida ni bloqueo.
        Mail::assertQueued(\App\Mail\Notificaciones::class, function ($correo) {
            $mensaje = (string) $correo->detalleCorreo['mensaje'];

            return strpos($mensaje, 'la tarjeta inscrita ya no puede usarse') !== false
                && stripos($mensaje, 'robad') === false && stripos($mensaje, 'perdid') === false;
        });
        $this->assertStringNotContainsStringIgnoringCase('robad', (string) $cobro->mensaje);

        // Ningún intento posterior.
        foreach (['2027-03-03', '2027-03-06'] as $dia) {
            $this->irA($dia);
            $this->artisan('suscripciones:cobrar');
        }
        $this->assertCount(2, $this->p2pCobros);
    }

    public function rechazosNoRecuperables(): array
    {
        return [
            'por codigo tarjeta vencida' => ['REJECTED:54', '54'],
            'por codigo retener tarjeta' => ['REJECTED:07', '07'],
            'por el texto de la pasarela' => ['REJECTED:R9:Tarjeta robada', 'R9'],
        ];
    }

    public function test_un_cobro_que_ya_agoto_los_intentos_nunca_se_envia_a_la_pasarela(): void
    {
        $suscripcion = $this->contratar($this->planDebito());
        $cobro = SuscripcionCobro::where('concepto', 'mensualidad')->where('numero_ciclo', 2)->firstOrFail();
        // Estado imposible en el flujo normal: la guarda no depende de cómo se llegó a él.
        $cobro->forceFill(['intentos' => 3])->save();

        $this->irA('2027-02-28');
        $this->artisan('suscripciones:cobrar');

        $this->assertCount(1, $this->p2pCobros, 'no se envía un cuarto intento');
        $this->assertSame('fallido', $cobro->fresh()->estado);
        $this->assertSame(Suscripcion::ESTADO_CANCELADA, $suscripcion->fresh()->estado);
        $this->assertSame(TokenPago::ESTADO_INVALIDADO, TokenPago::firstOrFail()->estado);
    }

    public function test_el_cron_da_de_baja_un_debito_que_quedo_en_mora_con_el_cobro_fallido(): void
    {
        $suscripcion = $this->contratar($this->planDebito());
        $this->p2pColaCobros = ['REJECTED'];
        $this->irA('2027-02-28');
        $this->artisan('suscripciones:cobrar');

        // Registro de la lógica anterior (o de una caída a mitad del rechazo
        // definitivo): cobro "fallido", débito en mora y tarjeta inscrita.
        $cobro = SuscripcionCobro::where('concepto', 'mensualidad')->where('numero_ciclo', 2)->firstOrFail();
        $cobro->forceFill(['estado' => 'fallido', 'intentos' => 3, 'proximo_intento' => null])->save();
        $this->assertSame(Suscripcion::ESTADO_EN_MORA, $suscripcion->fresh()->estado);

        $this->irA('2027-03-10');
        $this->artisan('suscripciones:cobrar');

        $suscripcion->refresh();
        $this->assertSame(Suscripcion::ESTADO_CANCELADA, $suscripcion->estado);
        $this->assertSame(Suscripcion::BAJA_MORA, $suscripcion->motivo_baja);
        $this->assertSame(TokenPago::ESTADO_INVALIDADO, TokenPago::firstOrFail()->estado);
        $this->assertCount(2, $this->p2pCobros, 'la reconciliación no cobra');
    }

    public function test_si_la_pasarela_no_responde_al_invalidar_la_sonda_lo_reintenta(): void
    {
        $suscripcion = $this->contratar($this->planDebito());
        $this->p2pColaCobros = ['REJECTED:54'];
        $this->p2pInvalidacionSinRespuesta = true;

        $this->irA('2027-02-28');
        $this->artisan('suscripciones:cobrar');

        // La baja no depende de la pasarela; la invalidación queda pendiente.
        $this->assertSame(Suscripcion::ESTADO_CANCELADA, $suscripcion->fresh()->estado);
        $this->assertSame(TokenPago::ESTADO_ACTIVO, TokenPago::firstOrFail()->estado);
        $this->assertTrue(PagoAuditoria::where('entidad_tipo', 'token')->where('evento', 'invalidacion_pendiente')->exists());

        // Aunque el token siga "activo", ya no se puede cobrar con él.
        $this->irA('2027-03-03');
        $this->artisan('suscripciones:cobrar');
        $this->assertCount(2, $this->p2pCobros);

        $this->p2pInvalidacionSinRespuesta = false;
        $this->artisan('pagos:sonda')->assertExitCode(0);

        $this->assertSame(TokenPago::ESTADO_INVALIDADO, TokenPago::firstOrFail()->estado);
        $this->assertSame(1, $this->p2pInvalidaciones);
    }

    public function test_un_reintento_aprobado_reactiva_el_plan_y_conserva_el_periodo_original(): void
    {
        $suscripcion = $this->contratar($this->planDebito());
        $this->p2pColaCobros = ['REJECTED', 'APPROVED'];

        $this->irA('2027-02-28');
        $this->artisan('suscripciones:cobrar');
        $this->assertSame(Suscripcion::ESTADO_EN_MORA, $suscripcion->fresh()->estado);
        $this->assertSame(0, PerPLanes::where('suscripcion_id', $suscripcion->id)->where('estado', 1)->count());

        $this->irA('2027-03-03');
        $this->artisan('suscripciones:cobrar');

        $suscripcion->refresh();
        $this->assertSame(Suscripcion::ESTADO_ACTIVA, $suscripcion->estado);
        $this->assertSame(2, $suscripcion->ciclo_actual);
        // El periodo conserva su fecha original aunque se haya pagado 3 días después.
        $this->assertSame('2027-03-31', $suscripcion->proximo_cobro->toDateString());
        $this->assertSame(31, $suscripcion->dia_cobro);

        $activo = PerPLanes::where('suscripcion_id', $suscripcion->id)->where('estado', 1)->get();
        $this->assertCount(1, $activo, 'el plan vuelve a estar activo');
        $this->assertSame('2027-02-28', (string) $activo[0]->fecha_inicio);
        $this->assertSame('2027-03-31', (string) $activo[0]->fecha_fin);
        $this->assertSame('tarjeta', SuscripcionCobro::where('concepto', 'mensualidad')->where('numero_ciclo', 2)->value('medio_pago'));
    }

    public function test_un_pago_recibido_cuando_el_mes_ya_paso_reinicia_el_periodo_el_dia_del_pago(): void
    {
        // Con reintentos muy espaciados el cobro puede seguir en reintento
        // cuando su mes ya pasó completo.
        config(['pagos.reintento_intervalo_dias' => 20]);
        $suscripcion = $this->contratar($this->planDebito());
        $this->p2pColaCobros = ['REJECTED', 'REJECTED'];

        foreach (['2027-02-28', '2027-03-20'] as $dia) {
            $this->irA($dia);
            $this->artisan('suscripciones:cobrar');
        }

        $cobro = SuscripcionCobro::where('concepto', 'mensualidad')->where('numero_ciclo', 2)->firstOrFail();
        $this->assertSame('programado', $cobro->estado);
        $this->assertSame(2, $cobro->intentos);
        $this->assertSame('2027-04-09', $cobro->proximo_intento->toDateString());

        // Paga en la sede el 5 de abril: el periodo original (28-feb a 31-mar) ya pasó completo.
        $this->irA('2027-04-05');
        app(SuscripcionService::class)->registrarPagoManual($cobro, 'efectivo', 'R-77', null, null);

        $suscripcion->refresh();
        $cobro->refresh();
        $this->assertSame('aprobado', $cobro->estado);
        $this->assertSame('efectivo', $cobro->medio_pago);
        $this->assertSame('R-77', $cobro->pago_referencia);
        $this->assertNull($cobro->transaccion_id);
        $this->assertNull($cobro->proximo_intento);
        $this->assertCount(3, $this->p2pCobros, 'no se hizo ningún cargo a la tarjeta');

        $this->assertSame(Suscripcion::ESTADO_ACTIVA, $suscripcion->estado);
        $this->assertSame(2, $suscripcion->ciclo_actual);
        $this->assertSame(5, $suscripcion->dia_cobro, 'el día de cobro pasa al día del pago');
        $this->assertSame('2027-05-05', $suscripcion->proximo_cobro->toDateString());

        $activo = PerPLanes::where('suscripcion_id', $suscripcion->id)->where('estado', 1)->firstOrFail();
        $this->assertSame('2027-04-05', (string) $activo->fecha_inicio);
        $this->assertSame('2027-05-05', (string) $activo->fecha_fin);
        $this->assertTrue(PagoAuditoria::where('entidad_tipo', 'cobro')->where('evento', 'periodo_reiniciado')->exists());
        $this->assertTrue(PagoAuditoria::where('entidad_tipo', 'cobro')->where('evento', 'pago_manual')->exists());

        // La siguiente cuota se cobra sola a la tarjeta, que sigue inscrita.
        $siguiente = SuscripcionCobro::where('concepto', 'mensualidad')->where('numero_ciclo', 3)->firstOrFail();
        $this->assertSame('2027-05-05', $siguiente->fecha_programada->toDateString());
        $this->assertSame(TokenPago::ESTADO_ACTIVO, TokenPago::firstOrFail()->estado);

        // El reintento que estaba programado para el 9 de abril ya no se cobra.
        $this->irA('2027-04-09');
        $this->artisan('suscripciones:cobrar');
        $this->assertCount(3, $this->p2pCobros);

        $this->irA('2027-05-05');
        $this->artisan('suscripciones:cobrar');
        $this->assertCount(4, $this->p2pCobros);
        $this->assertSame(3, $suscripcion->fresh()->ciclo_actual);
    }

    public function test_cancelar_sin_preaviso_un_debito_en_mora_anula_la_deuda_y_termina(): void
    {
        $servicio = app(SuscripcionService::class);
        $suscripcion = $this->contratar($this->planDebito());
        $this->p2pColaCobros = ['REJECTED'];

        $this->irA('2027-02-28');
        $this->artisan('suscripciones:cobrar');
        $this->assertSame(Suscripcion::ESTADO_EN_MORA, $suscripcion->fresh()->estado);

        $this->irA('2027-03-01');
        $servicio->cancelar($suscripcion->fresh(), true, 'No va a continuar');

        $suscripcion->refresh();
        $this->assertSame(Suscripcion::ESTADO_CANCELACION_PROGRAMADA, $suscripcion->estado);
        $this->assertNull($suscripcion->proximo_cobro);
        $this->assertSame('cancelado', SuscripcionCobro::where('concepto', 'mensualidad')->where('numero_ciclo', 2)->value('estado'));
        // El débito terminó: ahí sí se elimina la tarjeta.
        $this->assertSame(TokenPago::ESTADO_INVALIDADO, TokenPago::firstOrFail()->estado);

        // No se reintenta el cobro anulado y al día siguiente queda cancelada.
        $this->irA('2027-03-03');
        $this->artisan('suscripciones:cobrar');
        $this->assertCount(2, $this->p2pCobros);
        $this->assertSame(Suscripcion::ESTADO_CANCELADA, $suscripcion->fresh()->estado);
    }

    public function test_cancelacion_con_preaviso_en_mora_sigue_en_reintento_y_se_da_de_baja_al_agotar_los_intentos(): void
    {
        $servicio = app(SuscripcionService::class);
        $suscripcion = $this->contratar($this->planDebito(['preaviso_cancelacion_dias' => 30]));
        $this->p2pColaCobros = ['REJECTED', 'REJECTED', 'REJECTED'];

        $this->irA('2027-02-28');
        $this->artisan('suscripciones:cobrar');

        // Pide cancelar el 1 de marzo: efectiva el 31. La mensualidad vencida sigue en reintento.
        $this->irA('2027-03-01');
        $evaluacion = $servicio->cancelar($suscripcion->fresh(), false, 'Se retira');
        $this->assertSame('2027-03-31', $evaluacion['fecha_efectiva']->toDateString());

        $cobro = SuscripcionCobro::where('concepto', 'mensualidad')->where('numero_ciclo', 2)->firstOrFail();
        $this->assertSame('programado', $cobro->estado, 'todavía se puede cobrar o recibir');
        $this->assertSame(Suscripcion::ESTADO_CANCELACION_PROGRAMADA, $suscripcion->fresh()->estado);
        $this->assertNotNull($suscripcion->fresh()->proximo_cobro);
        $this->assertSame(TokenPago::ESTADO_ACTIVO, TokenPago::firstOrFail()->estado);

        $this->irA('2027-03-03');
        $this->artisan('suscripciones:cobrar');
        $this->assertSame(Suscripcion::ESTADO_CANCELACION_PROGRAMADA, $suscripcion->fresh()->estado);

        // Tercer rechazo: baja y tarjeta eliminada, sin esperar a la fecha efectiva.
        $this->irA('2027-03-06');
        $this->artisan('suscripciones:cobrar');

        $suscripcion->refresh();
        $this->assertSame(Suscripcion::ESTADO_CANCELADA, $suscripcion->estado);
        $this->assertNull($suscripcion->proximo_cobro);
        $this->assertSame('fallido', $cobro->fresh()->estado);
        $this->assertSame(TokenPago::ESTADO_INVALIDADO, TokenPago::firstOrFail()->estado);
        $this->assertCount(4, $this->p2pCobros, 'el alta y los 3 intentos');
    }

    public function test_al_cobrar_el_ultimo_mes_se_da_de_baja_el_token_y_luego_finaliza(): void
    {
        $plan = $this->planDebito(['duracion_meses' => 2], [['mes_desde' => 1, 'mes_hasta' => null, 'valor' => 129900]]);
        $suscripcion = $this->contratar($plan);

        $this->irA('2027-02-28');
        $this->artisan('suscripciones:cobrar');

        $suscripcion->refresh();
        $this->assertSame(2, $suscripcion->ciclo_actual);
        $this->assertNull($suscripcion->proximo_cobro, 'no hay mes 3');
        $this->assertSame('2027-03-31', $suscripcion->fecha_fin->toDateString());
        $this->assertSame(TokenPago::ESTADO_INVALIDADO, TokenPago::firstOrFail()->estado, 'token dado de baja con el último cobro');
        $this->assertSame(Suscripcion::ESTADO_ACTIVA, $suscripcion->estado, 'sigue con servicio hasta el fin del periodo');
        $this->assertFalse(SuscripcionCobro::where('numero_ciclo', 3)->exists());

        // Termina el último periodo: control:diario expira el plan y la suscripción finaliza.
        $this->irA('2027-04-01');
        $this->artisan('suscripciones:cobrar');
        $this->artisan('control:diario');

        $this->assertSame(Suscripcion::ESTADO_FINALIZADA, $suscripcion->fresh()->estado);
        $this->assertSame(0, PerPLanes::where('suscripcion_id', $suscripcion->id)->where('estado', 1)->count());
        $this->assertCount(2, $this->p2pCobros);
    }

    public function test_el_seguro_se_cobra_aparte_a_los_dias_configurados_y_su_fallo_no_tumba_el_plan(): void
    {
        $plan = $this->planDebito(['seguro_modo' => 'obligatorio', 'seguro_valor' => 59000, 'seguro_dias_cobro' => 15]);
        $suscripcion = $this->contratar($plan);

        $seguro = SuscripcionCobro::where('concepto', 'seguro')->firstOrFail();
        $this->assertSame('2027-02-15', $seguro->fecha_programada->toDateString());
        $this->assertSame(0, Seguro::count());

        $this->irA('2027-02-15');
        $this->artisan('suscripciones:cobrar');

        $this->assertSame('aprobado', $seguro->fresh()->estado);
        $this->assertSame(59000, $this->p2pCobros[1]['total']);
        $cobertura = Seguro::firstOrFail();
        $this->assertSame('2028-02-15', $cobertura->vigente_hasta->toDateString());
        $this->assertTrue(SuscripcionCobro::where('concepto', 'seguro')->where('numero_ciclo', 2)->where('estado', 'programado')->exists(), 'renovación anual programada');
    }

    public function test_si_el_seguro_falla_tres_veces_se_invalida_la_tarjeta_y_el_plan_termina_al_fin_del_mes_pagado(): void
    {
        $plan = $this->planDebito(['seguro_modo' => 'obligatorio', 'seguro_valor' => 59000, 'seguro_dias_cobro' => 5]);
        $suscripcion = $this->contratar($plan);
        $this->p2pColaCobros = ['REJECTED', 'REJECTED', 'REJECTED'];

        // Un intento cada 3 días; el cliente recibe aviso desde el primero.
        $this->irA('2027-02-05');
        $this->artisan('suscripciones:cobrar');
        $seguro = SuscripcionCobro::where('suscripcion_id', $suscripcion->id)->where('concepto', 'seguro')->firstOrFail();
        $this->assertSame('programado', $seguro->estado);
        $this->assertSame(Suscripcion::ESTADO_ACTIVA, $suscripcion->fresh()->estado, 'el seguro no suspende el plan');
        Mail::assertQueued(\App\Mail\Notificaciones::class, function ($correo) {
            $mensaje = (string) $correo->detalleCorreo['mensaje'];

            return strpos($mensaje, 'no fue posible cobrar el seguro') !== false && strpos($mensaje, '(intento 1 de 3)') !== false;
        });

        foreach (['2027-02-08', '2027-02-11'] as $dia) {
            $this->irA($dia);
            $this->artisan('suscripciones:cobrar');
        }

        $seguro->refresh();
        $suscripcion->refresh();
        $this->assertSame('fallido', $seguro->estado);
        $this->assertSame(3, $seguro->intentos);
        $this->assertSame(0, Seguro::count());

        // Token invalidado, sin más cobros, y el plan sigue hasta el fin del mes ya pagado.
        $this->assertSame(TokenPago::ESTADO_INVALIDADO, TokenPago::firstOrFail()->estado);
        $this->assertSame(1, $this->p2pInvalidaciones);
        $this->assertSame(Suscripcion::ESTADO_CANCELACION_PROGRAMADA, $suscripcion->estado);
        $this->assertSame(Suscripcion::BAJA_MORA, $suscripcion->motivo_baja);
        $this->assertNull($suscripcion->proximo_cobro);
        $this->assertSame('2027-02-28', $suscripcion->fecha_fin->toDateString());
        $this->assertEquals(1, PerPLanes::where('suscripcion_id', $suscripcion->id)->value('estado'), 'conserva el mes pagado');
        $this->assertSame('cancelado', SuscripcionCobro::where('concepto', 'mensualidad')->where('numero_ciclo', 2)->value('estado'));
        $this->assertTrue(PagoAuditoria::where('entidad_tipo', 'suscripcion')->where('evento', 'fin_por_tarjeta')->exists());
        Mail::assertQueued(\App\Mail\Notificaciones::class, function ($correo) {
            return strpos((string) $correo->detalleCorreo['mensaje'], 'Puedes seguir entrenando hasta el 2027-02-28') !== false;
        });

        // Un cobro fallido ya no se recibe en sede ni se cobra de nuevo.
        try {
            app(SuscripcionService::class)->registrarPagoManual($seguro, 'transferencia', null, 'Nequi', null);
            $this->fail('Un cobro fallido es un estado final');
        } catch (\DomainException $e) {
            $this->assertSame('fallido', $seguro->fresh()->estado);
        }

        // La mensualidad siguiente ya no se cobra y el débito se cierra al vencer el periodo.
        $this->irA('2027-02-28');
        $this->artisan('suscripciones:cobrar');
        $this->artisan('control:diario');
        $this->assertCount(4, $this->p2pCobros, 'el alta y los 3 intentos del seguro');
        $this->assertSame(Suscripcion::ESTADO_CANCELACION_PROGRAMADA, $suscripcion->fresh()->estado);

        $this->irA('2027-03-01');
        $this->artisan('suscripciones:cobrar');
        $this->artisan('control:diario');
        $this->assertSame(Suscripcion::ESTADO_CANCELADA, $suscripcion->fresh()->estado);
        $this->assertSame(0, PerPLanes::where('suscripcion_id', $suscripcion->id)->where('estado', 1)->count());
        $this->assertCount(4, $this->p2pCobros);

        $persona = Persona::findOrFail($suscripcion->persona_id);
        $this->postJson('/api/checkout/cliente', ['documento' => $persona->documento])->assertJsonPath('data.puede_comprar', true);
    }

    public function test_seguro_con_rechazo_no_recuperable_invalida_de_inmediato_y_respeta_el_mes_pagado(): void
    {
        $plan = $this->planDebito(['seguro_modo' => 'obligatorio', 'seguro_valor' => 59000, 'seguro_dias_cobro' => 5]);
        $suscripcion = $this->contratar($plan);
        $this->p2pColaCobros = ['REJECTED:41'];

        $this->irA('2027-02-05');
        $this->artisan('suscripciones:cobrar');

        $suscripcion->refresh();
        $seguro = SuscripcionCobro::where('concepto', 'seguro')->firstOrFail();
        $this->assertSame('fallido', $seguro->estado);
        $this->assertSame(1, $seguro->intentos);
        $this->assertSame(TokenPago::ESTADO_INVALIDADO, TokenPago::firstOrFail()->estado);
        $this->assertSame(Suscripcion::ESTADO_CANCELACION_PROGRAMADA, $suscripcion->estado);
        $this->assertSame(Suscripcion::BAJA_TARJETA, $suscripcion->motivo_baja);
        $this->assertSame('2027-02-28', $suscripcion->fecha_fin->toDateString());
        $this->assertEquals(1, PerPLanes::where('suscripcion_id', $suscripcion->id)->value('estado'));
        // Código 41 (tarjeta perdida): al cliente se le da el texto genérico.
        $this->assertSame('El banco no autorizó el cobro. Comunícate con tu banco', $seguro->mensaje);
    }

    public function test_seguro_rechazado_definitivo_con_el_debito_en_mora_da_de_baja_todo(): void
    {
        // Seguro a los 30 días (2 de marzo): después de la mensualidad 2.
        $plan = $this->planDebito(['seguro_modo' => 'obligatorio', 'seguro_valor' => 59000, 'seguro_dias_cobro' => 30]);
        $suscripcion = $this->contratar($plan);

        // Mensualidad 2 rechazada (recuperable): débito en mora.
        $this->p2pColaCobros = ['REJECTED'];
        $this->irA('2027-02-28');
        $this->artisan('suscripciones:cobrar');
        $this->assertSame(Suscripcion::ESTADO_EN_MORA, $suscripcion->fresh()->estado);

        // 2 de marzo: el seguro recibe un rechazo no recuperable con el plan suspendido.
        $this->p2pColaCobros = ['REJECTED:43'];
        $this->irA('2027-03-02');
        $this->artisan('suscripciones:cobrar');

        $suscripcion->refresh();
        $this->assertSame(Suscripcion::ESTADO_CANCELADA, $suscripcion->estado);
        $this->assertSame(Suscripcion::BAJA_TARJETA, $suscripcion->motivo_baja);
        $this->assertSame(TokenPago::ESTADO_INVALIDADO, TokenPago::firstOrFail()->estado);
        $this->assertSame('cancelado', SuscripcionCobro::where('concepto', 'mensualidad')->where('numero_ciclo', 2)->value('estado'));

        $this->irA('2027-03-03');
        $this->artisan('suscripciones:cobrar');
        $this->assertCount(3, $this->p2pCobros, 'el reintento de la mensualidad ya no se envía');
    }

    public function test_un_cobro_en_proceso_que_se_aprueba_con_el_token_ya_invalidado_abre_el_periodo_sin_programar_otra_cuota(): void
    {
        $plan = $this->planDebito(['seguro_modo' => 'obligatorio', 'seguro_valor' => 59000, 'seguro_dias_cobro' => 30]);
        $suscripcion = $this->contratar($plan);

        // Mensualidad 2 enviada sin respuesta: queda en proceso.
        $this->p2pCobroSinRespuesta = true;
        $this->irA('2027-02-28');
        $this->artisan('suscripciones:cobrar');
        $this->p2pCobroSinRespuesta = false;
        $mensualidad = SuscripcionCobro::where('concepto', 'mensualidad')->where('numero_ciclo', 2)->firstOrFail();
        $this->assertSame('en_proceso', $mensualidad->estado);

        // Antes de que se resuelva, el seguro recibe un rechazo no recuperable.
        $this->p2pColaCobros = ['REJECTED:54'];
        $this->irA('2027-03-02');
        $this->artisan('suscripciones:cobrar');
        $this->assertSame(TokenPago::ESTADO_INVALIDADO, TokenPago::firstOrFail()->estado);
        $this->assertSame(Suscripcion::ESTADO_CANCELACION_PROGRAMADA, $suscripcion->fresh()->estado);
        $this->assertSame('en_proceso', $mensualidad->fresh()->estado);

        // Con un cobro en proceso el débito no se cierra aunque su fecha de fin ya pasó.
        $this->irA('2027-03-03');
        $this->artisan('suscripciones:cobrar');
        $this->assertSame(Suscripcion::ESTADO_CANCELACION_PROGRAMADA, $suscripcion->fresh()->estado);

        // La sonda reenvía la misma referencia y la pasarela confirma el cargo.
        $this->artisan('pagos:sonda')->assertExitCode(0);

        $suscripcion->refresh();
        $this->assertSame('aprobado', $mensualidad->fresh()->estado);
        $this->assertSame(2, $suscripcion->ciclo_actual);
        $this->assertSame(1, PerPLanes::where('suscripcion_id', $suscripcion->id)->where('estado', 1)->count(), 'el mes cobrado se entrega');
        $this->assertNull($suscripcion->proximo_cobro, 'sin tarjeta no hay cuota siguiente');
        $this->assertSame('2027-03-31', $suscripcion->fecha_fin->toDateString());
        $this->assertFalse(SuscripcionCobro::where('concepto', 'mensualidad')->where('numero_ciclo', 3)->exists());
        $this->assertSame(Suscripcion::ESTADO_CANCELACION_PROGRAMADA, $suscripcion->estado);
    }

    public function test_cancelacion_con_preaviso_cobra_lo_que_cae_antes_de_la_fecha_efectiva(): void
    {
        $servicio = app(SuscripcionService::class);
        $suscripcion = $this->contratar($this->planDebito(['preaviso_cancelacion_dias' => 30, 'permanencia_meses' => 6]));

        // Se pide el 10 de febrero: efectiva el 12 de marzo. El cobro del 28 de febrero aún aplica.
        $this->irA('2027-02-10');
        $evaluacion = $servicio->cancelar($suscripcion, false, 'El cliente se muda');

        $this->assertSame('2027-03-12', $evaluacion['fecha_efectiva']->toDateString());
        $this->assertTrue($evaluacion['dentro_de_permanencia']);
        $this->assertSame(0, $evaluacion['multa'], 'la multa está en 0 mientras se define la política');

        $suscripcion->refresh();
        $this->assertSame(Suscripcion::ESTADO_CANCELACION_PROGRAMADA, $suscripcion->estado);
        $this->assertSame('2027-02-28', $suscripcion->proximo_cobro->toDateString());
        $this->assertSame(TokenPago::ESTADO_ACTIVO, TokenPago::firstOrFail()->estado);

        $this->irA('2027-02-28');
        $this->artisan('suscripciones:cobrar');

        $suscripcion->refresh();
        $this->assertCount(2, $this->p2pCobros);
        $this->assertNull($suscripcion->proximo_cobro, 'el cobro del 31 de marzo cae después de la fecha efectiva');
        $this->assertSame('2027-03-31', $suscripcion->fecha_fin->toDateString());
        $this->assertSame(TokenPago::ESTADO_INVALIDADO, TokenPago::firstOrFail()->estado);

        $this->irA('2027-04-01');
        $this->artisan('suscripciones:cobrar');
        $this->assertSame(Suscripcion::ESTADO_CANCELADA, $suscripcion->fresh()->estado);
        $this->assertCount(2, $this->p2pCobros);
    }

    public function test_cancelacion_sin_preaviso_no_cobra_mas_y_respeta_el_periodo_pagado(): void
    {
        $servicio = app(SuscripcionService::class);
        $suscripcion = $this->contratar($this->planDebito(['multa_cancelacion_valor' => 50000, 'permanencia_meses' => 6]));

        $this->irA('2027-02-10');
        $evaluacion = $servicio->cancelar($suscripcion, true);

        $this->assertSame(50000, $evaluacion['multa'], 'cuando se configure una multa, se genera su cobro');
        $suscripcion->refresh();
        $this->assertNull($suscripcion->proximo_cobro);
        $this->assertSame('2027-02-28', $suscripcion->fecha_fin->toDateString());
        $this->assertSame('cancelado', SuscripcionCobro::where('concepto', 'mensualidad')->where('numero_ciclo', 2)->value('estado'));
        $this->assertEquals(1, PerPLanes::where('suscripcion_id', $suscripcion->id)->value('estado'), 'conserva el periodo ya pagado');

        // La multa se cobra con el token y después se libera.
        $multa = SuscripcionCobro::where('concepto', 'multa')->firstOrFail();
        $this->assertSame(TokenPago::ESTADO_ACTIVO, TokenPago::firstOrFail()->estado);
        $this->artisan('suscripciones:cobrar');
        $this->assertSame('aprobado', $multa->fresh()->estado);
        $this->assertSame(50000, $this->p2pCobros[1]['total']);
        $this->assertSame(TokenPago::ESTADO_INVALIDADO, TokenPago::firstOrFail()->estado);
    }

    public function test_el_correo_de_cancelacion_avisa_la_multa(): void
    {
        $servicio = app(SuscripcionService::class);
        $suscripcion = $this->contratar($this->planDebito(['multa_cancelacion_valor' => 50000, 'permanencia_meses' => 6]));

        $this->irA('2027-02-10');
        $servicio->cancelar($suscripcion, true, 'Se retira');

        Mail::assertQueued(\App\Mail\Notificaciones::class, function ($correo) {
            $mensaje = (string) $correo->detalleCorreo['mensaje'];

            return strpos($mensaje, 'registramos la cancelación') !== false
                && strpos($mensaje, 'No se cobrarán más mensualidades y podrás entrenar hasta el 2027-02-28') !== false
                && strpos($mensaje, 'No se realizarán más cobros') === false
                && strpos($mensaje, 'permanencia mínima (2027-07-31)') !== false
                && strpos($mensaje, 'la multa de cancelación de $50.000') !== false;
        });
    }

    public function test_la_multa_de_un_debito_en_mora_cancelado_sin_preaviso_se_cobra_aunque_el_servicio_ya_termino(): void
    {
        $servicio = app(SuscripcionService::class);
        $suscripcion = $this->contratar($this->planDebito(['multa_cancelacion_valor' => 50000, 'permanencia_meses' => 6]));
        $this->p2pColaCobros = ['REJECTED'];

        $this->irA('2027-02-28');
        $this->artisan('suscripciones:cobrar');
        $this->assertSame(Suscripcion::ESTADO_EN_MORA, $suscripcion->fresh()->estado);

        // Sin preaviso y en mora: el servicio terminó el 28 de febrero (fecha ya pasada).
        $this->irA('2027-03-01');
        $servicio->cancelar($suscripcion->fresh(), true, 'No va a continuar');

        $multa = SuscripcionCobro::where('concepto', 'multa')->firstOrFail();
        $this->assertSame('2027-02-28', $suscripcion->fresh()->fecha_fin->toDateString());
        $this->assertSame(TokenPago::ESTADO_ACTIVO, TokenPago::firstOrFail()->estado, 'la tarjeta se conserva por la multa');

        // Al día siguiente el cron cierra el débito y, aun así, cobra la multa.
        $this->irA('2027-03-02');
        $this->artisan('suscripciones:cobrar');

        $this->assertSame(Suscripcion::ESTADO_CANCELADA, $suscripcion->fresh()->estado);
        $this->assertSame('aprobado', $multa->fresh()->estado);
        $this->assertCount(3, $this->p2pCobros, 'alta, mensualidad rechazada y multa');
        $this->assertSame(50000, $this->p2pCobros[2]['total']);
        $this->assertSame(TokenPago::ESTADO_INVALIDADO, TokenPago::firstOrFail()->estado, 'pagada la multa ya no queda nada por cobrar');
        $this->assertSame('cancelado', SuscripcionCobro::where('concepto', 'mensualidad')->where('numero_ciclo', 2)->value('estado'));
    }

    public function test_la_multa_en_reintento_sobrevive_al_fin_del_servicio_y_al_tercer_rechazo_se_invalida_la_tarjeta(): void
    {
        $servicio = app(SuscripcionService::class);
        $suscripcion = $this->contratar($this->planDebito(['multa_cancelacion_valor' => 50000, 'permanencia_meses' => 6]));

        // Cancela dos días antes de terminar el mes pagado (28 de febrero).
        $this->irA('2027-02-26');
        $servicio->cancelar($suscripcion, true, 'Se retira');
        $multa = SuscripcionCobro::where('concepto', 'multa')->firstOrFail();
        $this->p2pColaCobros = ['REJECTED', 'REJECTED', 'REJECTED'];

        // Intento 1: rechazado. El plan no se suspende por una multa.
        $this->irA('2027-02-27');
        $this->artisan('suscripciones:cobrar');
        $this->assertSame(1, $multa->fresh()->intentos);
        $this->assertSame('2027-03-02', $multa->fresh()->proximo_intento->toDateString());
        $this->assertEquals(1, PerPLanes::where('suscripcion_id', $suscripcion->id)->value('estado'));

        // El servicio termina antes del reintento: el débito se cierra, la multa no.
        $this->irA('2027-03-01');
        $this->artisan('suscripciones:cobrar');
        $this->artisan('pagos:sonda');
        $this->assertSame(Suscripcion::ESTADO_CANCELADA, $suscripcion->fresh()->estado);
        $this->assertEquals(0, PerPLanes::where('suscripcion_id', $suscripcion->id)->value('estado'));
        $this->assertSame('programado', $multa->fresh()->estado);
        $this->assertSame(TokenPago::ESTADO_ACTIVO, TokenPago::firstOrFail()->estado);
        $this->assertSame(0, $this->p2pInvalidaciones);
        $this->assertTrue(PagoAuditoria::where('entidad_tipo', 'suscripcion')->where('evento', 'terminada')->exists());

        // Intento 2, a los 3 días del primero.
        $this->irA('2027-03-02');
        $this->artisan('suscripciones:cobrar');
        $this->assertSame(2, $multa->fresh()->intentos);
        Mail::assertQueued(\App\Mail\Notificaciones::class, function ($correo) {
            $mensaje = (string) $correo->detalleCorreo['mensaje'];

            return strpos($mensaje, 'la multa de cancelación') !== false
                && strpos($mensaje, '(intento 2 de 3)') !== false
                && strpos($mensaje, 'no haremos más intentos de cobro') !== false;
        });

        // Intento 3: último. La multa queda fallida y la tarjeta se elimina.
        $this->irA('2027-03-05');
        $this->artisan('suscripciones:cobrar');
        $this->assertSame('fallido', $multa->fresh()->estado);
        $this->assertSame(3, $multa->fresh()->intentos);
        $this->assertSame(TokenPago::ESTADO_INVALIDADO, TokenPago::firstOrFail()->estado);
        $this->assertSame(1, $this->p2pInvalidaciones);

        // Nunca hay un cuarto intento.
        $this->irA('2027-03-08');
        $this->artisan('suscripciones:cobrar');
        $this->assertCount(4, $this->p2pCobros, 'el alta y los 3 intentos de la multa');
    }

    public function test_pago_unico_por_la_web_cuando_se_habilita(): void
    {
        config(['pagos.tipos_web' => ['suscripcion', 'prepago']]);
        $plan = $this->crearPlan([
            'nombre_plan' => 'Mensualidad Básica', 'tipo_plan' => Plan::TIPO_PREPAGO, 'numero_clases' => 12,
            'numero_dias' => 30, 'valor' => 140000, 'seguro_modo' => 'opcional', 'seguro_valor' => 59000,
        ]);
        $persona = $this->crearPersona(['documento' => '1095000111']);

        $respuesta = $this->postJson('/api/checkout/ordenes', [
            'plan_id' => $plan->id, 'documento' => '1095000111', 'incluir_seguro' => true, 'fecha_inicio' => '2027-02-05',
            'acepta_terminos' => true, 'acepta_tratamiento_datos' => true,
        ], ['Idempotency-Key' => Str::random(32)])->assertStatus(201);

        $respuesta->assertJsonPath('data.tipo', 'pago_unico')
            ->assertJsonPath('data.monto_total', 199000)
            ->assertJsonPath('data.seguro.cobrado_en_este_pago', true);

        $this->p2pEstadoSesion = 'APPROVED';
        Carbon::setTestNow(Carbon::now()->addSeconds(10));
        $this->getJson('/api/checkout/ordenes/'.$respuesta->json('data.orden'))
            ->assertOk()->assertJsonPath('data.estado', 'aprobada')->assertJsonPath('data.suscripcion', null);

        $perPlan = PerPLanes::where('persona_id', $persona->id)->firstOrFail();
        $this->assertSame('2027-02-05', (string) $perPlan->fecha_inicio);
        $this->assertSame('2027-03-07', (string) $perPlan->fecha_fin);
        $this->assertEquals(12, $perPlan->numero_clase);
        $this->assertEquals(140000, $perPlan->total_plan);
        $this->assertSame(1, Seguro::where('persona_id', $persona->id)->count());
        $this->assertSame(0, Suscripcion::count());
        $this->assertSame(0, TokenPago::count());
        $this->assertCount(0, $this->p2pCobros, 'el pago único no usa cobro con token');
    }

    public function test_pago_unico_solo_puede_empezar_entre_hoy_y_un_mes_despues(): void
    {
        config(['pagos.tipos_web' => ['suscripcion', 'prepago']]);
        $plan = $this->crearPlan(['tipo_plan' => Plan::TIPO_PREPAGO, 'numero_clases' => 12, 'numero_dias' => 30, 'valor' => 140000]);
        $this->crearPersona(['documento' => '1095000333']);

        $comprar = function (string $fechaInicio) use ($plan) {
            return $this->postJson('/api/checkout/ordenes', [
                'plan_id' => $plan->id, 'documento' => '1095000333', 'fecha_inicio' => $fechaInicio,
                'acepta_terminos' => true, 'acepta_tratamiento_datos' => true,
            ], ['Idempotency-Key' => Str::random(32)]);
        };

        // Hoy es 31 de enero: un mes después es 28 de febrero (sin desbordar a marzo).
        $comprar('2027-03-01')->assertStatus(422)->assertJsonValidationErrors(['fecha_inicio']);
        $comprar('2027-01-30')->assertStatus(422)->assertJsonValidationErrors(['fecha_inicio']);
        $comprar('2027-02-28')->assertStatus(201);
    }

    public function test_pago_aprobado_por_menos_valor_o_con_plan_ya_activo_se_reversa_y_queda_en_revision(): void
    {
        config(['pagos.tipos_web' => ['prepago'], 'pagos.correo_admin' => 'admin@example.com']);
        $plan = $this->crearPlan(['tipo_plan' => Plan::TIPO_PREPAGO, 'numero_clases' => 8, 'numero_dias' => 30, 'valor' => 119000]);
        $persona = $this->crearPersona(['documento' => '1095000222']);

        $uuid = $this->postJson('/api/checkout/ordenes', [
            'plan_id' => $plan->id, 'documento' => '1095000222',
            'acepta_terminos' => true, 'acepta_tratamiento_datos' => true,
        ], ['Idempotency-Key' => Str::random(32)])->json('data.orden');

        // Mientras pagaba, en la sede le asignaron un plan por el panel.
        PerPLanes::create([
            'persona_id' => $persona->id, 'plan_id' => $plan->id, 'sede_id' => $plan->sede_id,
            'fecha_inicio' => '2027-01-31', 'fecha_fin' => '2027-03-02',
            'numero_clase' => 8, 'cantidad_plan' => 1, 'total_plan' => 119000, 'estado' => 1,
        ]);

        $this->p2pEstadoSesion = 'APPROVED';
        Carbon::setTestNow(Carbon::now()->addSeconds(10));
        $this->getJson("/api/checkout/ordenes/{$uuid}")->assertOk()->assertJsonPath('data.estado', 'error');

        $this->assertSame(1, PerPLanes::where('persona_id', $persona->id)->count(), 'no se crea un segundo plan activo');
        $this->assertSame(1, $this->p2pReversos, 'el cobro se reversa automáticamente');
        $this->assertTrue(PagoAuditoria::where('entidad_tipo', 'orden')->where('evento', 'incidencia')->exists());
    }
}
