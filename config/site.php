<?php

return [

    // Clave que usa el sitio nuevo para leer el catálogo. Debe viajar solo desde el
    // servidor del sitio (nunca en el navegador). Sin clave, la API responde 503.
    'api_token' => env('SITE_API_TOKEN'),

    // Dirección pública del sitio (para canonicals y datos estructurados) y ruta de la ficha.
    'public_url' => rtrim((string) env('SITE_PUBLIC_URL', ''), '/'),
    'product_path' => env('SITE_PRODUCT_PATH', '/producto/{slug}'),
    'category_path' => env('SITE_CATEGORY_PATH', '/categoria/{slug}'),
    'page_path' => env('SITE_PAGE_PATH', '/paginas/{slug}'),

    // El sitio solo ve productos con al menos una variante con stock.
    'hide_out_of_stock' => (bool) env('SITE_HIDE_OUT_OF_STOCK', true),

    // Aviso opcional al sitio cuando se publica o cambia un producto (para que renueve su
    // caché): se hace POST a esta URL con el header X-Revalidate-Secret.
    'revalidate_url' => env('SITE_REVALIDATE_URL'),
    'revalidate_secret' => env('SITE_REVALIDATE_SECRET'),

    // Desde dónde se sirven las fotos (por defecto, APP_URL). Sirve cuando el sitio ve el sistema por otra
    // dirección (p. ej. http://localhost:8010 en desarrollo) o si las fotos van detrás de un CDN.
    'assets_url' => rtrim((string) env('SITE_ASSETS_URL', ''), '/'),

    // Cuentas de clientes: duración de la sesión (se renueva con el uso) y enlace de recuperación de clave.
    'customer_session_days' => (int) env('SITE_CUSTOMER_SESSION_DAYS', 30),
    'password_reset_minutes' => 60,
    'password_reset_path' => env('SITE_PASSWORD_RESET_PATH', '/cuenta/restablecer?token={token}'),

    'per_page' => 24,
    'max_per_page' => 50,
];
