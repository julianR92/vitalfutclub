<?php

/*
|--------------------------------------------------------------------------
| PlacetoPay Webcheckout (Avalpay)
|--------------------------------------------------------------------------
|
| Credenciales y parámetros de conexión. TODO sale del .env: el secret_key
| nunca se guarda en base de datos, en el repositorio ni en la landing.
|
| Documentación: https://docs.placetopay.dev/checkout
|
*/

return [

    // Código de la fila en `pasarelas_pago` que representa esta pasarela.
    'codigo' => 'placetopay',

    // Pruebas: https://checkout.test.avalpaycenter.com  (sin "/" final)
    'base_url' => rtrim((string) env('PLACETOPAY_BASE_URL', ''), '/'),

    'login' => env('PLACETOPAY_LOGIN'),

    'secret_key' => env('PLACETOPAY_SECRET_KEY'),

    'locale' => env('PLACETOPAY_LOCALE', 'es_CO'),

    'moneda' => 'COP',

    // Segundos de espera por petición a la pasarela.
    'timeout' => (int) env('PLACETOPAY_TIMEOUT', 20),
    'connect_timeout' => (int) env('PLACETOPAY_CONNECT_TIMEOUT', 8),

    // Vigencia de la sesión de pago / tokenización. La certificación exige
    // entre 10 y 30 minutos: un valor fuera de ese rango se ajusta al límite.
    'expiracion_minutos' => min(30, max(10, (int) env('PLACETOPAY_EXPIRACION_MINUTOS', 20))),

    // La firma SHA-1 del webhook está en desuso. Dejar en false cuando
    // PlacetoPay confirme que el sitio firma con SHA-256.
    'aceptar_firma_sha1' => (bool) env('PLACETOPAY_ACEPTAR_SHA1', true),

    // Hosts a los que se permite redirigir al pagador (processUrl). Vacío =
    // solo el host de base_url.
    'hosts_process_url' => array_values(array_filter(array_map('trim', explode(',', (string) env('PLACETOPAY_HOSTS_PROCESS_URL', ''))))),

    // IP y agente de respaldo para los cobros iniciados por el servidor (cron
    // de débito automático). Primero se usan los del cliente al inscribir la
    // tarjeta (ordenes_pago.ip / user_agent); esto solo si no existen.
    // Con la variable vacía en el .env se usa 127.0.0.1 (nunca se envía vacía).
    'ip_servidor' => env('PLACETOPAY_IP_SERVIDOR') ?: '127.0.0.1',
    'user_agent_servidor' => 'VitalFut-Core/1.0 (cobro programado)',

    // Indicador de quién inicia la transacción (metadata.initiatorIndicator):
    // CIT = el tarjetahabiente presente; MIT = el comercio con la tarjeta
    // guardada. Vacío = no se envía. Valores admitidos: ver
    // PlacetoPayClient::INDICADORES (uno distinto se rechaza antes de enviar).
    'indicadores' => [
        // Sesión en la que el cliente inscribe su tarjeta (tokenización).
        'sesion_suscripcion' => env('PLACETOPAY_INDICADOR_SESION_SUSCRIPCION', 'CARDHOLDER_COF'),
        // Primer cobro con el token, justo después de inscribir (cliente presente).
        'primer_cobro' => env('PLACETOPAY_INDICADOR_PRIMER_COBRO', 'CARDHOLDER_COF'),
        // Cobros del cron y "cobrar ahora" del panel (cliente ausente).
        'cobro_recurrente' => env('PLACETOPAY_INDICADOR_COBRO_RECURRENTE', 'MERCHANT_COF'),
        // Sesión de pago único: no se envía mientras Avalpay no pida uno.
        'sesion_pago' => env('PLACETOPAY_INDICADOR_SESION_PAGO'),
    ],

];
