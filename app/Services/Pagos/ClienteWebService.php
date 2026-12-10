<?php

namespace App\Services\Pagos;

use App\Models\OrdenPago;
use App\Models\Persona;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;

/**
 * Alta del cliente que compra por la web. La persona y su usuario se crean
 * únicamente cuando el pago ya fue aprobado.
 */
class ClienteWebService
{
    /**
     * Persona dueña de la orden; la crea (con su usuario "cliente") si el
     * documento todavía no existe. Debe llamarse dentro de una transacción.
     *
     * @return array [Persona $persona, bool $creada]
     */
    public function asegurarPersona(OrdenPago $orden): array
    {
        $persona = $orden->persona_id
            ? Persona::find($orden->persona_id)
            : Persona::where('documento', $orden->documento)->first();

        if ($persona) {
            return [$persona, false];
        }

        $datos = (array) $orden->datos_cliente;

        $persona = new Persona();
        $persona->tipo_doc = Pagador::etiquetaDocumento($orden->tipo_doc);
        $persona->documento = $orden->documento;
        $persona->nombres = mb_substr((string) ($datos['nombres'] ?? ''), 0, 25);
        $persona->apellidos = mb_substr((string) ($datos['apellidos'] ?? ''), 0, 25);
        $persona->fecha_nacimiento = $datos['fecha_nacimiento'] ?? null;
        $persona->direccion = mb_substr((string) ($datos['direccion'] ?? ''), 0, 150) ?: 'No registra';
        $persona->telefono = isset($datos['telefono']) ? mb_substr((string) $datos['telefono'], 0, 20) : null;
        $persona->correo = mb_substr((string) ($datos['correo'] ?? ''), 0, 150);
        $persona->save();

        $this->crearUsuario($persona);

        AuditoriaPagos::registrar('orden', $orden->id, 'persona_creada', null, null, ['persona_id' => $persona->id]);

        return [$persona, true];
    }

    /**
     * Usuario del panel con rol cliente y contraseña aleatoria (el cliente
     * la define con el enlace de restablecimiento que recibe por correo).
     */
    private function crearUsuario(Persona $persona): ?User
    {
        if ($persona->correo === '' || User::where('email', $persona->correo)->exists()) {
            // users.email es único: no se crea un segundo usuario con el
            // mismo correo; administración puede asignarlo desde el panel.
            Log::channel('pagos')->warning('Persona creada sin usuario: correo vacío o ya registrado', ['persona_id' => $persona->id]);

            return null;
        }

        $usuario = new User();
        $usuario->persona_id = $persona->id;
        $usuario->name = mb_substr((string) $persona->nombres, 0, 30);
        $usuario->email = $persona->correo;
        $usuario->password = Hash::make(Str::random(40));
        $usuario->estado = 1;
        $usuario->rol = User::ROL_CLIENTE;
        $usuario->save();

        return $usuario;
    }

    /** Envía el enlace para que el cliente nuevo defina su contraseña. */
    public function enviarAccesoPanel(Persona $persona): void
    {
        try {
            if ($persona->correo && User::where('email', $persona->correo)->where('persona_id', $persona->id)->exists()) {
                Password::broker()->sendResetLink(['email' => $persona->correo]);
            }
        } catch (\Throwable $e) {
            Log::channel('pagos')->error('No se pudo enviar el enlace de acceso al panel', [
                'persona_id' => $persona->id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
