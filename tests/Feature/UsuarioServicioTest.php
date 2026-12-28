<?php

namespace Tests\Feature;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\Concerns\CreaDatosVitalfut;
use Tests\TestCase;

/**
 * El usuario de servicio de la landing tiene la contraseña dentro del
 * JavaScript público: debe servir para la API y para nada más. Y ningún
 * token de la API, de quien sea, debe abrir el panel.
 */
class UsuarioServicioTest extends TestCase
{
    use RefreshDatabase;
    use CreaDatosVitalfut;

    const RUTAS_PANEL = ['/', '/persona/index', '/suscripciones', '/index/user', '/pagos-web', '/persona/historico'];

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function loginApi(User $usuario, string $clave = 'secreto-de-pruebas')
    {
        $respuesta = $this->postJson('/api/login', ['email' => $usuario->email, 'password' => base64_encode($clave)]);
        // En los tests la sesión (en memoria) y los guards sobreviven entre peticiones: el
        // login dejaría autenticadas las siguientes sin necesidad del token. Se limpian.
        $this->app['session.store']->flush();
        $this->app['auth']->forgetGuards();

        return $respuesta;
    }

    public function test_el_usuario_de_servicio_no_inicia_sesion_en_el_panel(): void
    {
        $servicio = $this->crearUsuario(User::ROL_SERVICIO);

        $this->post('/login', ['email' => $servicio->email, 'password' => 'secreto-de-pruebas'])
            ->assertSessionHasErrors('email');
        $this->assertGuest('web');

        // Un administrador sí entra.
        $admin = $this->crearUsuario(User::ROL_ADMIN);
        $this->post('/login', ['email' => $admin->email, 'password' => 'secreto-de-pruebas'])->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($admin, 'web');
    }

    public function test_una_sesion_del_usuario_de_servicio_no_abre_ninguna_pagina_del_panel(): void
    {
        $servicio = $this->crearUsuario(User::ROL_SERVICIO);

        foreach (self::RUTAS_PANEL as $ruta) {
            // Sesión que ya existiera (p. ej. abierta cuando el usuario aún era admin).
            $this->actingAs($servicio, 'web');
            $this->get($ruta)->assertStatus(403);
            $this->assertGuest('web');
        }
    }

    public function test_un_token_de_la_api_no_sirve_en_el_panel_ni_siquiera_el_de_un_admin(): void
    {
        $servicio = $this->crearUsuario(User::ROL_SERVICIO);
        $admin = $this->crearUsuario(User::ROL_ADMIN);

        foreach ([$servicio, $admin] as $usuario) {
            $token = $this->loginApi($usuario)->assertOk()->json('token');

            foreach (self::RUTAS_PANEL as $ruta) {
                $this->withToken($token)->get($ruta)->assertStatus(403);
                $this->app['auth']->forgetGuards();
            }

            $this->withToken($token)->post('/suscripciones/1/cancelar', ['modo' => 'inmediata', 'observacion' => 'intento con token'])->assertStatus(403);
            $this->app['auth']->forgetGuards();
        }

        // Con sesión, el admin usa el panel con normalidad.
        $this->flushHeaders();
        $this->actingAs($admin, 'web');
        $this->get('/suscripciones')->assertOk();
        $this->get('/')->assertOk();
    }

    public function test_el_token_del_usuario_de_servicio_sirve_para_la_api_de_la_landing(): void
    {
        $servicio = $this->crearUsuario(User::ROL_SERVICIO);
        $plan = $this->crearPlan();

        $respuesta = $this->loginApi($servicio)->assertOk()->assertJsonPath('user.rol', 'servicio');
        $token = $respuesta->json('token');

        $this->withToken($token)->getJson('/api/ciudades/'.$plan->ciudad_id.'/planes')->assertOk()->assertJsonPath('success', true);
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/comercio')->assertOk();
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->postJson('/api/checkout/cliente', ['documento' => '1090123456'])->assertOk();

        $this->assertSame(['landing'], PersonalAccessToken::firstOrFail()->abilities);
    }

    public function test_el_login_de_la_api_no_tumba_los_tokens_de_otros_visitantes_y_borra_los_vencidos(): void
    {
        config(['sanctum.expiration' => 720]);
        $servicio = $this->crearUsuario(User::ROL_SERVICIO);
        $plan = $this->crearPlan();
        $ruta = '/api/ciudades/'.$plan->ciudad_id.'/planes';

        Carbon::setTestNow(Carbon::create(2027, 1, 10, 8, 0, 0));
        $antiguo = $this->loginApi($servicio)->json('token');

        // Otro visitante entra 5 horas después: el primero sigue navegando.
        Carbon::setTestNow(Carbon::create(2027, 1, 10, 13, 0, 0));
        $segundo = $this->loginApi($servicio)->json('token');
        $this->assertSame(2, $servicio->tokens()->count());
        $this->withToken($antiguo)->getJson($ruta)->assertOk();
        $this->app['auth']->forgetGuards();

        // A las 12 horas el primer token vence (la landing pide otro sola al recibir el 401).
        Carbon::setTestNow(Carbon::create(2027, 1, 10, 20, 30, 0));
        $this->withToken($antiguo)->getJson($ruta)->assertStatus(401);
        $this->app['auth']->forgetGuards();
        $this->withToken($segundo)->getJson($ruta)->assertOk();
        $this->app['auth']->forgetGuards();

        // El siguiente login limpia el vencido y conserva el vigente.
        $this->loginApi($servicio)->assertOk();
        $this->assertSame(2, $servicio->tokens()->count());
        $this->withToken($segundo)->getJson($ruta)->assertOk();
    }

    public function test_el_login_de_la_api_rechaza_claves_erradas_y_usuarios_inactivos(): void
    {
        $servicio = $this->crearUsuario(User::ROL_SERVICIO);

        $this->loginApi($servicio, 'otra-clave')->assertStatus(401);
        $this->postJson('/api/login', [])->assertStatus(401);

        $servicio->forceFill(['estado' => 0])->save();
        $this->loginApi($servicio)->assertStatus(401);
        $this->assertSame(0, PersonalAccessToken::count());
    }
}
