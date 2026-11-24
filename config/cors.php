<?php

return [

    // Solo la API pública del sitio. Se recomienda llamarla desde el servidor del sitio
    // (sin CORS); este origen permite pruebas desde un navegador.
    'paths' => ['api/*'],

    'allowed_methods' => ['GET', 'OPTIONS'],

    'allowed_origins' => array_values(array_filter(array_map('trim', explode(',', (string) env('SITE_ALLOWED_ORIGIN', ''))))),

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['Authorization', 'X-Api-Key', 'If-None-Match', 'Accept', 'Content-Type'],

    'exposed_headers' => ['ETag'],

    'max_age' => 600,

    'supports_credentials' => false,
];
