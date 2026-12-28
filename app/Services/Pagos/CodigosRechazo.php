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

        // Salvo que hable de robo, pérdida, fraude o retención de la tarjeta:
        // ese detalle no se le muestra a quien está pagando.
        if (preg_match(self::PATRON_RESERVADO, $texto) === 1) {
            return self::GENERICO_BANCO;
        }

        if (self::esDescriptivo($texto, $codigo)) {
            return $texto;
        }

        return $codigo !== ''
            ? 'El banco no autorizó el cobro (código '.$codigo.')'
            : 'El banco no autorizó el cobro';
    }

    /**
     * Códigos que se tratan como NO recuperables cuando la configuración no
     * trae una lista (pagos.rechazos_no_recuperables). Es una aproximación
     * por el significado ISO 8583 de cada código; la tabla oficial la define
     * la pasarela.
     */
    const NO_RECUPERABLES = ['04', '07', '14', '15', '33', '34', '36', '41', '43', '54', '59', '62', '78'];

    /**
     * Textos de la pasarela que identifican una tarjeta que no se puede
     * volver a cobrar. Las palabras ambiguas ("inválida", "cancelada") solo
     * cuentan si el texto habla de la tarjeta: "Transacción inválida" es un
     * rechazo corriente.
     */
    const PATRON_TARJETA = '/\b(tarjeta|card)\b/iu';
    const PATRON_ESTADO_TARJETA = '/\b(robad[ao]|perdid[ao]|extraviad[ao]|vencid[ao]|expirad[ao]|caducad[ao]|bloquead[ao]|cancelad[ao]|inv[aá]lid[ao]|stolen|lost|expired|restricted|invalid)\b/iu';
    /** Textos de la pasarela que no se le muestran al cliente (ver describir). */
    const PATRON_RESERVADO = '/\b(robad[ao]|robo|perdid[ao]|extraviad[ao]|fraude|stolen|lost|fraud|retenci[oó]n|retener|retenga|capturar|uso\s+restringido|pick\s*up)\b/iu';

    const PATRON_RETENCION ='/\b(retenci[oó]n|retener|retenga|capturar|uso\s+restringido|pick\s*up)\b/iu';

    /**
     * true si el rechazo indica que la tarjeta NO debe volver a intentarse
     * (robada, perdida, vencida, bloqueada, cancelada, inválida, con orden de
     * retención o de uso restringido). Las marcas exigen invalidar el token
     * al primer rechazo de este tipo, sin reintentos.
     *
     * Primero decide el código; si no está en la lista, el texto que envió
     * la pasarela (el original, no el traducido para el cliente).
     *
     * @param  string|null  $razon         código devuelto por la pasarela
     * @param  string|null  $mensajeCrudo  texto original de la pasarela
     */
    public static function esNoRecuperable(?string $razon, ?string $mensajeCrudo = null): bool
    {
        $codigo = strtoupper(trim((string) $razon));
        $lista = config('pagos.rechazos_no_recuperables');
        $lista = is_array($lista) ? $lista : self::NO_RECUPERABLES;

        if ($codigo !== '' && in_array($codigo, array_map('strtoupper', array_map('strval', $lista)), true)) {
            return true;
        }

        $texto = trim((string) $mensajeCrudo);

        if ($texto === '' || strtoupper($texto) === $codigo) {
            return false;
        }

        if (preg_match(self::PATRON_RETENCION, $texto) === 1) {
            return true;
        }

        return preg_match(self::PATRON_TARJETA, $texto) === 1
            && preg_match(self::PATRON_ESTADO_TARJETA, $texto) === 1;
    }

    /** true si el texto de la pasarela dice algo más que el propio código. */
    private static function esDescriptivo(string $texto, string $codigo): bool
    {
        return mb_strlen($texto) >= 6
            && strtoupper($texto) !== $codigo
            && preg_match('/\pL{3,}/u', $texto) === 1;
    }
}
