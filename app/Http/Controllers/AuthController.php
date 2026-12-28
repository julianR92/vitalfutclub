<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Auth;




class AuthController extends Controller
{
    /**
     * Login de la API. Lo usa la landing con su usuario de servicio (rol
     * "servicio"), cuya contraseña es pública: el token que entrega solo
     * sirve para la API (el panel rechaza cualquier token, ver
     * SoloSesionEnPanel) y vence a los `sanctum.expiration` minutos.
     */
    public function login(Request $request)
    {
        $email = $request->input('email');
        $passwordBase64 = $request->input('password');
        $password = base64_decode((string) $passwordBase64);

        // Se validan las credenciales sin iniciar sesión web: este login solo
        // entrega un token (Auth::attempt dejaría además una sesión del panel
        // abierta cuando la petición llega desde un dominio "stateful").
        $user = is_string($email) && $email !== ''
            ? User::where('email', $email)->where('estado', 1)->first()
            : null;

        if (!$user || !is_string($password) || !Hash::check($password, $user->password)) {
            return response()->json(['message' => 'Credenciales inválidas'], 401);
        }

        // Los tokens ya vencidos de este usuario se borran aquí. No se borran
        // los vigentes: todos los visitantes de la landing comparten el
        // usuario de servicio y cada uno tiene su propio token.
        $minutos = (int) config('sanctum.expiration');

        if ($minutos > 0) {
            $user->tokens()->where('created_at', '<', now()->subMinutes($minutos))->delete();
        }

        $habilidades = $user->rol === User::ROL_SERVICIO ? ['landing'] : ['*'];
        $token = $user->createToken('vital-token', $habilidades)->plainTextToken;

        return response()->json([
            'token' => $token,
            'user' => [
                'name' => $user->name,
                'email' => $user->email,
                'rol' => $user->rol,
            ],
        ]);
    }

    public function logout(Request $request)
    {
        $request->user()->currentAccessToken()->delete();
        return response()->json(['message' => 'Sesión cerrada']);
    }
}
