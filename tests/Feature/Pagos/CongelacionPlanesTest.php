<?php

namespace Tests\Feature\Pagos;

use App\Models\CongelacionPlanes;
use App\Models\Empresa;
use App\Models\PerPLanes;
use App\Models\Plan;
use App\Models\Seguro;
use App\Models\Suscripcion;
use App\Models\SuscripcionCobro;
use App\Models\User;
use App\Services\Pagos\SuscripcionService;
use App\Services\Ventas\VentaPlanService;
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

class CongelacionPlanesTest extends TestCase
{
    use RefreshDatabase;
    use CreaDatosVitalfut;
    use SimulaPlacetoPay;

    /** @var Plan */
    private $plan;

    /** @var User|null */
    private $admin;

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

        $this->plan = $this->crearPlan(['nombre_plan' => 'Mes a mes', 'valor' => 149900], [
            ['mes_desde' => 1, 'mes_hasta' => null, 'valor' => 129900],
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Compra de débito automático por la API (inicia el 10 de enero, cobra el 10 de febrero). */
    private function contratar(string $documento, ?Plan $plan = null): Suscripcion
    {
        Carbon::setTestNow(Carbon::create(2027, 1, 10, 10, 0, 0, 'America/Bogota'));
        Sanctum::actingAs($this->crearUsuario(User::ROL_CLIENTE));
        $this->p2pEstadoSesion = 'PENDING';

        $uuid = $this->postJson('/api/checkout/ordenes', [
            'plan_id' => ($plan ?: $this->plan)->id, 'documento' => $documento, 'tipo_doc' => 'CC',
            'cliente' => ['nombres' => 'Cliente', 'apellidos' => 'Débito', 'correo' => Str::lower(Str::random(8)).'@example.com', 'telefono' => '3004445566', 'fecha_nacimiento' => '2000-02-02'],
            'acepta_terminos' => true, 'acepta_tratamiento_datos' => true, 'acepta_debito_automatico' => true,
        ], ['Idempotency-Key' => Str::random(32)])->assertStatus(201)->json('data.orden');

        $this->p2pEstadoSesion = 'APPROVED';
        Carbon::setTestNow(Carbon::now()->addSeconds(10));
        $this->getJson("/api/checkout/ordenes/{$uuid}")->assertJsonPath('data.estado', 'aprobada');

        return Suscripcion::orderByDesc('id')->firstOrFail();
    }

    /** Siempre el mismo administrador: la sesión del panel se invalida si cambia el usuario. */
    private function comoAdmin(): void
    {
        if (! $this->admin) {
            $this->admin = $this->crearUsuario(User::ROL_ADMIN);
        }

        Sanctum::actingAs($this->admin);
    }

    private function congelar(array $datos)
    {
        return $this->postJson(route('congelacion.store'), array_merge([
            'tipo' => 'I', 'fecha_inicio' => '2027-01-15', 'fecha_fin' => '2027-01-22', 'observacion' => 'Lesión',
        ], $datos));
    }

    private function perPlan(Suscripcion $suscripcion): PerPLanes
    {
        return PerPLanes::where('suscripcion_id', $suscripcion->id)->where('estado', 1)->firstOrFail();
    }

    public function test_valida_tipo_persona_y_fechas_en_el_servidor(): void
    {
        $suscripcion = $this->contratar('1090000001');
        $perPlan = $this->perPlan($suscripcion);
        $this->comoAdmin();

        $this->congelar(['tipo' => 'X', 'plan_id' => $perPlan->id])->assertStatus(422)->assertJsonPath('success', false);
        $this->congelar(['plan_id' => null])->assertStatus(422);
        $this->congelar(['plan_id' => 'abc'])->assertStatus(422);
        $this->congelar(['plan_id' => $perPlan->id, 'fecha_inicio' => 'no-es-fecha'])->assertStatus(422);
        // Fecha fin anterior o igual a la de inicio.
        $this->congelar(['plan_id' => $perPlan->id, 'fecha_inicio' => '2027-01-22', 'fecha_fin' => '2027-01-15'])
            ->assertStatus(422)->assertJsonPath('message', 'La fecha fin debe ser posterior a la fecha de inicio.');
        $this->congelar(['plan_id' => $perPlan->id, 'fecha_inicio' => '2027-01-15', 'fecha_fin' => '2027-01-15'])->assertStatus(422);
        // Más del tope de días.
        $this->congelar(['plan_id' => $perPlan->id, 'fecha_inicio' => '2027-01-15', 'fecha_fin' => '2029-01-15'])->assertStatus(422);
        // Plan inexistente o inactivo.
        $this->congelar(['plan_id' => 999999])->assertStatus(422)->assertJsonPath('message', 'El plan seleccionado ya no está activo.');

        $this->assertSame(0, CongelacionPlanes::count());
        $this->assertSame('2027-02-10', $suscripcion->fresh()->proximo_cobro->toDateString());
        $this->assertSame('2027-02-10', Carbon::parse($perPlan->fresh()->fecha_fin)->toDateString());
    }

    public function test_ignora_los_dias_que_envia_el_navegador_y_los_calcula_con_las_fechas(): void
    {
        $suscripcion = $this->contratar('1090000002');
        $perPlan = $this->perPlan($suscripcion);
        $this->comoAdmin();

        // El navegador manda un valor manipulado; las fechas suman 7 días.
        foreach ([-50, 0, 9999] as $i => $manipulado) {
            $documento = '109000001'.$i;
            $otra = $i === 0 ? $suscripcion : $this->contratar($documento);
            $plan = $this->perPlan($otra);
            $this->comoAdmin();

            $this->congelar(['plan_id' => $plan->id, 'diferencia' => $manipulado])
                ->assertOk()->assertJsonPath('dias', 7)->assertJsonPath('congelados', 1);

            $this->assertSame('2027-02-17', $otra->fresh()->proximo_cobro->toDateString());
            $this->assertSame('2027-02-17', Carbon::parse($plan->fresh()->fecha_fin)->toDateString());
        }

        $this->assertSame([7, 7, 7], CongelacionPlanes::orderBy('id')->pluck('dif_dias')->map(function ($d) { return (int) $d; })->all());
        $this->assertSame('2027-02-10', Carbon::parse($perPlan->fresh()->fecha_inicio)->addMonthNoOverflow()->toDateString());
    }

    public function test_no_congela_un_debito_en_mora(): void
    {
        $suscripcion = $this->contratar('1090000003');
        $perPlan = $this->perPlan($suscripcion);

        // Llega el día del cobro y la tarjeta es rechazada: el plan queda suspendido.
        $this->p2pColaCobros = ['REJECTED'];
        Carbon::setTestNow(Carbon::parse('2027-02-10 06:00:00', 'America/Bogota'));
        $this->artisan('suscripciones:cobrar');
        $this->assertSame(Suscripcion::ESTADO_EN_MORA, $suscripcion->fresh()->estado);
        $this->assertEquals(0, $perPlan->fresh()->estado);

        // Un plan suspendido no está activo: no hay nada que congelar.
        $this->comoAdmin();
        $this->congelar(['plan_id' => $perPlan->id, 'fecha_inicio' => '2027-02-10', 'fecha_fin' => '2027-02-17'])
            ->assertStatus(422)->assertJsonPath('success', false)
            ->assertJsonPath('message', 'El plan seleccionado ya no está activo.');

        // Segunda barrera: aunque el plan estuviera activo, la mora impide congelar.
        $this->assertStringContainsString('mora', app(SuscripcionService::class)->motivoNoCongelable($suscripcion->fresh()));

        // Nada se movió ni quedó registrado.
        $cobro = SuscripcionCobro::where('suscripcion_id', $suscripcion->id)->where('numero_ciclo', 2)->firstOrFail();
        $this->assertSame(0, CongelacionPlanes::count());
        $this->assertSame('2027-02-10', $suscripcion->fresh()->proximo_cobro->toDateString());
        $this->assertSame('2027-02-10', Carbon::parse($perPlan->fresh()->fecha_fin)->toDateString());
        $this->assertSame('2027-02-13', $cobro->proximo_intento->toDateString(), 'el reintento sigue en su fecha');

        // Cuando el reintento pasa, el plan se reactiva y vuelve a poderse congelar.
        Carbon::setTestNow(Carbon::parse('2027-02-13 06:00:00', 'America/Bogota'));
        $this->artisan('suscripciones:cobrar');
        $this->assertSame(Suscripcion::ESTADO_ACTIVA, $suscripcion->fresh()->estado);

        $this->comoAdmin();
        $this->congelar(['plan_id' => $this->perPlan($suscripcion)->id, 'fecha_inicio' => '2027-02-14', 'fecha_fin' => '2027-02-21'])
            ->assertOk()->assertJsonPath('congelados', 1);
        $this->assertSame('2027-03-17', $suscripcion->fresh()->proximo_cobro->toDateString());
    }

    public function test_no_congela_con_un_cobro_sin_respuesta_ni_con_cancelacion_registrada(): void
    {
        // Cobro enviado a la pasarela sin respuesta.
        $sinRespuesta = $this->contratar('1090000004');
        $this->p2pCobroSinRespuesta = true;
        Carbon::setTestNow(Carbon::parse('2027-02-10 06:00:00', 'America/Bogota'));
        $this->artisan('suscripciones:cobrar');
        $this->p2pCobroSinRespuesta = false;
        $this->assertSame('en_proceso', SuscripcionCobro::where('suscripcion_id', $sinRespuesta->id)->where('numero_ciclo', 2)->value('estado'));

        $this->comoAdmin();
        $respuesta = $this->congelar(['plan_id' => $this->perPlan($sinRespuesta)->id, 'fecha_inicio' => '2027-02-10', 'fecha_fin' => '2027-02-17'])->assertStatus(422);
        $this->assertStringContainsString('aún no tiene respuesta', $respuesta->json('message'));

        // Cancelación con preaviso ya registrada y un cobro pendiente.
        $cancelada = $this->contratar('1090000005');
        Carbon::setTestNow(Carbon::parse('2027-01-20 10:00:00', 'America/Bogota'));
        app(SuscripcionService::class)->cancelar($cancelada, false, 'Se muda de ciudad');
        $this->assertNotNull($cancelada->fresh()->proximo_cobro);

        $this->comoAdmin();
        $respuesta = $this->congelar(['plan_id' => $this->perPlan($cancelada)->id, 'fecha_inicio' => '2027-01-21', 'fecha_fin' => '2027-01-28'])->assertStatus(422);
        $this->assertStringContainsString('cancelación registrada', $respuesta->json('message'));

        $this->assertSame(0, CongelacionPlanes::count());
        $this->assertSame('2027-02-10', $cancelada->fresh()->proximo_cobro->toDateString());
    }

    public function test_la_congelacion_masiva_omite_los_debitos_en_mora_y_congela_el_resto(): void
    {
        // 1. Plan normal vendido por el panel.
        $prepago = $this->crearPlan(['tipo_plan' => Plan::TIPO_PREPAGO, 'numero_clases' => 12, 'numero_dias' => 30, 'valor' => 140000]);
        $personaNormal = $this->crearPersona(['documento' => '1090000010']);
        $planNormal = app(VentaPlanService::class)->venderPagoUnico($personaNormal, $prepago, $prepago->sede_id, '2027-02-05');

        // 2. Débito al día (próximo cobro el 10 de marzo tras pagar febrero).
        $alDia = $this->contratar('1090000011');
        // 3. Débito que quedará en mora (plan suspendido).
        $enMora = $this->contratar('1090000012');
        $planEnMora = $this->perPlan($enMora);

        $this->p2pColaCobros = ['APPROVED', 'REJECTED'];
        Carbon::setTestNow(Carbon::parse('2027-02-10 06:00:00', 'America/Bogota'));
        $this->artisan('suscripciones:cobrar');
        $this->assertSame(Suscripcion::ESTADO_ACTIVA, $alDia->fresh()->estado);
        $this->assertSame(Suscripcion::ESTADO_EN_MORA, $enMora->fresh()->estado);
        $this->assertEquals(0, $planEnMora->fresh()->estado);

        $this->comoAdmin();
        $respuesta = $this->congelar(['tipo' => 'M', 'plan_id' => null, 'fecha_inicio' => '2027-02-10', 'fecha_fin' => '2027-02-20', 'diferencia' => 1])
            ->assertOk()->assertJsonPath('success', true)->assertJsonPath('dias', 10)->assertJsonPath('congelados', 2);

        // El plan en mora ya no está activo: la masiva ni lo considera.
        $respuesta->assertJsonCount(0, 'omitidos');

        // Plan normal: +10 días (05-feb + 30 días = 07-mar → 17-mar).
        $this->assertSame('2027-03-17', Carbon::parse($planNormal->fresh()->fecha_fin)->toDateString());
        // Débito al día: próximo cobro 10-mar → 20-mar.
        $this->assertSame('2027-03-20', $alDia->fresh()->proximo_cobro->toDateString());
        $this->assertSame('2027-03-20', Carbon::parse($this->perPlan($alDia)->fecha_fin)->toDateString());
        // Débito en mora: intacto.
        $this->assertSame('2027-02-10', $enMora->fresh()->proximo_cobro->toDateString());
        $this->assertSame('2027-02-10', Carbon::parse($planEnMora->fresh()->fecha_fin)->toDateString());

        $this->assertSame(2, CongelacionPlanes::count());
        $this->assertSame(0, CongelacionPlanes::where('persona_id', $enMora->persona_id)->count());
    }

    /** Vitalfutbolero: permanencia de 6 meses y seguro obligatorio a los 15 días. */
    private function planConSeguroYPermanencia(): Plan
    {
        return $this->crearPlan([
            'nombre_plan' => 'Vitalfutbolero', 'valor' => 149000, 'permanencia_meses' => 6,
            'seguro_modo' => 'obligatorio', 'seguro_valor' => 59000, 'seguro_dias_cobro' => 15,
        ], [['mes_desde' => 1, 'mes_hasta' => null, 'valor' => 119900]]);
    }

    public function test_la_congelacion_corre_el_primer_cobro_del_seguro_y_la_permanencia(): void
    {
        $suscripcion = $this->contratar('1090000030', $this->planConSeguroYPermanencia());
        $seguro = SuscripcionCobro::where('suscripcion_id', $suscripcion->id)->where('concepto', 'seguro')->firstOrFail();

        // Contrató el 10 de enero: seguro el 25 de enero, permanencia hasta el 10 de julio.
        $this->assertSame('2027-01-25', $seguro->fecha_programada->toDateString());
        $this->assertSame('2027-07-10', $suscripcion->permanencia_hasta->toDateString());

        $this->comoAdmin();
        $this->congelar(['plan_id' => $this->perPlan($suscripcion)->id])->assertOk()->assertJsonPath('dias', 7);

        $suscripcion->refresh();
        $this->assertSame('2027-02-01', $seguro->fresh()->fecha_programada->toDateString(), 'seguro: 25-ene + 7 días');
        $this->assertSame('2027-07-17', $suscripcion->permanencia_hasta->toDateString(), 'permanencia: 10-jul + 7 días');
        $this->assertSame('2027-02-17', $suscripcion->proximo_cobro->toDateString());
        $this->assertDatabaseHas('pagos_auditoria', ['entidad_tipo' => 'suscripcion', 'entidad_id' => $suscripcion->id, 'evento' => 'congelacion', 'origen' => 'admin']);

        // En la fecha original ya no se cobra el seguro...
        Carbon::setTestNow(Carbon::parse('2027-01-25 06:00:00', 'America/Bogota'));
        $this->artisan('suscripciones:cobrar');
        $this->assertCount(1, $this->p2pCobros);
        $this->assertSame('programado', $seguro->fresh()->estado);

        // ...sino en la nueva.
        Carbon::setTestNow(Carbon::parse('2027-02-01 06:00:00', 'America/Bogota'));
        $this->artisan('suscripciones:cobrar');
        $this->assertSame('aprobado', $seguro->fresh()->estado);
        $this->assertSame(59000, $this->p2pCobros[1]['total']);

        $cobertura = Seguro::where('persona_id', $suscripcion->persona_id)->firstOrFail();
        $renovacion = SuscripcionCobro::where('suscripcion_id', $suscripcion->id)->where('concepto', 'seguro')->where('numero_ciclo', 2)->firstOrFail();
        $this->assertSame('2028-02-01', $cobertura->vigente_hasta->toDateString());
        $this->assertSame('2028-02-01', $renovacion->fecha_programada->toDateString());

        // Segunda congelación (5 días): la renovación sigue atada al vencimiento de la cobertura.
        $this->comoAdmin();
        $this->congelar(['plan_id' => $this->perPlan($suscripcion)->id, 'fecha_inicio' => '2027-02-02', 'fecha_fin' => '2027-02-07'])
            ->assertOk()->assertJsonPath('dias', 5);

        $suscripcion->refresh();
        $this->assertSame('2028-02-01', $renovacion->fresh()->fecha_programada->toDateString());
        $this->assertSame('2028-02-01', $cobertura->fresh()->vigente_hasta->toDateString());
        $this->assertSame('2027-07-22', $suscripcion->permanencia_hasta->toDateString(), 'permanencia: +7 y +5 días');
        $this->assertSame('2027-02-22', $suscripcion->proximo_cobro->toDateString());
    }

    public function test_la_masiva_tambien_corre_seguro_y_permanencia_pero_no_alarga_una_permanencia_cumplida(): void
    {
        $plan = $this->planConSeguroYPermanencia();
        $vigente = $this->contratar('1090000031', $plan);
        $cumplida = $this->contratar('1090000032', $plan);

        // La segunda ya cumplió su permanencia.
        $cumplida->forceFill(['permanencia_hasta' => '2027-01-01'])->save();

        $this->comoAdmin();
        $this->congelar(['tipo' => 'M', 'plan_id' => null, 'fecha_inicio' => '2027-01-12', 'fecha_fin' => '2027-01-22'])
            ->assertOk()->assertJsonPath('dias', 10)->assertJsonPath('congelados', 2);

        $this->assertSame('2027-07-20', $vigente->fresh()->permanencia_hasta->toDateString());
        $this->assertSame('2027-01-01', $cumplida->fresh()->permanencia_hasta->toDateString(), 'una permanencia ya cumplida no revive');

        foreach ([$vigente, $cumplida] as $suscripcion) {
            $this->assertSame('2027-02-20', $suscripcion->fresh()->proximo_cobro->toDateString());
            $this->assertSame('2027-02-04', SuscripcionCobro::where('suscripcion_id', $suscripcion->id)->where('concepto', 'seguro')->firstOrFail()->fecha_programada->toDateString());
        }
    }

    public function test_un_profesor_no_puede_congelar(): void
    {
        $suscripcion = $this->contratar('1090000020');
        Sanctum::actingAs($this->crearUsuario(User::ROL_PROFESOR));

        $this->congelar(['plan_id' => $this->perPlan($suscripcion)->id])->assertStatus(403);
        $this->assertSame(0, CongelacionPlanes::count());
    }
}
