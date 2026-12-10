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

    // Vigencia de la sesión de pago / tokenización (mínimo 5 según la pasarela).
    'expiracion_minutos' => max(5, (int) env('PLACETOPAY_EXPIRACION_MINUTOS', 20)),

    // La firma SHA-1 del webhook está en desuso. Dejar en false cuando
    // PlacetoPay confirme que el sitio firma con SHA-256.
    'aceptar_firma_sha1' => (bool) env('PLACETOPAY_ACEPTAR_SHA1', true),

    // Hosts a los que se permite redirigir al pagador (processUrl). Vacío =
    // solo el host de base_url.
    'hosts_process_url' => array_values(array_filter(array_map('trim', explode(',', (string) env('PLACETOPAY_HOSTS_PROCESS_URL', ''))))),

    // IP y agente que se informan en los cobros iniciados por el servidor
    // (cron de débito automático), donde no hay navegador del pagador.
    'ip_servidor' => env('PLACETOPAY_IP_SERVIDOR', '127.0.0.1'),
    'user_agent_servidor' => 'VitalFut-Core/1.0 (cobro programado)',

];
