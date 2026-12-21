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

    public function test_el_primer_rechazo_suspende_el_plan_y_tras_tres_intentos_queda_en_mora_con_la_tarjeta_inscrita(): void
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

            return strpos($mensaje, 'Motivo: Fondos o cupo insuficiente en la tarjeta.') !== false
                && strpos($mensaje, 'Tu plan queda suspendido') !== false
                && strpos($mensaje, 'Volveremos a intentarlo el 2027-03-03') !== false;
        });
        $this->assertSame(Suscripcion::ESTADO_EN_MORA, $suscripcion->fresh()->estado);
        $this->assertEquals(0, $periodo->fresh()->estado, 'sin pago no hay acceso desde el primer rechazo');
        $this->assertSame(TokenPago::ESTADO_ACTIVO, TokenPago::firstOrFail()->estado, 'la tarjeta sigue inscrita');
        $this->assertTrue(PagoAuditoria::where('entidad_tipo', 'suscripcion')->where('evento', 'plan_suspendido')->exists());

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

        // Intento 3: se agotan los cobros automáticos, pero no hay baja.
        $this->irA('2027-03-06');
        $this->artisan('suscripciones:cobrar');

        $suscripcion->refresh();
        $cobro->refresh();
        $this->assertSame('fallido', $cobro->estado);
        $this->assertSame(3, $cobro->intentos);
        $this->assertNull($cobro->proximo_intento);
        $this->assertSame(Suscripcion::ESTADO_EN_MORA, $suscripcion->estado, 'queda suspendida, no cancelada');
        $this->assertNull($suscripcion->motivo_baja);
        $this->assertSame('2027-02-28', $suscripcion->proximo_cobro->toDateString());
        $this->assertEquals(0, $periodo->fresh()->estado);
        $this->assertSame(TokenPago::ESTADO_ACTIVO, TokenPago::firstOrFail()->estado, 'un rechazo nunca elimina la tarjeta');
        $this->assertSame(0, $this->p2pInvalidaciones);
        Mail::assertQueued(\App\Mail\Notificaciones::class, function ($correo) {
            return strpos((string) $correo->detalleCorreo['mensaje'], 'Ya no haremos más intentos automáticos') !== false;
        });

        // Tres intentos, tres referencias distintas, todo auditado.
        $intentos = TransaccionPago::where('suscripcion_cobro_id', $cobro->id)->orderBy('id')->get();
        $this->assertCount(3, $intentos);
        $this->assertCount(3, $intentos->pluck('referencia')->unique());
        $this->assertSame(['rechazado', 'rechazado', 'rechazado'], $intentos->pluck('estado')->all());
        $this->assertSame(2, PagoAuditoria::where('entidad_tipo', 'cobro')->where('evento', 'rechazado_reintento')->count());
        $this->assertSame(1, PagoAuditoria::where('entidad_tipo', 'cobro')->where('evento', 'fallido')->count());
        $this->assertFalse(PagoAuditoria::where('entidad_tipo', 'suscripcion')->where('evento', 'baja')->exists());
        $this->assertFalse(PagoAuditoria::where('entidad_tipo', 'token')->where('evento', 'invalidado')->exists());

        // El cron no vuelve a cobrar por su cuenta, ni control:diario cambia nada.
        foreach (['2027-03-09', '2027-03-12', '2027-04-06'] as $dia) {
            $this->irA($dia);
            $this->artisan('suscripciones:cobrar');
            $this->artisan('control:diario');
        }
        $this->assertCount(4, $this->p2pCobros);
        $this->assertSame(Suscripcion::ESTADO_EN_MORA, $suscripcion->fresh()->estado);

        // Mientras siga en mora el cliente no puede comprar otro plan.
        $persona = Persona::findOrFail($suscripcion->persona_id);
        $this->postJson('/api/checkout/cliente', ['documento' => $persona->documento])->assertJsonPath('data.puede_comprar', false);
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
        $suscripcion = $this->contratar($this->planDebito());
        $this->p2pColaCobros = ['REJECTED', 'REJECTED', 'REJECTED'];

        foreach (['2027-02-28', '2027-03-03', '2027-03-06'] as $dia) {
            $this->irA($dia);
            $this->artisan('suscripciones:cobrar');
        }

        $cobro = SuscripcionCobro::where('concepto', 'mensualidad')->where('numero_ciclo', 2)->firstOrFail();
        $this->assertSame('fallido', $cobro->estado);

        // Vuelve mes y medio después y paga en la sede: el periodo original
        // (28-feb a 31-mar) ya pasó completo.
        $this->irA('2027-04-15');
        app(SuscripcionService::class)->registrarPagoManual($cobro, 'efectivo', 'R-77', null, null);

        $suscripcion->refresh();
        $cobro->refresh();
        $this->assertSame('aprobado', $cobro->estado);
        $this->assertSame('efectivo', $cobro->medio_pago);
        $this->assertSame('R-77', $cobro->pago_referencia);
        $this->assertNull($cobro->transaccion_id);
        $this->assertCount(4, $this->p2pCobros, 'no se hizo ningún cargo a la tarjeta');

        $this->assertSame(Suscripcion::ESTADO_ACTIVA, $suscripcion->estado);
        $this->assertSame(2, $suscripcion->ciclo_actual);
        $this->assertSame(15, $suscripcion->dia_cobro, 'el día de cobro pasa al día del pago');
        $this->assertSame('2027-05-15', $suscripcion->proximo_cobro->toDateString());

        $activo = PerPLanes::where('suscripcion_id', $suscripcion->id)->where('estado', 1)->firstOrFail();
        $this->assertSame('2027-04-15', (string) $activo->fecha_inicio);
        $this->assertSame('2027-05-15', (string) $activo->fecha_fin);
        $this->assertTrue(PagoAuditoria::where('entidad_tipo', 'cobro')->where('evento', 'periodo_reiniciado')->exists());
        $this->assertTrue(PagoAuditoria::where('entidad_tipo', 'cobro')->where('evento', 'pago_manual')->exists());

        // La siguiente cuota se cobra sola a la tarjeta, que nunca se eliminó.
        $siguiente = SuscripcionCobro::where('concepto', 'mensualidad')->where('numero_ciclo', 3)->firstOrFail();
        $this->assertSame('2027-05-15', $siguiente->fecha_programada->toDateString());
        $this->assertSame(TokenPago::ESTADO_ACTIVO, TokenPago::firstOrFail()->estado);

        // No se cobra de inmediato la cuota siguiente.
        $this->irA('2027-04-16');
        $this->artisan('suscripciones:cobrar');
        $this->assertCount(4, $this->p2pCobros);

        $this->irA('2027-05-15');
        $this->artisan('suscripciones:cobrar');
        $this->assertCount(5, $this->p2pCobros);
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

    public function test_cancelacion_con_preaviso_en_mora_se_cierra_en_la_fecha_efectiva_si_no_paga(): void
    {
        $servicio = app(SuscripcionService::class);
        $suscripcion = $this->contratar($this->planDebito(['preaviso_cancelacion_dias' => 30]));
        $this->p2pColaCobros = ['REJECTED', 'REJECTED', 'REJECTED'];

        foreach (['2027-02-28', '2027-03-03', '2027-03-06'] as $dia) {
            $this->irA($dia);
            $this->artisan('suscripciones:cobrar');
        }

        // Pide cancelar el 7 de marzo: efectiva el 6 de abril. La mensualidad vencida sigue debiéndose.
        $this->irA('2027-03-07');
        $evaluacion = $servicio->cancelar($suscripcion->fresh(), false, 'Se retira');
        $this->assertSame('2027-04-06', $evaluacion['fecha_efectiva']->toDateString());

        $cobro = SuscripcionCobro::where('concepto', 'mensualidad')->where('numero_ciclo', 2)->firstOrFail();
        $this->assertSame('fallido', $cobro->estado, 'todavía se puede cobrar o recibir');
        $this->assertNotNull($suscripcion->fresh()->proximo_cobro);
        $this->assertSame(TokenPago::ESTADO_ACTIVO, TokenPago::firstOrFail()->estado);

        // Antes de la fecha efectiva sigue abierta.
        $this->irA('2027-04-05');
        $this->artisan('suscripciones:cobrar');
        $this->assertSame(Suscripcion::ESTADO_CANCELACION_PROGRAMADA, $suscripcion->fresh()->estado);

        // Llega la fecha efectiva sin pago: se cierra y se elimina la tarjeta.
        $this->irA('2027-04-06');
        $this->artisan('suscripciones:cobrar');

        $suscripcion->refresh();
        $this->assertSame(Suscripcion::ESTADO_CANCELADA, $suscripcion->estado);
        $this->assertNull($suscripcion->proximo_cobro);
        $this->assertSame('cancelado', $cobro->fresh()->estado);
        $this->assertSame(TokenPago::ESTADO_INVALIDADO, TokenPago::firstOrFail()->estado);
        $this->assertCount(4, $this->p2pCobros, 'no hubo más cobros automáticos');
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

        // Un intento cada 3 días.
        foreach (['2027-02-05', '2027-02-08', '2027-02-11'] as $dia) {
            $this->irA($dia);
            $this->artisan('suscripciones:cobrar');
        }

        $seguro = SuscripcionCobro::where('suscripcion_id', $suscripcion->id)->where('concepto', 'seguro')->firstOrFail();
        $this->assertSame('fallido', $seguro->estado);
        $this->assertSame(3, $seguro->intentos);
        $this->assertSame(Suscripcion::ESTADO_ACTIVA, $suscripcion->fresh()->estado);
        $this->assertEquals(1, PerPLanes::where('suscripcion_id', $suscripcion->id)->value('estado'), 'el seguro no suspende el plan');
        $this->assertSame(TokenPago::ESTADO_ACTIVO, TokenPago::firstOrFail()->estado, 'el token sigue para las mensualidades');
        $this->assertSame(0, Seguro::count());

        // La mensualidad siguiente se cobra con normalidad.
        $this->irA('2027-02-28');
        $this->artisan('suscripciones:cobrar');
        $this->assertSame(2, $suscripcion->fresh()->ciclo_actual);

        // El seguro que quedó pendiente se puede recibir en la sede.
        app(SuscripcionService::class)->registrarPagoManual($seguro, 'transferencia', null, 'Nequi', null);
        $this->assertSame('aprobado', $seguro->fresh()->estado);
        $this->assertSame(1, Seguro::count());
        $this->assertSame(59000, (int) Seguro::firstOrFail()->valor);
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
