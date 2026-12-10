<?php

namespace App\Services\Pagos\PlacetoPay;

use RuntimeException;

/**
 * No se obtuvo una respuesta utilizable de la pasarela (red, timeout, 5xx,
 * JSON inválido o credenciales rechazadas).
 *
 * OJO: en un cobro con token esto NO significa "rechazado": el cargo pudo
 * haberse hecho. Quien llama debe dejar el cobro en proceso y repetir la
 * MISMA referencia (la pasarela no cobra dos veces la misma referencia y
 * monto en 24 horas).
 */
class PlacetoPayException extends RuntimeException
{
    /** @var int|null */
    public $httpStatus;

    /** @var string|null código "reason" devuelto por la pasarela, si lo hubo */
    public $razon;

    public function __construct(string $mensaje, ?int $httpStatus = null, ?string $razon = null, ?\Throwable $previa = null)
    {
        parent::__construct($mensaje, 0, $previa);
        $this->httpStatus = $httpStatus;
        $this->razon = $razon;
    }

    /** true si la pasarela rechazó las credenciales o la firma de la petición. */
    public function esDeAutenticacion(): bool
    {
        return $this->httpStatus === 401;
    }
}
