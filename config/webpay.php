<?php

return [

    // Credenciales SOLO en el .env. Sin ellas Webpay no se ofrece en el checkout.
    // Integración: los valores públicos de https://www.transbankdevelopers.cl (código de comercio y llave de pruebas).
    'commerce_code' => env('WEBPAY_COMMERCE_CODE'),
    'api_secret' => env('WEBPAY_API_SECRET'),

    // integration (pruebas, sin cobros reales) | production
    'environment' => env('WEBPAY_ENVIRONMENT', 'integration'),

    // Dirección a la que Transbank devuelve al cliente (llega por el navegador, no hace falta túnel en local).
    // En producción debe ser HTTPS. Por defecto APP_URL.
    'return_url' => env('WEBPAY_RETURN_URL', rtrim((string) env('APP_URL', ''), '/') . '/webpay/return'),

    // Comisión estimada del contrato con Transbank (% sobre el total, IVA incluido) para calcular lo recibido.
    // 0 = no se descuenta comisión (se muestra el total completo).
    'fee_percent' => (float) env('WEBPAY_FEE_PERCENT', 0),

    'base_urls' => [
        'integration' => 'https://webpay3gint.transbank.cl',
        'production' => 'https://webpay3g.transbank.cl',
    ],

    'api_path' => '/rswebpaytransaction/api/webpay/v1.2/transactions',
];
