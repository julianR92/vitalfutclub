<?php

namespace Tests\Feature\Pagos;

use App\Mail\Notificaciones;
use App\Models\Empresa;
use App\Models\Factura;
use App\Models\OrdenPago;
use App\Models\PagoAuditoria;
use App\Models\PerPLanes;
use App\Models\Persona;
use App\Models\Plan;
use App\Models\Suscripcion;
use App\Models\SuscripcionCobro;
use App\Models\TokenPago;
use App\Models\TransaccionPago;
use App\Models\User;
use App\Models\WebhookPasarela;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreaDatosVitalfut;
use Tests\Concerns\SimulaPlacetoPay;
use Tests\TestCase;

class CheckoutDebitoAutomaticoTest extends TestCase
{
    use RefreshDatabase;
    use CreaDatosVitalfut;
    use SimulaPlacetoPay;

    /** @var Plan */
    private $plan;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Mail::fake();
        Notification::fake();
        $this->simularPasarela();

        Empresa::create([
            'nit' => '900000000-1', 'razon_social' => 'VitalFut SAS', 'direccion' => 'Calle 1',
            'representante' => 'Rep Legal', 'telefono' => '3000000000', 'correo' => 'empresa@example.com',
        ]);

        // Vitalfutbolero: 75.000 los 2 primeros meses, luego 119.900; seguro opcional a los 15 días.
        $this->plan = $this->crearPlan([
            'nombre_plan' => 'Vitalfutbolero', 'valor' => 149000, 'permanencia_meses' => 6,
            'seguro_modo' => 'opcional', 'seguro_valor' => 59000, 'seguro_dias_cobro' => 15,
        ], [
            ['mes_desde' => 1, 'mes_hasta' => 2, 'valor' => 75000],
            ['mes_desde' => 3, 'mes_hasta' => null, 'valor' => 119900],
        ]);

        // Usuario de servicio de la landing.
        Sanctum::actingAs($this->crearUsuario(User::ROL_CLIENTE));
    }

    private function cuerpo(array $extra = []): array
    {
        return array_merge([
            'plan_id' => $this->plan->id,
            'documento' => '1090123456',
            'tipo_doc' => 'Cedula de ciudadanía',
            'cliente' => [
                'nombres' => 'Carlos', 'apellidos' => 'Nuevo', 'correo' => 'carlos.nuevo@example.com',
                'telefono' => '3009998877', 'fecha_nacimiento' => '1998-03-10', 'direccion' => 'Calle 5',
            ],
            'incluir_seguro' => true,
            'acepta_terminos' => true,
            'acepta_tratamiento_datos' => true,
            'acepta_debito_automatico' => true,
        ], $extra);
    }

    private function crearOrden(array $extra = [], ?string $llave = null)
    {
        return $this->postJson('/api/checkout/ordenes', $this->cuerpo($extra), [
            'Idempotency-Key' => $llave ?: Str::random(32),
        ]);
    }

    public function test_consulta_de_documento_no_expone_datos_personales(): void
    {
        $this->crearPersona([
            'documento' => '1098111222', 'nombres' => 'María José', 'apellidos' => 'Rojas',
            'correo' => 'maria.rojas@gmail.com', 'telefono' => '3151234567', 'direccion' => 'Carrera 9 # 1-2',
        ]);

        $respuesta = $this->postJson('/api/checkout/cliente', ['documento' => '1098111222'])->assertOk();

        $respuesta->assertJsonPath('data.existe', true)
            ->assertJsonPath('data.puede_comprar', true)
            ->assertJsonPath('data.telefono', '******4567');

        $texto = $respuesta->getContent();
        $this->assertStringNotContainsString('maria.rojas', $texto);
        $this->assertStringNotContainsString('3151234567', $texto);
        $this->assertStringNotContainsString('Carrera 9', $texto);
        $this->assertStringNotContainsString('Rojas', $texto);

        $this->postJson('/api/checkout/cliente', ['documento' => '5550001'])
            ->assertOk()->assertJsonPath('data.existe', false);
        $this->postJson('/api/checkout/cliente', ['documento' => '12ab'])->assertStatus(422);
    }

    public function test_crear_orden_calcula_el_valor_en_el_servidor_y_devuelve_la_url_de_la_pasarela(): void
    {
        $respuesta = $this->crearOrden(['monto_total' => 1, 'precio_final' => 1])->assertStatus(201);

        $respuesta->assertJsonPath('data.estado', 'pendiente')
            ->assertJsonPath('data.monto_total', 75000)
            ->assertJsonPath('data.tipo', 'suscripcion')
            ->assertJsonPath('data.seguro.incluido', true)
            ->assertJsonPath('data.seguro.cobrado_en_este_pago', false);

        $this->assertStringStartsWith('https://checkout.test.invalid/session/', $respuesta->json('data.process_url'));

        $orden = OrdenPago::firstOrFail();
        $this->assertNull($orden->persona_id, 'el cliente nuevo no se crea antes de pagar');
        $this->assertSame(0, Persona::where('documento', '1090123456')->count());
        $this->assertSame('Carlos', $orden->datos_cliente['nombres']);
        $this->assertStringNotContainsString('carlos.nuevo', (string) DB::table('ordenes_pago')->value('datos_cliente'), 'los datos del cliente se guardan cifrados');
        $this->assertNotNull($orden->acepta_debito_at);
    }

    public function test_exige_llave_de_idempotencia_consentimientos_y_datos_del_cliente_nuevo(): void
    {
        $this->postJson('/api/checkout/ordenes', $this->cuerpo())->assertStatus(400)->assertJsonPath('code', 'idempotencia_requerida');

        $this->crearOrden(['acepta_debito_automatico' => false])->assertStatus(422)->assertJsonPath('code', 'consentimientos_requeridos');

        $this->crearOrden(['cliente' => ['nombres' => 'Carlos']])->assertStatus(422)->assertJsonPath('code', 'datos_cliente_requeridos');

        $this->crearOrden(['cliente' => ['nombres' => '<script>alert(1)</script>']])->assertStatus(422)->assertJsonPath('code', 'datos_invalidos');

        $this->assertSame(0, OrdenPago::count());
    }

    public function test_la_misma_llave_de_idempotencia_no_crea_dos_ordenes(): void
    {
        $llave = Str::random(32);

        $primera = $this->crearOrden([], $llave)->assertStatus(201)->json('data.orden');
        $segunda = $this->crearOrden([], $llave)->assertStatus(201)->json('data.orden');

        $this->assertSame($primera, $segunda);
        $this->assertSame(1, OrdenPago::count());

        // Otra compra para el mismo documento mientras hay un pago en curso.
        $this->crearOrden()->assertStatus(409)->assertJsonPath('code', 'pago_pendiente');
    }

    public function test_no_vende_a_un_documento_con_plan_activo_ni_planes_de_pago_unico_ocultos(): void
    {
        $persona = $this->crearPersona(['documento' => '1090123456']);
        PerPLanes::create([
            'persona_id' => $persona->id, 'plan_id' => $this->plan->id, 'sede_id' => $this->plan->sede_id,
            'fecha_inicio' => now()->toDateString(), 'fecha_fin' => now()->addDays(30)->toDateString(),
            'numero_clase' => 8, 'cantidad_plan' => 1, 'total_plan' => 1000, 'estado' => 1,
        ]);

        $this->crearOrden()->assertStatus(409)->assertJsonPath('code', 'plan_activo');

        $prepago = $this->crearPlan(['tipo_plan' => Plan::TIPO_PREPAGO, 'numero_clases' => 8, 'valor' => 119000]);
        $this->crearOrden(['plan_id' => $prepago->id, 'documento' => '777888999'])
            ->assertStatus(422)->assertJsonPath('code', 'plan_no_disponible');
    }

    public function test_alta_completa_tokeniza_cobra_el_mes_1_y_activa_el_debito(): void
    {
        config(['pagos.correo_admin' => 'admin@example.com']);
        $uuid = $this->crearOrden()->json('data.orden');
        $orden = OrdenPago::firstOrFail();

        // El pagador aún no termina en la pasarela.
        $this->getJson("/api/checkout/ordenes/{$uuid}")->assertOk()->assertJsonPath('data.estado', 'pendiente');
        $this->assertSame(0, Suscripcion::count());

        // Inscribe la tarjeta: llega el webhook firmado.
        $this->p2pEstadoSesion = 'APPROVED';
        $this->travel(10)->seconds();
        $this->postJson('/api/webhooks/placetopay', $this->p2pNotificacion($orden->request_id, 'APPROVED', $orden->referencia))
            ->assertOk()->assertJsonPath('success', true);

        $orden->refresh();
        $suscripcion = Suscripcion::firstOrFail();
        $persona = Persona::where('documento', '1090123456')->firstOrFail();
        $perPlan = PerPLanes::where('persona_id', $persona->id)->firstOrFail();
        $token = TokenPago::firstOrFail();

        $this->assertSame(OrdenPago::ESTADO_APROBADA, $orden->estado);
        $this->assertNull($orden->datos_cliente, 'los datos temporales se borran al crear la persona');
        $this->assertSame(Suscripcion::ESTADO_ACTIVA, $suscripcion->estado);
        $this->assertSame(1, $suscripcion->ciclo_actual);
        $this->assertSame(now()->addMonthNoOverflow()->toDateString(), $suscripcion->proximo_cobro->toDateString());
        $this->assertNotNull($suscripcion->permanencia_hasta);

        // Persona + usuario cliente creados solo tras el pago.
        $usuario = User::where('persona_id', $persona->id)->firstOrFail();
        $this->assertSame(User::ROL_CLIENTE, $usuario->rol);
        $this->assertSame('Cedula de ciudadanía', $persona->tipo_doc);

        // Periodo de servicio + factura + correo.
        $this->assertEquals(75000, $perPlan->total_plan);
        $this->assertEquals(1, $perPlan->estado);
        $this->assertSame('web', $perPlan->origen);
        $this->assertSame($suscripcion->id, (int) $perPlan->suscripcion_id);
        $this->assertSame(1, Factura::where('per_plan_id', $perPlan->id)->count());
        Mail::assertQueued(Notificaciones::class, function (Notificaciones $correo) {
            return $correo->hasTo('carlos.nuevo@example.com') && $correo->hasTo('admin@example.com');
        });

        // Cobro del mes 1 con el token y el valor promocional.
        $this->assertCount(1, $this->p2pCobros);
        $this->assertSame(75000, $this->p2pCobros[0]['total']);
        $this->assertSame($orden->referencia.'-C1', $this->p2pCobros[0]['reference']);

        // Token cifrado en BD y nunca en transacciones ni auditoría.
        $crudo = DB::table('tokens_pago')->value('token');
        $this->assertStringNotContainsString('tok_', $crudo);
        $this->assertSame($this->p2pCobros[0]['token'], $token->token);
        $volcado = json_encode(DB::table('transacciones_pago')->get()).json_encode(DB::table('pagos_auditoria')->get());
        $this->assertStringNotContainsString($token->token, $volcado);
        $this->assertStringNotContainsString('secreto-de-pruebas', $volcado);

        // Mes 2 programado con la tarifa promocional y seguro a los 15 días.
        $mes2 = SuscripcionCobro::where('concepto', 'mensualidad')->where('numero_ciclo', 2)->firstOrFail();
        $this->assertSame(75000, $mes2->monto);
        $this->assertSame('programado', $mes2->estado);
        $seguro = SuscripcionCobro::where('concepto', 'seguro')->firstOrFail();
        $this->assertSame(59000, $seguro->monto);
        $this->assertSame(now()->addDays(15)->toDateString(), $seguro->fecha_programada->toDateString());

        // La página de resultado muestra el resumen sin datos personales.
        $resultado = $this->getJson("/api/checkout/ordenes/{$uuid}")->assertOk();
        $resultado->assertJsonPath('data.estado', 'aprobada')
            ->assertJsonPath('data.monto_cobrado', 75000)
            ->assertJsonPath('data.pago.autorizacion', '999999')
            ->assertJsonPath('data.suscripcion.tarjeta', 'Visa terminada en 1111')
            ->assertJsonPath('data.suscripcion.valor_proximo_cobro', 75000)
            ->assertJsonPath('data.process_url', null);
        $this->assertStringNotContainsString('carlos.nuevo', $resultado->getContent());

        $this->assertTrue(PagoAuditoria::where('entidad_tipo', 'suscripcion')->where('evento', 'activada')->exists());
        $this->assertTrue(WebhookPasarela::where('firma_valida', 1)->where('procesado', 1)->exists());
    }

    public function test_webhook_y_pagina_de_resultado_repetidos_no_duplican_el_plan(): void
    {
        $uuid = $this->crearOrden()->json('data.orden');
        $orden = OrdenPago::firstOrFail();
        $this->p2pEstadoSesion = 'APPROVED';
        $notificacion = $this->p2pNotificacion($orden->request_id, 'APPROVED', $orden->referencia);

        $this->postJson('/api/webhooks/placetopay', $notificacion)->assertOk();
        $this->postJson('/api/webhooks/placetopay', $notificacion)->assertOk();
        $this->getJson("/api/checkout/ordenes/{$uuid}")->assertOk();
        $this->artisan('pagos:sonda')->assertExitCode(0);

        $this->assertSame(1, Suscripcion::count());
        $this->assertSame(1, PerPLanes::count());
        $this->assertSame(1, TokenPago::count());
        $this->assertCount(1, $this->p2pCobros, 'un solo cargo en la pasarela');
    }

    public function test_webhook_con_firma_invalida_o_estado_falso_no_aprueba_nada(): void
    {
        $this->crearOrden();
        $orden = OrdenPago::firstOrFail();

        // Firma incorrecta.
        $falsa = $this->p2pNotificacion($orden->request_id, 'APPROVED', $orden->referencia);
        $falsa['signature'] = 'sha256:'.hash('sha256', 'otra-cosa');
        $this->postJson('/api/webhooks/placetopay', $falsa)->assertStatus(401);

        // Firma válida que dice APPROVED, pero la pasarela (fuente de verdad) dice PENDING.
        $this->travel(10)->seconds();
        $this->postJson('/api/webhooks/placetopay', $this->p2pNotificacion($orden->request_id, 'APPROVED', $orden->referencia))->assertOk();

        $this->assertSame(OrdenPago::ESTADO_PENDIENTE, $orden->fresh()->estado);
        $this->assertSame(0, Suscripcion::count());
        $this->assertSame(1, WebhookPasarela::where('firma_valida', 0)->count());

        $this->postJson('/api/webhooks/placetopay', ['basura' => true])->assertStatus(401);
    }

    public function test_tarjeta_inscrita_pero_primer_cobro_rechazado_invalida_el_token_y_no_crea_cliente(): void
    {
        $uuid = $this->crearOrden()->json('data.orden');
        $this->p2pEstadoSesion = 'APPROVED';
        $this->p2pColaCobros = ['REJECTED'];

        $this->travel(10)->seconds();
        $this->getJson("/api/checkout/ordenes/{$uuid}")->assertOk()
            ->assertJsonPath('data.estado', 'rechazada')
            ->assertJsonPath('data.puede_reintentar', true)
            ->assertJsonPath('data.monto_cobrado', 0);

        // El cliente ve el motivo en palabras, no el código "51" que devuelve la pasarela.
        $mensaje = $this->getJson("/api/checkout/ordenes/{$uuid}")->json('data.mensaje');
        $this->assertSame('No pudimos realizar el primer cobro. Motivo: Fondos o cupo insuficiente en la tarjeta. No se hizo ningún cargo y los datos de la tarjeta fueron eliminados; puedes intentarlo de nuevo.', $mensaje);
        $cobro = TransaccionPago::where('operacion', 'collect')->firstOrFail();
        $this->assertSame('51', $cobro->razon, 'el código se conserva para administración');
        $this->assertSame('Fondos o cupo insuficiente en la tarjeta', $cobro->mensaje);

        $this->assertSame(0, Suscripcion::count());
        $this->assertSame(0, Persona::where('documento', '1090123456')->count());
        $this->assertSame(TokenPago::ESTADO_INVALIDADO, TokenPago::firstOrFail()->estado);
        $this->assertSame(1, $this->p2pInvalidaciones);
        $this->assertNull(OrdenPago::firstOrFail()->datos_cliente);

        // Puede volver a intentarlo de inmediato.
        $this->p2pEstadoSesion = 'PENDING';
        $this->crearOrden()->assertStatus(201);
    }

    public function test_sesion_cancelada_por_el_usuario_queda_rechazada(): void
    {
        $uuid = $this->crearOrden()->json('data.orden');
        $this->p2pEstadoSesion = 'REJECTED';

        $this->travel(10)->seconds();
        $this->getJson("/api/checkout/ordenes/{$uuid}")->assertOk()->assertJsonPath('data.estado', 'rechazada');
        $this->assertSame(0, TokenPago::count());
        $this->assertCount(0, $this->p2pCobros);
    }

    public function test_cobro_sin_respuesta_queda_en_proceso_y_la_sonda_lo_cierra_sin_cobrar_dos_veces(): void
    {
        $uuid = $this->crearOrden()->json('data.orden');
        $this->p2pEstadoSesion = 'APPROVED';
        $this->p2pCobroSinRespuesta = true;

        $this->travel(10)->seconds();
        $this->getJson("/api/checkout/ordenes/{$uuid}")->assertOk()->assertJsonPath('data.estado', 'procesando');
        $this->assertSame(TransaccionPago::ESTADO_ERROR, TransaccionPago::where('operacion', 'collect')->firstOrFail()->estado);
        $this->assertSame(0, Suscripcion::count());

        // Mientras tanto no se permite otra compra para ese documento.
        $this->crearOrden()->assertStatus(409)->assertJsonPath('code', 'pago_pendiente');

        $this->p2pCobroSinRespuesta = false;
        $this->travel(5)->minutes();
        $this->artisan('pagos:sonda')->assertExitCode(0);

        $this->assertSame(OrdenPago::ESTADO_APROBADA, OrdenPago::firstOrFail()->estado);
        $this->assertSame(1, Suscripcion::count());
        $this->assertCount(1, $this->p2pCobros);
        $this->assertSame(1, TransaccionPago::where('operacion', 'collect')->count(), 'misma referencia, misma transacción');
    }

    public function test_si_el_plan_se_edita_con_la_orden_abierta_el_debito_conserva_lo_que_el_cliente_compro(): void
    {
        // El cliente llega a la pasarela con: 2 meses a 75.000, luego 119.900; permanencia 6; seguro 59.000 a los 15 días.
        $uuid = $this->crearOrden()->json('data.orden');

        // Mientras paga, administración edita el plan: sin promoción, otro precio, otra permanencia, otro seguro, duración fija.
        $this->plan->tarifas()->delete();
        $this->plan->update([
            'valor' => 119000, 'permanencia_meses' => 0, 'duracion_meses' => 3,
            'seguro_valor' => 80000, 'seguro_dias_cobro' => 3, 'preaviso_cancelacion_dias' => 5, 'multa_cancelacion_valor' => 40000,
        ]);

        $this->p2pEstadoSesion = 'APPROVED';
        $this->travel(10)->seconds();
        $this->getJson("/api/checkout/ordenes/{$uuid}")->assertOk()
            ->assertJsonPath('data.estado', 'aprobada')
            ->assertJsonPath('data.monto_cobrado', 75000)
            ->assertJsonPath('data.suscripcion.valor_proximo_cobro', 75000)
            ->assertJsonPath('data.seguro.valor', 59000);

        $suscripcion = Suscripcion::firstOrFail();
        $servicio = app(\App\Services\Pagos\SuscripcionService::class);

        // Precios pactados: mes 1 y 2 a 75.000, mes 3 en adelante 119.900 (no los 119.000 nuevos).
        $this->assertSame(75000, $this->p2pCobros[0]['total']);
        $this->assertSame(75000, SuscripcionCobro::where('concepto', 'mensualidad')->where('numero_ciclo', 2)->value('monto'));
        $this->assertSame(75000, $servicio->valorMes($suscripcion, 2));
        $this->assertSame(119900, $servicio->valorMes($suscripcion, 3));
        $this->assertSame(119900, $servicio->valorMes($suscripcion, 12));

        // Resto de condiciones pactadas.
        $this->assertNull($suscripcion->duracion_meses, 'compró un plan sin fecha de terminación');
        $this->assertSame(now()->addMonthsNoOverflow(6)->toDateString(), $suscripcion->permanencia_hasta->toDateString());
        $this->assertSame(30, $suscripcion->preaviso_cancelacion_dias);
        $this->assertSame(0, $suscripcion->multa_cancelacion_valor);
        $this->assertSame(59000, $suscripcion->seguro_valor);

        $seguro = SuscripcionCobro::where('concepto', 'seguro')->firstOrFail();
        $this->assertSame(59000, $seguro->monto);
        $this->assertSame(now()->addDays(15)->toDateString(), $seguro->fecha_programada->toDateString());

        // Quien compre DESPUÉS de la edición sí recibe las condiciones nuevas.
        $this->p2pEstadoSesion = 'PENDING';
        $this->crearOrden(['documento' => '1090777666'])->assertStatus(201)->assertJsonPath('data.monto_total', 119000);
        $nueva = OrdenPago::where('documento', '1090777666')->firstOrFail();
        $this->assertSame([], $nueva->condicion('tarifas')['tramos']);
        $this->assertSame(119000, $nueva->condicion('tarifas')['valor_base']);
        $this->assertSame(3, $nueva->condicion('duracion_meses'));
        $this->assertSame(80000, $nueva->condicion('seguro_valor'));
    }

    public function test_los_endpoints_de_checkout_exigen_token(): void
    {
        $this->app['auth']->forgetGuards();

        $this->postJson('/api/checkout/cliente', ['documento' => '1098111222'])->assertStatus(401);
        $this->getJson('/api/checkout/ordenes/'.Str::uuid())->assertStatus(401);
    }
}
