<?php

namespace Tests\Feature\Pagos;

use App\Services\Pagos\PlacetoPay\PlacetoPayClient;
use App\Services\Pagos\PlacetoPay\PlacetoPayException;
use App\Services\Pagos\Redactor;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PlacetoPayClientTest extends TestCase
{
    private function cliente(array $config = []): PlacetoPayClient
    {
        return new PlacetoPayClient(array_merge(config('placetopay'), $config));
    }

    private function datosSesion(): array
    {
        return [
            'referencia' => 'VFO1-ABCD',
            'descripcion' => 'Plan de prueba',
            'total' => 129900,
            'pagador' => [
                'documento' => '1000000001', 'tipo_documento' => 'CC', 'nombres' => 'Ana',
                'apellidos' => 'Pruebas', 'correo' => 'ana@example.com', 'telefono' => '300 111 2233',
            ],
            'return_url' => 'https://front.test.invalid/planes/resultado/x',
            'ip' => '190.0.0.1',
            'user_agent' => 'PHPUnit',
        ];
    }

    public function test_firma_la_peticion_con_trankey_sha256(): void
    {
        Http::fake(['*' => Http::response([
            'status' => ['status' => 'OK', 'reason' => 'PC', 'message' => 'ok', 'date' => '2026-12-09T10:00:00-05:00'],
            'requestId' => 99,
            'processUrl' => 'https://checkout.test.invalid/session/99/abc',
        ])]);

        $respuesta = $this->cliente()->crearSesionPago($this->datosSesion());

        $this->assertTrue($respuesta->esOk());
        $this->assertSame(99, $respuesta->requestId());

        Http::assertSent(function (Request $peticion) {
            $cuerpo = $peticion->data();
            $auth = $cuerpo['auth'];
            $esperado = base64_encode(hash('sha256', base64_decode($auth['nonce']).$auth['seed'].'secreto-de-pruebas', true));

            return $peticion->url() === 'https://checkout.test.invalid/api/session'
                && $auth['login'] === 'login-de-pruebas'
                && hash_equals($esperado, $auth['tranKey'])
                && $cuerpo['payment']['amount'] === ['currency' => 'COP', 'total' => 129900]
                && $cuerpo['payment']['reference'] === 'VFO1-ABCD'
                && $cuerpo['buyer']['mobile'] === '+573001112233'
                && ! isset($cuerpo['subscription']);
        });
    }

    public function test_sesion_de_tokenizacion_no_envia_pago(): void
    {
        Http::fake(['*' => Http::response([
            'status' => ['status' => 'OK', 'reason' => 'PC', 'message' => 'ok', 'date' => 'x'],
            'requestId' => 5, 'processUrl' => 'https://checkout.test.invalid/session/5/abc',
        ])]);

        $this->cliente()->crearSesionSuscripcion($this->datosSesion());

        Http::assertSent(function (Request $peticion) {
            $cuerpo = $peticion->data();

            return isset($cuerpo['subscription']['reference']) && ! isset($cuerpo['payment']);
        });
    }

    public function test_error_de_red_o_credenciales_lanza_excepcion_y_no_se_toma_como_rechazo(): void
    {
        Http::fake(['*' => Http::response(['status' => ['status' => 'FAILED', 'reason' => '102', 'message' => 'Autenticación fallida']], 401)]);

        try {
            $this->cliente()->consultarSesion(1);
            $this->fail('Debió lanzar PlacetoPayException');
        } catch (PlacetoPayException $e) {
            $this->assertTrue($e->esDeAutenticacion());
            $this->assertSame('102', $e->razon);
        }

        Http::fake(['*' => Http::response('<html>502</html>', 502)]);
        $this->expectException(PlacetoPayException::class);
        $this->cliente()->cobrarConToken(['token' => 't', 'referencia' => 'R', 'total' => 1000, 'pagador' => []]);
    }

    public function test_valida_la_firma_del_webhook(): void
    {
        $cliente = $this->cliente(['aceptar_firma_sha1' => true]);
        $base = '1234'.'APPROVED'.'2026-12-09T12:00:00-05:00'.'secreto-de-pruebas';
        $notificacion = [
            'status' => ['status' => 'APPROVED', 'reason' => '00', 'message' => 'ok', 'date' => '2026-12-09T12:00:00-05:00'],
            'requestId' => 1234,
            'reference' => 'VFO1-ABCD',
        ];

        $this->assertTrue($cliente->firmaValida($notificacion + ['signature' => 'sha256:'.hash('sha256', $base)]));
        $this->assertTrue($cliente->firmaValida($notificacion + ['signature' => sha1($base)]));
        $this->assertFalse($cliente->firmaValida($notificacion + ['signature' => 'sha256:'.hash('sha256', $base.'x')]));
        $this->assertFalse($cliente->firmaValida($notificacion));
        $this->assertFalse($cliente->firmaValida(['signature' => ['a'], 'requestId' => [1], 'status' => 'x']));

        // Estado alterado por un tercero: la firma deja de coincidir.
        $alterada = $notificacion;
        $alterada['status']['status'] = 'REJECTED';
        $this->assertFalse($cliente->firmaValida($alterada + ['signature' => 'sha256:'.hash('sha256', $base)]));

        // Con SHA-1 deshabilitado solo se acepta SHA-256.
        $estricto = $this->cliente(['aceptar_firma_sha1' => false]);
        $this->assertFalse($estricto->firmaValida($notificacion + ['signature' => sha1($base)]));
    }

    public function test_solo_permite_redirigir_a_hosts_de_la_pasarela(): void
    {
        $cliente = $this->cliente();

        $this->assertTrue($cliente->processUrlPermitida('https://checkout.test.invalid/session/1/abc'));
        $this->assertFalse($cliente->processUrlPermitida('http://checkout.test.invalid/session/1/abc'));
        $this->assertFalse($cliente->processUrlPermitida('https://checkout.test.invalid.evil.com/session/1'));
        $this->assertFalse($cliente->processUrlPermitida('javascript:alert(1)'));
        $this->assertFalse($cliente->processUrlPermitida(null));
    }

    public function test_extrae_el_token_y_lo_redacta_al_guardar(): void
    {
        Http::fake(['*' => Http::response([
            'requestId' => 7,
            'status' => ['status' => 'APPROVED', 'reason' => '00', 'message' => 'ok', 'date' => 'x'],
            'payment' => null,
            'subscription' => [
                'status' => ['status' => 'OK', 'reason' => '00', 'message' => 'ok', 'date' => 'x'],
                'type' => 'token',
                'instrument' => [
                    ['keyword' => 'token', 'value' => 'tok_secreto_123', 'displayOn' => 'none'],
                    ['keyword' => 'subtoken', 'value' => '8740257204881111', 'displayOn' => 'none'],
                    ['keyword' => 'franchise', 'value' => 'visa', 'displayOn' => 'none'],
                    ['keyword' => 'franchiseName', 'value' => 'Visa', 'displayOn' => 'none'],
                    ['keyword' => 'lastDigits', 'value' => '****1111', 'displayOn' => 'none'],
                    ['keyword' => 'validUntil', 'value' => '2029-12-31', 'displayOn' => 'none'],
                ],
            ],
        ])]);

        $respuesta = $this->cliente()->consultarSesion(7);
        $instrumento = $respuesta->instrumento();

        $this->assertTrue($respuesta->estaAprobada());
        $this->assertSame('tok_secreto_123', $instrumento['token']);
        $this->assertSame('1111', $instrumento['ultimos_digitos']);
        $this->assertSame('2029-12-31', $instrumento['valido_hasta']);

        $guardado = json_encode($respuesta->paraGuardar());
        $this->assertStringNotContainsString('tok_secreto_123', $guardado);
        $this->assertStringNotContainsString('8740257204881111', $guardado);
    }

    public function test_redactor_elimina_credenciales_y_tokens(): void
    {
        $limpio = Redactor::limpiar([
            'auth' => ['login' => 'x', 'tranKey' => 'y'],
            'instrument' => ['token' => ['token' => 'tok_secreto', 'subtoken' => '123']],
            'payment' => ['reference' => 'R1'],
        ]);

        $this->assertArrayNotHasKey('auth', $limpio);
        $this->assertSame('***', $limpio['instrument']['token']['token']);
        $this->assertSame('***', $limpio['instrument']['token']['subtoken']);
        $this->assertSame('R1', $limpio['payment']['reference']);

        $this->assertSame('******4567', Redactor::enmascararTelefono('3001234567'));
        $this->assertSame('an*******@gmail.com', Redactor::enmascararCorreo('ana.perez@gmail.com'));
        $this->assertSame('Ana M. P.', Redactor::enmascararNombre('Ana María', 'Pérez'));
    }
}
