<?php

namespace App\Http\Middleware;

use Illuminate\Http\Middleware\TrustProxies as Middleware;
use Illuminate\Http\Request;

class TrustProxies extends Middleware
{
    /**
     * The trusted proxies for this application.
     *
     * @var array<int, string>|string|null
     */
    protected $proxies;

    /**
     * Proxies de confianza desde TRUSTED_PROXIES (lista separada por comas o
     * "*"). Necesario si el hosting o un CDN se interpone: la pasarela exige
     * la IP real del pagador y los límites de peticiones se cuentan por IP.
     */
    protected function proxies()
    {
        $configurados = config('pagos.proxies_confiables');

        return $configurados ?: $this->proxies;
    }

    /**
     * The headers that should be used to detect proxies.
     *
     * @var int
     */
    protected $headers =
        Request::HEADER_X_FORWARDED_FOR |
        Request::HEADER_X_FORWARDED_HOST |
        Request::HEADER_X_FORWARDED_PORT |
        Request::HEADER_X_FORWARDED_PROTO |
        Request::HEADER_X_FORWARDED_AWS_ELB;
}
