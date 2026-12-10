<?php

namespace Tests\Concerns;

use App\Models\Ciudad;
use App\Models\PasarelaPago;
use App\Models\Persona;
use App\Models\Plan;
use App\Models\Sede;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Fábricas mínimas para los tests del dominio (las factories de Jetstream no
 * conocen personas, sedes ni planes).
 */
trait CreaDatosVitalfut
{
    protected function crearPersona(array $atributos = []): Persona
    {
        return Persona::create(array_merge([
            'tipo_doc' => 'CC',
            'documento' => (string) random_int(10000000, 1999999999),
            'nombres' => 'Ana',
            'apellidos' => 'Pruebas',
            'fecha_nacimiento' => '1995-05-20',
            'direccion' => 'Calle 1 # 2-3',
            'telefono' => '3001234567',
            'correo' => Str::lower(Str::random(10)).'@example.com',
        ], $atributos));
    }

    protected function crearUsuario(string $rol = User::ROL_ADMIN, ?Persona $persona = null): User
    {
        $persona = $persona ?: $this->crearPersona();

        $usuario = new User();
        $usuario->forceFill([
            'persona_id' => $persona->id,
            'name' => 'Usuario '.$rol,
            'email' => $persona->correo,
            'email_verified_at' => now(),
            'password' => Hash::make('secreto-de-pruebas'),
            'estado' => 1,
            'rol' => $rol,
        ])->save();

        return $usuario;
    }

    protected function crearSede(): Sede
    {
        $ciudad = Ciudad::create([
            'nombre' => 'Ciudad '.Str::random(5),
            'codigo' => Str::upper(Str::random(6)),
            'estado' => 1,
        ]);

        return Sede::create([
            'ciudad_id' => $ciudad->id,
            'nombre_sede' => 'Sede '.Str::random(5),
            'direccion' => 'Carrera 10 # 20-30',
            'telefono' => '6070000000',
            'persona_cargo' => 'Profe Pruebas',
        ]);
    }

    protected function crearPlan(array $atributos = [], array $tarifas = []): Plan
    {
        $sede = isset($atributos['sede_id']) ? Sede::findOrFail($atributos['sede_id']) : $this->crearSede();

        $plan = Plan::create(array_merge([
            'nombre_plan' => 'Plan '.Str::random(5),
            'numero_clases' => 999,
            'numero_dias' => 30,
            'valor' => 149900,
            'sede_id' => $sede->id,
            'ciudad_id' => $sede->ciudad_id,
            'descripcion_corta' => 'Plan de pruebas',
            'visible_web' => 1,
            'orden' => 1,
            'descuento' => 0,
            'tipo_plan' => Plan::TIPO_SUSCRIPCION,
            'status' => 1,
        ], $atributos));

        foreach ($tarifas as $tramo) {
            $plan->tarifas()->create($tramo);
        }

        return $plan->fresh('tarifas');
    }

    protected function pasarelaPlacetoPay(): PasarelaPago
    {
        return PasarelaPago::firstOrCreate(
            ['codigo' => config('placetopay.codigo')],
            ['nombre' => 'PlacetoPay', 'activo' => 1]
        );
    }
}
