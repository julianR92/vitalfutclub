<?php

namespace App\Services\Pagos;

use RuntimeException;

/**
 * Error de negocio del checkout con el código HTTP y el código corto que
 * recibe la landing (ver docs/API_PAGOS.md).
 */
class CheckoutException extends RuntimeException
{
    /** @var int */
    public $httpStatus;

    /** @var string */
    public $codigo;

    /** @var array */
    public $errores;

    public function __construct(string $mensaje, int $httpStatus = 422, string $codigo = 'solicitud_invalida', array $errores = [])
    {
        parent::__construct($mensaje);
        $this->httpStatus = $httpStatus;
        $this->codigo = $codigo;
        $this->errores = $errores;
    }
}
