<?php

namespace Tests\Feature\Pagos;

use App\Models\Plan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreaDatosVitalfut;
use Tests\TestCase;

class ApiPlanesLandingTest extends TestCase
{
    use RefreshDatabase;
    use CreaDatosVitalfut;

    protected function setUp(): void
    {
        parent::setUp();
        Sanctum::actingAs($this->crearUsuario(User::ROL_CLIENTE));
    }

    public function test_planes_por_ciudad_solo_muestra_debito_automatico_activo_con_sus_condiciones(): void
    {
        $sede = $this->crearSede();
        $base = ['sede_id' => $sede->id];

        $debito = $this->crearPlan($base + [
            'nombre_plan' => 'Vitalfutbolero', 'valor' => 149000, 'permanencia_meses' => 6,
            'seguro_modo' => 'opcional', 'seguro_valor' => 59000, 'seguro_dias_cobro' => 15, 'acceso_todas_sedes' => 1,
        ], [
            ['mes_desde' => 1, 'mes_hasta' => 2, 'valor' => 75000],
            ['mes_desde' => 3, 'mes_hasta' => null, 'valor' => 119900],
        ]);
        $this->crearPlan($base + ['nombre_plan' => 'Mensualidad Mínima', 'tipo_plan' => Plan::TIPO_PREPAGO, 'numero_clases' => 8]);
        $this->crearPlan($base + ['nombre_plan' => 'Débito inactivo', 'status' => 0]);
        $this->crearPlan($base + ['nombre_plan' => 'Débito oculto', 'visible_web' => 0]);

        $respuesta = $this->getJson("/api/ciudades/{$sede->ciudad_id}/planes")->assertOk();

        $respuesta->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $debito->id)
            ->assertJsonPath('data.0.tipo_plan', 'suscripcion')
            ->assertJsonPath('data.0.comprable_en_linea', true)
            ->assertJsonPath('data.0.valor', 149000)
            // El precio mostrado es la mensualidad real, no "valor menos descuento".
            ->assertJsonPath('data.0.precio_final', 119900)
            ->assertJsonPath('data.0.tiene_descuento', true)
            ->assertJsonPath('data.0.ahorro', 29100)
            ->assertJsonPath('data.0.descuento', '19.53')
            ->assertJsonPath('data.0.cobro_hoy', 75000)
            ->assertJsonPath('data.0.valor_recurrente', 119900)
            ->assertJsonPath('data.0.tarifas.0.mes_hasta', 2)
            ->assertJsonPath('data.0.tarifas.1.mes_hasta', null)
            ->assertJsonPath('data.0.duracion_meses', null)
            ->assertJsonPath('data.0.permanencia_meses', 6)
            ->assertJsonPath('data.0.acceso_todas_sedes', true)
            ->assertJsonPath('data.0.clases_ilimitadas', true)
            ->assertJsonPath('data.0.seguro.modo', 'opcional')
            ->assertJsonPath('data.0.seguro.valor', 59000)
            ->assertJsonPath('data.0.seguro.dias_cobro', 15);

        // Al habilitar los pagos únicos aparecen también en la web.
        config(['pagos.tipos_web' => ['suscripcion', 'prepago']]);
        $this->getJson("/api/ciudades/{$sede->ciudad_id}/planes")->assertOk()->assertJsonCount(2, 'data');
    }

    public function test_el_endpoint_antiguo_de_cliente_ya_no_entrega_datos_de_contacto_completos(): void
    {
        $persona = $this->crearPersona([
            'documento' => '1098111333', 'correo' => 'pedro.gomez@gmail.com',
            'telefono' => '3157654321', 'direccion' => 'Carrera 9 # 1-2', 'fecha_nacimiento' => '1990-07-07',
        ]);
        $this->crearUsuario(User::ROL_CLIENTE, $persona);

        $respuesta = $this->getJson('/api/cliente/1098111333')->assertOk();
        $texto = $respuesta->getContent();

        $this->assertStringNotContainsString('pedro.gomez', $texto);
        $this->assertStringNotContainsString('3157654321', $texto);
        $this->assertStringNotContainsString('Carrera 9', $texto);
        $this->assertStringNotContainsString('1990-07-07', $texto);
        $respuesta->assertJsonPath('data.telefono', '******4321');
        $this->assertArrayNotHasKey('id', $respuesta->json('data'));
    }
}
