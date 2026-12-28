<?php

/*
|--------------------------------------------------------------------------
| Reglas de negocio de pagos en línea y débito automático
|--------------------------------------------------------------------------
*/

return [

    // URL pública de la landing (sin "/" final). Las URLs de retorno se arman
    // SIEMPRE en el servidor a partir de este valor, nunca desde el cliente.
    'front_url' => rtrim((string) env('PAGOS_FRONT_URL', 'https://vitalfutclub.com'), '/'),

    // Ruta de la landing que muestra el resultado; {uuid} = orden de pago.
    'ruta_resultado' => env('PAGOS_RUTA_RESULTADO', '/planes/resultado/{uuid}'),

    // Tipos de plan que la landing muestra y permite pagar en línea.
    // suscripcion = débito automático, prepago = pago único.
    // Valor en uso (ver .env): PAGOS_TIPOS_WEB=suscripcion,prepago
    // Si la variable falta se asume solo "suscripcion" (lo más restrictivo).
    // Un mismo ajuste controla las dos cosas: no existe "visible pero no pagable".
    'tipos_web' => array_values(array_filter(array_map('trim', explode(',', (string) env('PAGOS_TIPOS_WEB', 'suscripcion'))))),

    // Débito automático: intentos de cobro por ciclo (el del día de cobro y
    // los "cobrar ahora" del panel cuentan) y días entre uno y otro. Con 3 y
    // 3: día 0, día 3 y día 6. Al agotarlos se invalida la tarjeta.
    // La certificación de la pasarela exige un MÁXIMO de 3: no se puede subir.
    'reintentos_max' => min(3, max(1, (int) env('PAGOS_REINTENTOS_MAX', 3))),
    'reintento_intervalo_dias' => max(1, (int) env('PAGOS_REINTENTO_INTERVALO_DIAS', 3)),

    // Códigos de rechazo que NO admiten reintento (tarjeta robada, perdida,
    // vencida, bloqueada, inválida...): se invalida la tarjeta al primer
    // rechazo. Lista separada por comas; se cambia sin desplegar. Además del
    // código se revisa el texto de la pasarela (CodigosRechazo::esNoRecuperable).
    'rechazos_no_recuperables' => array_values(array_filter(array_map('trim', explode(',', (string) env(
        'PAGOS_RECHAZOS_NO_RECUPERABLES',
        '04,07,14,15,33,34,36,41,43,54,59,62,78'
    ))), 'strlen')),

    // Valor mínimo (COP) al que se puede dejar un cobro con descuento.
    'cobro_minimo' => max(1, (int) env('PAGOS_COBRO_MINIMO', 1000)),

    // Días de anticipación del aviso de próximo cobro.
    'aviso_dias_antes' => (int) env('PAGOS_AVISO_DIAS_ANTES', 3),

    // Segundos mínimos entre dos consultas a la pasarela para una misma orden
    // disparadas desde la página de resultado.
    'consulta_min_segundos' => (int) env('PAGOS_CONSULTA_MIN_SEGUNDOS', 5),

    // Copia de las notificaciones de pagos para administración.
    'correo_admin' => env('PAGOS_CORREO_ADMIN', 'sbecerrab_96@hotmail.com'),

    // Versión de los textos legales aceptados en el checkout (términos,
    // tratamiento de datos y autorización de débito). Se guarda en cada orden.
    'version_textos_legales' => env('PAGOS_VERSION_TEXTOS', '2026-12'),

    // Proxies de confianza para obtener la IP real del visitante.
    // null = ninguno; "*" = todos; o lista de IPs/CIDR.
    'proxies_confiables' => (function () {
        $valor = trim((string) env('TRUSTED_PROXIES', ''));

        if ($valor === '') {
            return null;
        }

        return $valor === '*' ? '*' : array_values(array_filter(array_map('trim', explode(',', $valor))));
    })(),

    // Convención vigente en la landing: numero_clases >= 999 = ilimitadas.
    'clases_ilimitadas' => 999,

    // Cómo se guarda personas.tipo_doc (mismas etiquetas que usa el panel),
    // a partir del código de documento de la pasarela.
    'etiquetas_documento' => [
        'CC' => 'Cedula de ciudadanía',
        'CE' => 'Cedula extranjería',
        'TI' => 'Tarjeta de identidad',
        'PPN' => 'Pasaporte',
    ],

    // Equivalencia entre personas.tipo_doc y los códigos de PlacetoPay.
    'tipos_documento' => [
        'CC' => 'CC',
        'CE' => 'CE',
        'TI' => 'TI',
        'PPN' => 'PPN',
        'Cedula de ciudadanía' => 'CC',
        'Cedula de ciudadania' => 'CC',
        'Cedula extranjería' => 'CE',
        'Cedula extranjeria' => 'CE',
        'Tarjeta de identidad' => 'TI',
        'Pasaporte' => 'PPN',
    ],

];
