<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Al panel (rutas web) solo se entra con sesión iniciada en el formulario.
 *
 * La landing pública usa un usuario de servicio cuya contraseña viaja dentro
 * de su JavaScript: cualquiera puede obtener un token de `/api/login`. Las
 * rutas web están bajo `auth:sanctum`, que también acepta ese token como
 * `Authorization: Bearer`. Aquí se cierran las dos puertas:
 *
 *  1. una petición con token de API nunca llega al panel, sea de quien sea;
 *  2. el usuario de servicio no puede usar el panel ni con una sesión que ya
 *     tuviera abierta (el formulario de login también lo rechaza).
 */
class SoloSesionEnPanel
{
    public function handle(Request $request, Closure $next)
    {
        if ($request->bearerToken() !== null) {
            abort(403, 'El panel no admite tokens de la API: inicia sesión.');
        }

        $usuario = Auth::guard('web')->user();

        if ($usuario && $usuario->rol === User::ROL_SERVICIO) {
            Auth::guard('web')->logout();

            if ($request->hasSession()) {
                $request->session()->invalidate();
                $request->session()->regenerateToken();
            }

            abort(403, 'Este usuario es de uso exclusivo de la página web y no tiene acceso al panel.');
        }

        return $next($request);
    }
}
