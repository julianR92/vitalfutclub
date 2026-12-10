<?php

namespace App\Services\Pagos;

/**
 * Quita secretos de las peticiones y respuestas de la pasarela antes de
 * guardarlas en base de datos o en logs: credenciales (auth) y tokens de
 * tarjeta nunca deben quedar en claro fuera de tokens_pago (cifrado).
 */
class Redactor
{
    const MASCARA = '***';

    /** Claves cuyo contenido completo se elimina. */
    const CLAVES_ELIMINADAS = ['auth'];

    /** Claves cuyo valor se enmascara. */
    const CLAVES_SENSIBLES = ['token', 'subtoken', 'trankey', 'secretkey', 'signature', 'cvv', 'otp'];

    public static function limpiar($datos)
    {
        if (! is_array($datos)) {
            return $datos;
        }

        // Lista keyword/value de la pasarela: {keyword: "token", value: "..."}
        if (isset($datos['keyword']) && array_key_exists('value', $datos)
            && in_array(strtolower((string) $datos['keyword']), self::CLAVES_SENSIBLES, true)) {
            $datos['value'] = self::MASCARA;

            return $datos;
        }

        $limpio = [];

        foreach ($datos as $clave => $valor) {
            $claveMin = is_string($clave) ? strtolower($clave) : $clave;

            if (in_array($claveMin, self::CLAVES_ELIMINADAS, true)) {
                continue;
            }

            if (in_array($claveMin, self::CLAVES_SENSIBLES, true) && ! is_array($valor)) {
                $limpio[$clave] = self::MASCARA;
                continue;
            }

            $limpio[$clave] = is_array($valor) ? self::limpiar($valor) : $valor;
        }

        return $limpio;
    }

    /** "3001234567" => "******4567" */
    public static function enmascararTelefono(?string $telefono): ?string
    {
        if ($telefono === null || $telefono === '') {
            return null;
        }

        $digitos = preg_replace('/\D+/', '', $telefono);
        $visibles = substr($digitos, -4);

        return str_repeat('*', max(0, strlen($digitos) - 4)).$visibles;
    }

    /** "ana.perez@gmail.com" => "an*******@gmail.com" */
    public static function enmascararCorreo(?string $correo): ?string
    {
        if ($correo === null || strpos($correo, '@') === false) {
            return null;
        }

        [$usuario, $dominio] = explode('@', $correo, 2);
        $visibles = substr($usuario, 0, min(2, max(1, strlen($usuario) - 1)));

        return $visibles.str_repeat('*', max(1, strlen($usuario) - strlen($visibles))).'@'.$dominio;
    }

    /** "Ana María Pérez" => "Ana M. P." */
    public static function enmascararNombre(?string $nombres, ?string $apellidos): string
    {
        $partes = preg_split('/\s+/', trim((string) $nombres.' '.(string) $apellidos), -1, PREG_SPLIT_NO_EMPTY);

        if (empty($partes)) {
            return '';
        }

        $primero = array_shift($partes);
        $iniciales = array_map(function ($parte) {
            return mb_strtoupper(mb_substr($parte, 0, 1)).'.';
        }, $partes);

        return trim($primero.' '.implode(' ', $iniciales));
    }
}
