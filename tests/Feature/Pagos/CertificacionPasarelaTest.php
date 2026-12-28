<?php

namespace Tests\Feature\Pagos;

use App\Mail\Notificaciones;
use App\Models\Empresa;
use App\Models\OrdenPago;
use App\Models\PagoAuditoria;
use App\Models\Plan;
use App\Models\Suscripcion;
use App\Models\SuscripcionCobro;
use App\Models\TokenPago;
use App\Models\TransaccionPago;
use App\Models\User;
use App\Models\WebhookPasarela;
use App\Services\Pagos\Pagador;
use App\Services\Pagos\PlacetoPay\PlacetoPayClient;
use App\Services\Pagos\RegistroTransacciones;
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

/**
 * Requisitos de la certificación Avalpay/PlacetoPay que no son el camino del
 * rechazo (ese está en CicloSuscripcionTest y PanelSuscripcionesTest):
 * indicador MIT/CIT, referencias, pago pendiente, datos del comercio,
 * validación de entrada, IP del cobro y aviso de rechazo tardío.
 */
class CertificacionPasarelaTest extends TestCase
{
    use RefreshDatabase;
    use CreaDatosVitalfut;
    use SimulaPlacetoPay;

    const REFERENCIA = '/^[A-Za-z0-9]{1,32}$/';

    /** @var Plan */
    private $plan;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::create(2027, 1, 10, 10, 0, 0, 'America/Bogota'));
        Storage::fake('public');
        Mail::fake();
        Notification::fake();
        $this->simularPasarela();

        Empresa::create([
            'nit' => '901000000-1', 'razon_social' => 'GRUPO MEDICO Y DEPORTIVO VITAL FUT SAS', 'direccion' => 'Calle 1 # 2-3',
            'representante' => 'Representante Reservado', 'telefono' => '3170000000', 'correo' => 'contacto@example.com',
        ]);

        $this->plan = $this->crearPlan(['nombre_plan' => 'Mes a mes', 'valor' => 149900], [
            ['mes_desde' => 1, 'mes_hasta' => null, 'valor' => 129900],
        ]);

        // Usuario de servicio de la landing.
        Sanctum::actingAs($this->crearUsuario(User::ROL_CLIENTE));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function cuerpo(array $extra = []): array
    {
        return array_replace_recursive([
            'plan_id' => $this->plan->id,
            'documento' => '1090123456',
            'tipo_doc' => 'CC',
            'cliente' => [
                'nombres' => 'Carlos', 'apellidos' => 'Nuevo', 'correo' => 'carlos.nuevo@example.com',
                'telefono' => '3009998877', 'fecha_nacimiento' => '1998-03-10',
            ],
            'acepta_terminos' => true,
            'acepta_tratamiento_datos' => true,
            'acepta_debito_automatico' => true,
        ], $extra);
    }

    private function crearOrden(array $extra = [])
    {
        return $this->postJson('/api/checkout/ordenes', $this->cuerpo($extra), ['Idempotency-Key' => Str::random(32)]);
    }

    /** Compra completa: tarjeta inscrita y mes 1 cobrado. */
    private function contratar(array $extra = []): Suscripcion
    {
        $this->p2pEstadoSesion = 'PENDING';
        $uuid = $this->crearOrden($extra)->assertStatus(201)->json('data.orden');

        $this->p2pEstadoSesion = 'APPROVED';
        Carbon::setTestNow(Carbon::now()->addSeconds(10));
        $this->getJson("/api/checkout/ordenes/{$uuid}")->assertOk()->assertJsonPath('data.estado', 'aprobada');

        return Suscripcion::where('orden_id', OrdenPago::where('uuid', $uuid)->value('id'))->firstOrFail();
    }

    private function irA(string $fecha): void
    {
        Carbon::setTestNow(Carbon::parse($fecha.' 06:00:00', 'America/Bogota'));
    }

    /* =====================================================================
     | Indicador MIT / CIT
     | ================================================================== */

    public function test_cada_operacion_envia_su_indicador_mit_cit_en_la_raiz_y_queda_guardado(): void
    {
        $suscripcion = $this->contratar();

        // Sesión de tokenización: el tarjetahabiente está presente.
        $sesion = $this->p2pCuerpos('/api/session')[0];
        $this->assertSame(['initiatorIndicator' => 'CARDHOLDER_COF'], $sesion['metadata'], 'metadata va en la raíz, al nivel de auth');
        $this->assertArrayNotHasKey('metadata', $sesion['subscription']);
        $this->assertArrayHasKey('auth', $sesion);

        // Primer cobro, justo después de inscribir la tarjeta.
        $primerCobro = $this->p2pCuerpos('/api/collect')[0];
        $this->assertSame(['initiatorIndicator' => 'CARDHOLDER_COF'], $primerCobro['metadata']);
        $this->assertArrayNotHasKey('metadata', $primerCobro['payment']);

        // Cobro del cron: lo inicia el comercio.
        $this->irA('2027-02-10');
        $this->artisan('suscripciones:cobrar');
        $recurrente = $this->p2pCuerpos('/api/collect')[1];
        $this->assertSame(['initiatorIndicator' => 'MERCHANT_COF'], $recurrente['metadata']);

        // Evidencia en transacciones_pago.request_data (el Redactor no la quita).
        $this->assertSame('CARDHOLDER_COF', TransaccionPago::where('operacion', 'sesion_token')->firstOrFail()->request_data['initiatorIndicator']);
        $this->assertSame('CARDHOLDER_COF', TransaccionPago::where('operacion', 'collect')->whereNotNull('orden_id')->firstOrFail()->request_data['initiatorIndicator']);
        $this->assertSame('MERCHANT_COF', TransaccionPago::where('operacion', 'collect')->whereNotNull('suscripcion_cobro_id')
            ->where('suscripcion_id', $suscripcion->id)->whereNull('orden_id')->firstOrFail()->request_data['initiatorIndicator']);
    }

    public function test_cobrar_ahora_desde_el_panel_tambien_es_iniciado_por_el_comercio(): void
    {
        $suscripcion = $this->contratar();
        $cobro = SuscripcionCobro::where('suscripcion_id', $suscripcion->id)->where('numero_ciclo', 2)->firstOrFail();

        Carbon::setTestNow(Carbon::parse('2027-02-10 12:00:00', 'America/Bogota'));
        Sanctum::actingAs($this->crearUsuario(User::ROL_ADMIN));
        $this->post(route('suscripciones.cobros.reintentar', $cobro))->assertSessionHas('success');

        $this->assertSame('MERCHANT_COF', $this->p2pCuerpos('/api/collect')[1]['metadata']['initiatorIndicator']);
    }

    public function test_la_sesion_de_pago_unico_no_envia_indicador_mientras_no_se_configure(): void
    {
        config(['pagos.tipos_web' => ['suscripcion', 'prepago']]);
        $prepago = $this->crearPlan(['tipo_plan' => Plan::TIPO_PREPAGO, 'numero_clases' => 8, 'numero_dias' => 30, 'valor' => 119000]);

        $this->crearOrden(['plan_id' => $prepago->id, 'documento' => '1090999111'])->assertStatus(201);
        $this->assertArrayNotHasKey('metadata', $this->p2pCuerpos('/api/session')[0]);

        // Si Avalpay pide uno, basta la variable de entorno.
        config(['placetopay.indicadores.sesion_pago' => 'cardholder_cof']);
        $this->crearOrden(['plan_id' => $prepago->id, 'documento' => '1090999222'])->assertStatus(201);
        $this->assertSame('CARDHOLDER_COF', $this->p2pCuerpos('/api/session')[1]['metadata']['initiatorIndicator']);
    }

    public function test_el_reenvio_por_timeout_repite_la_misma_referencia_y_el_mismo_indicador(): void
    {
        $this->contratar();

        $this->p2pCobroSinRespuesta = true;
        $this->irA('2027-02-10');
        $this->artisan('suscripciones:cobrar');
        $this->p2pCobroSinRespuesta = false;

        // Aunque la configuración cambie entre el envío y el reenvío.
        config(['placetopay.indicadores.cobro_recurrente' => 'MERCHANT_RECURRING_VARIABLE_AMOUNT']);
        $this->artisan('pagos:sonda')->assertExitCode(0);

        $cobros = $this->p2pCuerpos('/api/collect');
        $this->assertCount(3, $cobros, 'el alta, el envío sin respuesta y el reenvío');
        $this->assertSame($cobros[1]['payment']['reference'], $cobros[2]['payment']['reference']);
        $this->assertSame('MERCHANT_COF', $cobros[1]['metadata']['initiatorIndicator']);
        $this->assertSame('MERCHANT_COF', $cobros[2]['metadata']['initiatorIndicator']);
        $this->assertSame('aprobado', SuscripcionCobro::where('numero_ciclo', 2)->value('estado'));
    }

    public function test_un_indicador_no_admitido_detiene_la_operacion_sin_dejar_nada_a_medias(): void
    {
        // Compra: no se crea la orden.
        config(['placetopay.indicadores.sesion_suscripcion' => 'INVENTADO']);
        $this->crearOrden()->assertStatus(500)->assertJsonPath('code', 'error_interno');
        $this->assertSame(0, OrdenPago::count());
        $this->assertCount(0, $this->p2pCuerpos('/api/session'));

        // Cobro recurrente: no se envía ni se consume un intento.
        config(['placetopay.indicadores.sesion_suscripcion' => 'CARDHOLDER_COF']);
        $suscripcion = $this->contratar();
        config(['placetopay.indicadores.cobro_recurrente' => 'INVENTADO']);
        $this->irA('2027-02-10');
        $this->artisan('suscripciones:cobrar');

        $cobro = SuscripcionCobro::where('suscripcion_id', $suscripcion->id)->where('numero_ciclo', 2)->firstOrFail();
        $this->assertSame('programado', $cobro->estado);
        $this->assertSame(0, $cobro->intentos);
        $this->assertCount(1, $this->p2pCobros);

        // El cliente HTTP tampoco lo deja pasar si le llega por otro camino.
        $this->expectException(\InvalidArgumentException::class);
        app(PlacetoPayClient::class)->cobrarConToken(['token' => 't', 'referencia' => 'REF1', 'total' => 1000, 'pagador' => [], 'iniciador' => 'OTRO']);
    }

    /* =====================================================================
     | Referencias
     | ================================================================== */

    public function test_todas_las_referencias_enviadas_son_alfanumericas_y_coinciden_con_las_guardadas(): void
    {
        $seguro = $this->crearPlan(['nombre_plan' => 'Con seguro', 'seguro_modo' => 'obligatorio', 'seguro_valor' => 59000, 'seguro_dias_cobro' => 5], [
            ['mes_desde' => 1, 'mes_hasta' => null, 'valor' => 129900],
        ]);
        $this->contratar(['plan_id' => $seguro->id]);

        $this->p2pColaCobros = ['APPROVED', 'REJECTED', 'APPROVED'];
        foreach (['2027-01-15', '2027-02-10', '2027-02-13'] as $dia) {
            $this->irA($dia);
            $this->artisan('suscripciones:cobrar');
        }

        $enviadas = [$this->p2pCuerpos('/api/session')[0]['subscription']['reference']];
        foreach ($this->p2pCuerpos('/api/collect') as $cobro) {
            $enviadas[] = $cobro['payment']['reference'];
        }

        $this->assertCount(5, $enviadas, 'sesión, primer cobro, seguro y dos intentos de la mensualidad');
        $this->assertCount(5, array_unique($enviadas), 'una referencia distinta por operación');

        foreach ($enviadas as $referencia) {
            $this->assertMatchesRegularExpression(self::REFERENCIA, $referencia);
            $this->assertTrue(TransaccionPago::where('referencia', $referencia)->exists(), "la referencia {$referencia} enviada es la guardada");
        }

        // Formato: orden VFO{id}{4 letras}, primer cobro + "C1", cobros VFS{id}{concepto}{ciclo}I{intento}{sufijo}.
        $orden = OrdenPago::firstOrFail();
        $this->assertMatchesRegularExpression('/^VFO'.$orden->id.'[A-Z]{4}$/', $orden->referencia);
        $this->assertSame($orden->referencia.'C1', $enviadas[1]);
        $this->assertMatchesRegularExpression('/^VFS\d+S1I1[0-9A-F]{4}$/', $enviadas[2]);
        $this->assertMatchesRegularExpression('/^VFS\d+M2I1[0-9A-F]{4}$/', $enviadas[3]);
        $this->assertMatchesRegularExpression('/^VFS\d+M2I2[0-9A-F]{4}$/', $enviadas[4]);
    }

    public function test_el_cliente_http_no_envia_una_referencia_con_simbolos_o_de_mas_de_32_caracteres(): void
    {
        $cliente = app(PlacetoPayClient::class);

        foreach (['VFO1-ABCD', 'VFO 1', '', str_repeat('A', 33), 'VFO_1'] as $referencia) {
            try {
                $cliente->cobrarConToken(['token' => 't', 'referencia' => $referencia, 'total' => 1000, 'pagador' => []]);
                $this->fail("La referencia \"{$referencia}\" no debió enviarse");
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('Referencia de pago no válida', $e->getMessage());
            }
        }

        $this->assertCount(0, $this->p2pCuerpos('/api/collect'));
    }

    public function test_si_la_pasarela_devuelve_otra_referencia_el_cobro_no_se_aplica_y_se_avisa(): void
    {
        config(['pagos.correo_admin' => 'admin@example.com']);
        $suscripcion = $this->contratar();

        $this->p2pReferenciaDevuelta = 'OTRA123';
        $this->irA('2027-02-10');
        $this->artisan('suscripciones:cobrar');

        $cobro = SuscripcionCobro::where('suscripcion_id', $suscripcion->id)->where('numero_ciclo', 2)->firstOrFail();
        $transaccion = TransaccionPago::where('suscripcion_cobro_id', $cobro->id)->firstOrFail();

        $this->assertSame('en_proceso', $cobro->estado, 'un resultado con otra referencia no aprueba ni rechaza nada');
        $this->assertSame(RegistroTransacciones::RAZON_REFERENCIA, $transaccion->razon);
        $this->assertSame(TransaccionPago::ESTADO_ERROR, $transaccion->estado);
        $this->assertSame(Suscripcion::ESTADO_ACTIVA, $suscripcion->fresh()->estado);
        $this->assertSame(1, $suscripcion->fresh()->ciclo_actual);

        $auditoria = PagoAuditoria::where('entidad_tipo', 'cobro')->where('entidad_id', $cobro->id)->where('evento', 'referencia_no_coincide')->get();
        $this->assertCount(1, $auditoria);
        $this->assertSame($transaccion->referencia, $auditoria[0]->detalle['esperada']);
        $this->assertSame('OTRA123', $auditoria[0]->detalle['recibida']);
        Mail::assertQueued(Notificaciones::class, function (Notificaciones $correo) {
            return $correo->hasTo('admin@example.com') && strpos((string) $correo->detalleCorreo['Subject'], 'Referencia de pago no coincide') !== false;
        });

        // La sonda no lo reenvía ni vuelve a avisar: queda para revisión manual.
        $enviados = count($this->p2pCuerpos('/api/collect'));
        $this->artisan('pagos:sonda')->assertExitCode(0);
        $this->artisan('pagos:sonda')->assertExitCode(0);
        $this->assertCount($enviados, $this->p2pCuerpos('/api/collect'));
        $this->assertSame(1, PagoAuditoria::where('evento', 'referencia_no_coincide')->count());
        $this->assertSame('en_proceso', $cobro->fresh()->estado);
    }

    public function test_una_sesion_que_responde_con_otra_referencia_no_aprueba_la_orden(): void
    {
        $uuid = $this->crearOrden()->assertStatus(201)->json('data.orden');
        $orden = OrdenPago::firstOrFail();

        $this->p2pEstadoSesion = 'APPROVED';
        $this->p2pReferenciaDevuelta = 'AJENA999';
        Carbon::setTestNow(Carbon::now()->addSeconds(10));
        $this->getJson("/api/checkout/ordenes/{$uuid}")->assertOk()->assertJsonPath('data.estado', 'pendiente');

        $this->assertSame(0, TokenPago::count());
        $this->assertSame(0, Suscripcion::count());
        $this->assertCount(0, $this->p2pCobros);
        $this->assertTrue(PagoAuditoria::where('entidad_tipo', 'orden')->where('entidad_id', $orden->id)->where('evento', 'referencia_no_coincide')->exists());
    }

    public function test_el_webhook_con_otra_referencia_no_se_procesa(): void
    {
        $this->crearOrden()->assertStatus(201);
        $orden = OrdenPago::firstOrFail();
        $this->p2pEstadoSesion = 'APPROVED';
        Carbon::setTestNow(Carbon::now()->addSeconds(10));

        $this->postJson('/api/webhooks/placetopay', $this->p2pNotificacion($orden->request_id, 'APPROVED', 'OTRAREF1'))->assertOk();

        $this->assertSame(OrdenPago::ESTADO_PENDIENTE, $orden->fresh()->estado);
        $this->assertSame(0, Suscripcion::count());
        $this->assertStringContainsString('referencia no coincide', WebhookPasarela::firstOrFail()->resultado);
        $this->assertSame(1, PagoAuditoria::where('entidad_tipo', 'orden')->where('evento', 'referencia_no_coincide')->count());

        // Con la referencia correcta sí se resuelve.
        $this->postJson('/api/webhooks/placetopay', $this->p2pNotificacion($orden->request_id, 'APPROVED', $orden->referencia))->assertOk();
        $this->assertSame(OrdenPago::ESTADO_APROBADA, $orden->fresh()->estado);
    }

    public function test_una_orden_con_referencia_del_formato_anterior_cobra_con_una_referencia_alfanumerica(): void
    {
        // Orden que quedó abierta antes del cambio de formato (con guion).
        $uuid = $this->crearOrden()->assertStatus(201)->json('data.orden');
        $orden = OrdenPago::firstOrFail();
        $anterior = 'VFO'.$orden->id.'-A7K2';
        TransaccionPago::where('referencia', $orden->referencia)->update(['referencia' => $anterior]);
        $orden->forceFill(['referencia' => $anterior])->save();
        $this->p2pSesiones[$orden->request_id]['referencia'] = $anterior;

        $this->p2pEstadoSesion = 'APPROVED';
        Carbon::setTestNow(Carbon::now()->addSeconds(10));
        $this->getJson("/api/checkout/ordenes/{$uuid}")->assertOk()->assertJsonPath('data.estado', 'aprobada');

        $this->assertSame('VFO'.$orden->id.'A7K2C1', $this->p2pCobros[0]['reference']);
    }

    /* =====================================================================
     | Pago pendiente y datos del comercio
     | ================================================================== */

    public function test_un_segundo_intento_con_pago_pendiente_devuelve_referencia_valor_y_contacto(): void
    {
        $this->crearOrden()->assertStatus(201);
        $orden = OrdenPago::firstOrFail();

        $respuesta = $this->crearOrden()->assertStatus(409)->assertJsonPath('code', 'pago_pendiente');
        $respuesta->assertJsonPath('pago_pendiente.referencia', $orden->referencia)
            ->assertJsonPath('pago_pendiente.monto', 129900)
            ->assertJsonPath('pago_pendiente.moneda', 'COP')
            ->assertJsonPath('contacto.telefono', '3170000000')
            ->assertJsonPath('contacto.correo', 'contacto@example.com');
        $this->assertNotNull($respuesta->json('pago_pendiente.fecha'));

        $mensaje = $respuesta->json('message');
        $this->assertStringContainsString('tu pago con referencia '.$orden->referencia.' por $ 129.900 COP se encuentra PENDIENTE', $mensaje);
        $this->assertStringContainsString('al teléfono 3170000000 o al correo contacto@example.com', $mensaje);

        // Lo mismo en el paso 1 del checkout.
        $this->postJson('/api/checkout/cliente', ['documento' => '1090123456'])->assertOk()
            ->assertJsonPath('data.puede_comprar', false)
            ->assertJsonPath('data.motivo_bloqueo', 'pago_pendiente')
            ->assertJsonPath('data.pago_pendiente.referencia', $orden->referencia)
            ->assertJsonPath('data.pago_pendiente.monto', 129900)
            ->assertJsonPath('data.contacto.telefono', '3170000000');

        // Sin pago en curso esos campos van vacíos; nunca salen datos personales.
        $this->postJson('/api/checkout/cliente', ['documento' => '1090000001'])->assertOk()
            ->assertJsonPath('data.pago_pendiente', null)
            ->assertJsonPath('data.contacto', null);
        $this->assertStringNotContainsString('carlos.nuevo', $respuesta->getContent());
    }

    public function test_la_orden_trae_contacto_y_distingue_la_cancelacion_del_usuario(): void
    {
        $uuid = $this->crearOrden()->assertStatus(201)
            ->assertJsonPath('data.contacto.telefono', '3170000000')
            ->assertJsonPath('data.contacto.correo', 'contacto@example.com')
            ->assertJsonPath('data.detalle_estado', null)
            ->json('data.orden');

        // "No deseo continuar" en la pasarela: razón ?C.
        $this->p2pEstadoSesion = 'REJECTED';
        $this->p2pRazonSesion = '?C';
        Carbon::setTestNow(Carbon::now()->addSeconds(10));

        $respuesta = $this->getJson("/api/checkout/ordenes/{$uuid}")->assertOk()
            ->assertJsonPath('data.estado', 'rechazada')
            ->assertJsonPath('data.detalle_estado', 'cancelada_por_usuario')
            ->assertJsonPath('data.monto_total', 129900)
            ->assertJsonPath('data.moneda', 'COP')
            ->assertJsonPath('data.contacto.telefono', '3170000000');

        // Resumen completo también en un estado no aprobado: referencia, estado, valor y fecha.
        $this->assertNotEmpty($respuesta->json('data.referencia'));
        $this->assertNotEmpty($respuesta->json('data.fecha'));
    }

    public function test_un_rechazo_del_banco_no_se_marca_como_cancelacion_del_usuario(): void
    {
        config(['pagos.tipos_web' => ['suscripcion', 'prepago']]);
        $prepago = $this->crearPlan(['tipo_plan' => Plan::TIPO_PREPAGO, 'numero_clases' => 8, 'numero_dias' => 30, 'valor' => 119000]);
        $uuid = $this->crearOrden(['plan_id' => $prepago->id])->assertStatus(201)->json('data.orden');

        $this->p2pEstadoSesion = 'REJECTED';
        Carbon::setTestNow(Carbon::now()->addSeconds(10));

        $this->getJson("/api/checkout/ordenes/{$uuid}")->assertOk()
            ->assertJsonPath('data.estado', 'rechazada')
            ->assertJsonPath('data.detalle_estado', null);
    }

    public function test_los_datos_del_comercio_salen_de_la_tabla_empresa_sin_el_representante(): void
    {
        $respuesta = $this->getJson('/api/comercio')->assertOk()->assertJsonPath('success', true);

        $this->assertSame([
            'razon_social' => 'GRUPO MEDICO Y DEPORTIVO VITAL FUT SAS',
            'nit' => '901000000-1',
            'direccion' => 'Calle 1 # 2-3',
            'telefono' => '3170000000',
            'correo' => 'contacto@example.com',
        ], $respuesta->json('data'));
        $this->assertStringNotContainsString('Representante Reservado', $respuesta->getContent());

        // Sin fila de empresa: queda el correo de administración y el resto vacío.
        Empresa::query()->delete();
        config(['pagos.correo_admin' => 'admin@example.com']);
        $this->getJson('/api/comercio')->assertOk()
            ->assertJsonPath('data.correo', 'admin@example.com')
            ->assertJsonPath('data.razon_social', null)
            ->assertJsonPath('data.telefono', null);

        $this->app['auth']->forgetGuards();
        $this->getJson('/api/comercio')->assertStatus(401);
    }

    /* =====================================================================
     | Validación de entrada
     | ================================================================== */

    /**
     * @dataProvider documentosInvalidos
     */
    public function test_el_documento_debe_cumplir_el_formato_de_su_tipo(string $tipo, string $documento): void
    {
        $this->crearOrden(['tipo_doc' => $tipo, 'documento' => $documento])
            ->assertStatus(422)->assertJsonPath('code', 'datos_invalidos')->assertJsonValidationErrors(['documento']);

        $this->assertSame(0, OrdenPago::count());
    }

    public function documentosInvalidos(): array
    {
        return [
            'CC que empieza por 0' => ['CC', '0123456789'],
            'CC de 3 digitos' => ['CC', '123'],
            'CC de 11 digitos' => ['CC', '12345678901'],
            'CC con la etiqueta del panel' => ['Cedula de ciudadanía', '12345678901'],
            'TI de 4 digitos' => ['TI', '1234'],
            'TI de 13 digitos' => ['TI', '1234567890123'],
            'CE de 9 digitos' => ['CE', '123456789'],
            'CE que empieza por 0' => ['CE', '0123456'],
            'pasaporte de 17 digitos' => ['PPN', '12345678901234567'],
            'con letras' => ['PPN', 'AB123456'],
        ];
    }

    /**
     * @dataProvider documentosValidos
     */
    public function test_acepta_los_documentos_validos_de_cada_tipo(string $tipo, string $documento): void
    {
        $this->crearOrden(['tipo_doc' => $tipo, 'documento' => $documento])->assertStatus(201);
    }

    public function documentosValidos(): array
    {
        return [
            'CC de 4 digitos' => ['CC', '1234'],
            'CC de 10 digitos' => ['CC', '1090123456'],
            'TI de 12 digitos' => ['TI', '123456789012'],
            'CE de 8 digitos' => ['CE', '12345678'],
            'pasaporte de 16 digitos con cero inicial' => ['PPN', '0123456789012345'],
        ];
    }

    public function test_nombres_solo_con_letras_y_celular_colombiano(): void
    {
        // Son muchas peticiones seguidas con el mismo documento: sin el límite por minuto.
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);

        foreach (["O'Brien", 'Ana-María', 'Sr. Pedro', 'Pedro2'] as $nombre) {
            $this->crearOrden(['cliente' => ['nombres' => $nombre]])->assertStatus(422)->assertJsonValidationErrors(['cliente.nombres']);
            $this->crearOrden(['cliente' => ['apellidos' => $nombre]])->assertStatus(422)->assertJsonValidationErrors(['cliente.apellidos']);
        }

        // Un fijo o un número incompleto ya no se aceptan (antes se omitían sin aviso al enviarlos a la pasarela).
        foreach (['6012345678', '300111223', '30011122334', '2001112233'] as $telefono) {
            $this->crearOrden(['cliente' => ['telefono' => $telefono]])->assertStatus(422)->assertJsonValidationErrors(['cliente.telefono']);
        }

        $this->assertSame(0, OrdenPago::count());

        $this->crearOrden(['cliente' => ['nombres' => 'María José', 'apellidos' => 'Ñáñez Güiza', 'telefono' => '3151234567']])->assertStatus(201);
        $comprador = $this->p2pCuerpos('/api/session')[0]['buyer'];
        $this->assertSame('María José', $comprador['name']);
        $this->assertSame('Ñáñez Güiza', $comprador['surname']);
        $this->assertSame('+573151234567', $comprador['mobile']);
    }

    public function test_los_nombres_de_personas_antiguas_se_sanean_antes_de_enviarlos_a_la_pasarela(): void
    {
        $persona = $this->crearPersona(['documento' => '1090555001', 'nombres' => "Ana-María  D'", 'apellidos' => 'Pérez Jr. 2']);

        $pagador = Pagador::desdePersona($persona);
        $this->assertSame('Ana María D', $pagador['nombres']);
        $this->assertSame('Pérez Jr', $pagador['apellidos']);

        $this->crearOrden(['documento' => '1090555001'])->assertStatus(201);
        $this->assertSame('Ana María D', $this->p2pCuerpos('/api/session')[0]['buyer']['name']);
    }

    /* =====================================================================
     | IP y agente del cobro iniciado por el comercio
     | ================================================================== */

    public function test_el_cobro_del_cron_informa_la_ip_y_el_agente_con_que_se_inscribio_la_tarjeta(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '190.25.10.7', 'HTTP_USER_AGENT' => 'NavegadorDePrueba/1.0']);
        $suscripcion = $this->contratar();

        $this->irA('2027-02-10');
        $this->artisan('suscripciones:cobrar');

        $recurrente = $this->p2pCuerpos('/api/collect')[1];
        $this->assertSame('190.25.10.7', $recurrente['ipAddress']);
        $this->assertSame('NavegadorDePrueba/1.0', $recurrente['userAgent']);

        // Sin esos datos en la orden: los del servidor, nunca vacíos.
        OrdenPago::where('id', $suscripcion->orden_id)->update(['ip' => null, 'user_agent' => null]);
        $this->irA('2027-03-10');
        $this->artisan('suscripciones:cobrar');

        $siguiente = $this->p2pCuerpos('/api/collect')[2];
        $this->assertSame('127.0.0.1', $siguiente['ipAddress']);
        $this->assertSame('VitalFut-Core/1.0 (cobro programado)', $siguiente['userAgent']);
    }

    public function test_la_sesion_expira_entre_10_y_30_minutos(): void
    {
        $this->assertGreaterThanOrEqual(10, config('placetopay.expiracion_minutos'));
        $this->assertLessThanOrEqual(30, config('placetopay.expiracion_minutos'));

        $this->crearOrden()->assertStatus(201);
        $expira = Carbon::parse($this->p2pCuerpos('/api/session')[0]['expiration']);
        $minutos = Carbon::now()->diffInMinutes($expira, false);

        $this->assertGreaterThanOrEqual(10, $minutos);
        $this->assertLessThanOrEqual(30, $minutos);
    }

    /* =====================================================================
     | Rechazo tardío (PSE): el cliente ya salió de la página
     | ================================================================== */

    public function test_un_rechazo_tardio_de_pago_unico_avisa_al_cliente_por_correo(): void
    {
        config(['pagos.tipos_web' => ['suscripcion', 'prepago']]);
        $prepago = $this->crearPlan(['tipo_plan' => Plan::TIPO_PREPAGO, 'numero_clases' => 8, 'numero_dias' => 30, 'valor' => 119000]);

        $uuid = $this->crearOrden(['plan_id' => $prepago->id])->assertStatus(201)->json('data.orden');
        $orden = OrdenPago::firstOrFail();

        // El banco deja la transacción en validación: la orden pasa a "procesando".
        $this->p2pPagoEnValidacion = true;
        Carbon::setTestNow(Carbon::now()->addSeconds(10));
        $respuesta = $this->getJson("/api/checkout/ordenes/{$uuid}")->assertOk()->assertJsonPath('data.estado', 'procesando');
        $this->assertStringContainsString('tu pago con referencia '.$orden->referencia.' por $ 119.000 COP se encuentra PENDIENTE', $respuesta->json('data.mensaje'));
        $this->assertStringContainsString('3170000000', $respuesta->json('data.mensaje'));
        Mail::assertNothingQueued();

        // Horas después el banco lo rechaza y la sonda lo resuelve.
        $this->p2pEstadoSesion = 'REJECTED';
        Carbon::setTestNow(Carbon::now()->addHours(3));
        $this->artisan('pagos:sonda')->assertExitCode(0);

        $this->assertSame(OrdenPago::ESTADO_RECHAZADA, $orden->fresh()->estado);
        $this->assertNull($orden->fresh()->datos_cliente);
        Mail::assertQueued(Notificaciones::class, function (Notificaciones $correo) use ($orden) {
            $mensaje = (string) $correo->detalleCorreo['mensaje'];

            return $correo->hasTo('carlos.nuevo@example.com')
                && strpos($mensaje, 'tu pago con referencia '.$orden->referencia.' por $119.000 COP NO fue aprobado') !== false;
        });
    }

    /* =====================================================================
     | Histórico de transacciones
     | ================================================================== */

    public function test_el_cliente_ve_sus_ultimos_pagos_en_linea_y_su_tarjeta_inscrita(): void
    {
        $suscripcion = $this->contratar();
        $this->p2pColaCobros = ['REJECTED'];
        $this->irA('2027-02-10');
        $this->artisan('suscripciones:cobrar');

        $referencias = TransaccionPago::where('persona_id', $suscripcion->persona_id)->where('operacion', 'collect')->pluck('referencia');
        $this->assertCount(2, $referencias);

        $cliente = User::where('persona_id', $suscripcion->persona_id)->firstOrFail();
        Sanctum::actingAs($cliente);

        $pagina = $this->get(route('persona.historico'))->assertOk()
            ->assertSee('Mis pagos en línea')
            ->assertSee('Autorización / CUS')
            ->assertSee('999999')
            ->assertSee('COP $129.900')
            ->assertSee('Aprobado')
            ->assertSee('Rechazado')
            ->assertSee('Fondos o cupo insuficiente en la tarjeta')
            ->assertSee('Visa terminada en 1111')
            ->assertDontSee('tok_');

        foreach ($referencias as $referencia) {
            $pagina->assertSee($referencia);
        }

        // Administración ve la moneda y la autorización de cada pago web.
        // (La sesión en memoria del test conserva la huella del usuario anterior.)
        $this->app['session.store']->flush();
        Sanctum::actingAs($this->crearUsuario(User::ROL_ADMIN));
        $this->get(route('pagos.index'))->assertOk()->assertSee('Autorización / CUS')->assertSee('999999')->assertSee('COP $129.900');
        $this->get(route('suscripciones.show', $suscripcion))->assertOk()->assertSee('COP $129.900');
    }

    public function test_un_rechazo_con_el_cliente_aun_en_la_pagina_no_envia_correo(): void
    {
        $uuid = $this->crearOrden()->assertStatus(201)->json('data.orden');

        $this->p2pEstadoSesion = 'REJECTED';
        $this->p2pRazonSesion = '?C';
        Carbon::setTestNow(Carbon::now()->addSeconds(10));
        $this->getJson("/api/checkout/ordenes/{$uuid}")->assertOk()->assertJsonPath('data.estado', 'rechazada');

        Mail::assertNothingQueued();
    }
}
