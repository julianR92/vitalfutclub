<?php

namespace App\Services\Pagos;

/**
 * Nombre de la franquicia para mostrar al cliente y al admin.
 *
 * La pasarela nombra la misma tarjeta de dos maneras: "Master" en el pago
 * (paymentMethodName) y "Mastercard" en la tarjeta inscrita (franchiseName).
 * Aquí se unifica por el código, que sí es estable ("master", "visa"…).
 * Solo cambia lo que se muestra: en la base queda lo que envió la pasarela.
 */
class Franquicias
{
    const NOMBRES = [
        'master' => 'Mastercard',
        'mastercard' => 'Mastercard',
        'visa' => 'Visa',
        'visa_electron' => 'Visa Electron',
        'amex' => 'American Express',
        'diners' => 'Diners Club',
    ];

    /**
     * @param  string|null  $codigo  código de la pasarela (paymentMethod / franchise)
     * @param  string|null  $nombrePasarela  nombre que envió la pasarela; se usa si el código no es conocido
     */
    public static function nombre(?string $codigo, ?string $nombrePasarela = null): ?string
    {
        foreach ([$codigo, $nombrePasarela] as $valor) {
            $clave = strtolower(trim((string) $valor));

            if (isset(self::NOMBRES[$clave])) {
                return self::NOMBRES[$clave];
            }
        }

        $nombre = trim((string) $nombrePasarela) ?: trim((string) $codigo);

        return $nombre === '' ? null : $nombre;
    }
}
