<?php

return [

    // Clave que usa el sitio nuevo para leer el catálogo. Debe viajar solo desde el
    // servidor del sitio (nunca en el navegador). Sin clave, la API responde 503.
    'api_token' => env('SITE_API_TOKEN'),

    // Dirección pública del sitio (para canonicals y datos estructurados) y ruta de la ficha.
    'public_url' => rtrim((string) env('SITE_PUBLIC_URL', ''), '/'),
    'product_path' => env('SITE_PRODUCT_PATH', '/producto/{slug}'),

    // El sitio solo ve productos con al menos una variante con stock.
    'hide_out_of_stock' => (bool) env('SITE_HIDE_OUT_OF_STOCK', true),

    // Aviso opcional al sitio cuando se publica o cambia un producto (para que renueve su
    // caché): se hace POST a esta URL con el header X-Revalidate-Secret.
    'revalidate_url' => env('SITE_REVALIDATE_URL'),
    'revalidate_secret' => env('SITE_REVALIDATE_SECRET'),

    'per_page' => 24,
    'max_per_page' => 50,
];
