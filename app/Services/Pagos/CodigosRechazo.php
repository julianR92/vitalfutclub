<?php

namespace App\Services\Pagos;

/**
 * Traduce el código de rechazo que devuelve la pasarela (códigos de respuesta
 * de la red de tarjetas, ISO 8583) a un mensaje que entiende el cliente.
 *
 * La pasarela suele devolver solo el código ("51") sin texto. El código se
 * conserva en transacciones_pago.razon para administración; aquí solo se
 * decide el texto de transacciones_pago.mensaje.
 *
 * Los mensajes van sin punto final para poder usarlos dentro de una frase.
 * Los rechazos por fraude, tarjeta perdida o robada se muestran con un texto
 * genérico: ese detalle no se le dice a quien está pagando.
 */
class CodigosRechazo
{
    const GENERICO_BANCO = 'El banco no autorizó el cobro. Comunícate con tu banco';

    const MENSAJES = [
        '01' => 'El banco pide que te comuniques con ellos para autorizar el cobro',
        '02' => 'El banco pide que te comuniques con ellos para autorizar el cobro',
        '03' => 'No fue posible procesar el cobro. Intenta de nuevo o contáctanos',
        '04' => self::GENERICO_BANCO,
        '05' => 'El banco no autorizó el cobro',
        '07' => self::GENERICO_BANCO,
        '12' => 'El banco no permite este tipo de transacción con la tarjeta',
        '13' => 'El valor del cobro no es válido para la tarjeta',
        '14' => 'El número de la tarjeta no es válido',
        '15' => 'No se reconoció el banco emisor de la tarjeta',
        '19' => 'El banco no respondió. Intenta de nuevo más tarde',
        '30' => 'No fue posible procesar el cobro. Intenta de nuevo o contáctanos',
        '33' => 'La tarjeta está vencida',
        '34' => self::GENERICO_BANCO,
        '36' => 'La tarjeta tiene una restricción del banco',
        '41' => self::GENERICO_BANCO,
        '43' => self::GENERICO_BANCO,
        '51' => 'Fondos o cupo insuficiente en la tarjeta',
        '54' => 'La tarjeta está vencida',
        '55' => 'Clave incorrecta',
        '57' => 'La tarjeta no está habilitada para compras por internet o cobros automáticos',
        '58' => 'El comercio no está habilitado para este tipo de transacción',
        '59' => self::GENERICO_BANCO,
        '61' => 'El cobro supera el límite de la tarjeta',
        '62' => 'La tarjeta tiene una restricción del banco',
        '65' => 'La tarjeta superó el número de transacciones permitidas',
        '75' => 'La tarjeta está bloqueada por intentos de clave',
        '78' => 'La tarjeta no está activa o está bloqueada',
        '82' => 'El código de seguridad de la tarjeta no es válido',
        '91' => 'El banco no respondió. Intenta de nuevo más tarde',
        '92' => 'El banco no respondió. Intenta de nuevo más tarde',
        '93' => self::GENERICO_BANCO,
        '94' => 'El banco detectó una transacción duplicada',
        '96' => 'El banco no respondió. Intenta de nuevo más tarde',
        'N7' => 'El código de seguridad de la tarjeta no es válido',
    ];

    /**
     * Mensaje para mostrar ante un rechazo.
     *
     * @param  string|null  $razon    código devuelto por la pasarela
     * @param  string|null  $mensaje  texto devuelto por la pasarela (a veces repite el código)
     */
    public static function describir(?string $razon, ?string $mensaje = null): string
    {
        $codigo = strtoupper(trim((string) $razon));

        if ($codigo !== '' && isset(self::MENSAJES[$codigo])) {
            return self::MENSAJES[$codigo];
        }

        // Código desconocido: si la pasarela dio un texto que explica algo, se usa.
        $texto = rtrim(trim((string) $mensaje), '.');

        if (self::esDescriptivo($texto, $codigo)) {
            return $texto;
        }

        return $codigo !== ''
            ? 'El banco no autorizó el cobro (código '.$codigo.')'
            : 'El banco no autorizó el cobro';
    }

    /** true si el texto de la pasarela dice algo más que el propio código. */
    private static function esDescriptivo(string $texto, string $codigo): bool
    {
        return mb_strlen($texto) >= 6
            && strtoupper($texto) !== $codigo
            && preg_match('/\pL{3,}/u', $texto) === 1;
    }
}
