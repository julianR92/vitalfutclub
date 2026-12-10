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

    public function test_tres_cobros_rechazados_dan_de_baja_el_plan_y_el_token_con_acceso_durante_los_reintentos(): void
    {
        $suscripcion = $this->contratar($this->planDebito());
        $periodo = PerPLanes::where('suscripcion_id', $suscripcion->id)->first();
        $this->p2pColaCobros = ['REJECTED', 'REJECTED', 'REJECTED'];

        // Intento 1 (día del cobro).
        $this->irA('2027-02-28');
        $this->artisan('suscripciones:cobrar');
        $this->artisan('control:diario');
        $cobro = SuscripcionCobro::where('concepto', 'mensualidad')->where('numero_ciclo', 2)->firstOrFail();
        $this->assertSame(1, $cobro->intentos);
        $this->assertSame('programado', $cobro->estado);
        $this->assertSame('2027-03-01', $cobro->proximo_intento->toDateString());
        // Motivo en palabras para el panel y para el correo al cliente.
        $this->assertSame('Fondos o cupo insuficiente en la tarjeta', $cobro->mensaje);
        Mail::assertQueued(\App\Mail\Notificaciones::class, function ($correo) {
            return strpos((string) $correo->detalleCorreo['mensaje'], 'Motivo: Fondos o cupo insuficiente en la tarjeta.') !== false;
        });
        $this->assertSame(Suscripcion::ESTADO_EN_MORA, $suscripcion->fresh()->estado);
        $this->assertEquals(1, $periodo->fresh()->estado);

        // Intento 2: el plan ya pasó su fecha de fin pero sigue con acceso.
        $this->irA('2027-03-01');
        $this->artisan('suscripciones:cobrar');
        $this->artisan('control:diario');
        $this->assertSame(2, $cobro->fresh()->intentos);
        $this->assertEquals(1, $periodo->fresh()->estado, 'control:diario no expira un plan en reintentos');
        $this->assertSame(0, $this->p2pInvalidaciones);

        // Intento 3: baja definitiva.
        $this->irA('2027-03-02');
        $this->artisan('suscripciones:cobrar');

        $suscripcion->refresh();
        $this->assertSame('fallido', $cobro->fresh()->estado);
        $this->assertSame(Suscripcion::ESTADO_CANCELADA, $suscripcion->estado);
        $this->assertSame(Suscripcion::BAJA_MORA, $suscripcion->motivo_baja);
        $this->assertNull($suscripcion->proximo_cobro);
        $this->assertEquals(0, $periodo->fresh()->estado);
        $this->assertSame(TokenPago::ESTADO_INVALIDADO, TokenPago::firstOrFail()->estado);
        $this->assertSame(1, $this->p2pInvalidaciones);

        // Tres intentos, tres referencias distintas, todo auditado.
        $intentos = TransaccionPago::where('suscripcion_cobro_id', $cobro->id)->orderBy('id')->get();
        $this->assertCount(3, $intentos);
        $this->assertCount(3, $intentos->pluck('referencia')->unique());
        $this->assertSame(['rechazado', 'rechazado', 'rechazado'], $intentos->pluck('estado')->all());
        $this->assertSame(2, PagoAuditoria::where('entidad_tipo', 'cobro')->where('evento', 'rechazado_reintento')->count());
        $this->assertTrue(PagoAuditoria::where('entidad_tipo', 'suscripcion')->where('evento', 'baja')->exists());
        $this->assertTrue(PagoAuditoria::where('entidad_tipo', 'token')->where('evento', 'invalidado')->exists());

        // No hay más cobros después de la baja.
        $this->irA('2027-03-03');
        $this->artisan('suscripciones:cobrar');
        $this->assertCount(4, $this->p2pCobros);

        // Y el cliente puede volver a comprar.
        $persona = Persona::findOrFail($suscripcion->persona_id);
        $this->postJson('/api/checkout/cliente', ['documento' => $persona->documento])->assertJsonPath('data.puede_comprar', true);
    }

    public function test_un_reintento_aprobado_pone_al_dia_la_suscripcion(): void
    {
        $suscripcion = $this->contratar($this->planDebito());
        $this->p2pColaCobros = ['REJECTED', 'APPROVED'];

        $this->irA('2027-02-28');
        $this->artisan('suscripciones:cobrar');
        $this->assertSame(Suscripcion::ESTADO_EN_MORA, $suscripcion->fresh()->estado);

        $this->irA('2027-03-01');
        $this->artisan('suscripciones:cobrar');

        $suscripcion->refresh();
        $this->assertSame(Suscripcion::ESTADO_ACTIVA, $suscripcion->estado);
        $this->assertSame(2, $suscripcion->ciclo_actual);
        // El periodo conserva su fecha original aunque se haya pagado un día después.
        $this->assertSame('2027-03-31', $suscripcion->proximo_cobro->toDateString());
        $this->assertSame(1, PerPLanes::where('suscripcion_id', $suscripcion->id)->where('estado', 1)->count());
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

    public function test_si_el_cobro_del_seguro_falla_tres_veces_el_plan_sigue_activo(): void
    {
        $plan = $this->planDebito(['seguro_modo' => 'obligatorio', 'seguro_valor' => 59000, 'seguro_dias_cobro' => 5]);
        $suscripcion = $this->contratar($plan);
        $this->p2pColaCobros = ['REJECTED', 'REJECTED', 'REJECTED'];

        foreach (['2027-02-05', '2027-02-06', '2027-02-07'] as $dia) {
            $this->irA($dia);
            $this->artisan('suscripciones:cobrar');
        }

        $seguro = SuscripcionCobro::where('suscripcion_id', $suscripcion->id)->where('concepto', 'seguro')->firstOrFail();
        $this->assertSame('fallido', $seguro->estado);
        $this->assertSame(3, $seguro->intentos);
        $this->assertSame(Suscripcion::ESTADO_ACTIVA, $suscripcion->fresh()->estado);
        $this->assertEquals(1, PerPLanes::where('suscripcion_id', $suscripcion->id)->value('estado'));
        $this->assertSame(TokenPago::ESTADO_ACTIVO, TokenPago::firstOrFail()->estado, 'el token sigue para las mensualidades');
        $this->assertSame(0, Seguro::count());

        // La mensualidad siguiente se cobra con normalidad.
        $this->irA('2027-02-28');
        $this->artisan('suscripciones:cobrar');
        $this->assertSame(2, $suscripcion->fresh()->ciclo_actual);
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
