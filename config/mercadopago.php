<?php

return [

    // Credenciales SOLO en el .env. Sin ellas el checkout responde 503.
    'access_token' => env('MERCADOPAGO_ACCESS_TOKEN'),
    'webhook_secret' => env('MERCADOPAGO_WEBHOOK_SECRET'),

    // true = enviar al cliente a `sandbox_init_point`. Con usuarios de prueba normalmente va en false.
    'sandbox' => (bool) env('MERCADOPAGO_SANDBOX', false),

    // Dirección pública (HTTPS) del webhook. Por defecto APP_URL; en local, la del túnel.
    'notification_url' => env('MERCADOPAGO_NOTIFICATION_URL', rtrim((string) env('APP_URL', ''), '/') . '/api/webhooks/mercadopago'),

    // Dirección HTTPS del sitio a la que Mercado Pago devuelve al cliente. Por defecto SITE_PUBLIC_URL;
    // en local (http://localhost) Mercado Pago descarta el retorno, así que se usa un túnel hacia el sitio.
    'return_base_url' => rtrim((string) env('MERCADOPAGO_RETURN_BASE_URL', env('SITE_PUBLIC_URL', '')), '/'),

    'base_url' => 'https://api.mercadopago.com',

    // Horas que una orden espera el pago antes de expirar.
    'expire_hours' => (int) env('WEB_ORDER_EXPIRE_HOURS', 24),
];
