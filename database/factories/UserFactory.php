<?php

namespace Database\Factories;

use App\Models\Persona;
use App\Models\Team;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Laravel\Jetstream\Features;

class UserFactory extends Factory
{
    /**
     * The name of the factory's corresponding model.
     *
     * @var string
     */
    protected $model = User::class;

    /**
     * Define the model's default state.
     *
     * @return array
     */
    public function definition()
    {
        return [
            // users.persona_id es obligatorio: cada usuario pertenece a una persona.
            'persona_id' => function () {
                return Persona::create([
                    'tipo_doc' => 'CC',
                    'documento' => (string) $this->faker->unique()->numberBetween(10000000, 1999999999),
                    'nombres' => 'Usuario',
                    'apellidos' => 'De Pruebas',
                    'direccion' => 'Calle 1 # 2-3',
                    'correo' => $this->faker->unique()->safeEmail(),
                ])->id;
            },
            'name' => mb_substr($this->faker->name(), 0, 30),
            'email' => $this->faker->unique()->safeEmail(),
            'estado' => 1,
            'rol' => User::ROL_ADMIN,
            'email_verified_at' => now(),
            'password' => '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', // password
            'remember_token' => Str::random(10),
        ];
    }

    /**
     * Indicate that the model's email address should be unverified.
     *
     * @return \Illuminate\Database\Eloquent\Factories\Factory
     */
    public function unverified()
    {
        return $this->state(function (array $attributes) {
            return [
                'email_verified_at' => null,
            ];
        });
    }

    /**
     * Indicate that the user should have a personal team.
     *
     * @return $this
     */
    public function withPersonalTeam()
    {
        if (! Features::hasTeamFeatures()) {
            return $this->state([]);
        }

        return $this->has(
            Team::factory()
                ->state(function (array $attributes, User $user) {
                    return ['name' => $user->name.'\'s Team', 'user_id' => $user->id, 'personal_team' => true];
                }),
            'ownedTeams'
        );
    }
}
