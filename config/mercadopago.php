<?php

return [

    // Credenciales SOLO en el .env. Sin ellas el checkout responde 503.
    'access_token' => env('MERCADOPAGO_ACCESS_TOKEN'),
    'webhook_secret' => env('MERCADOPAGO_WEBHOOK_SECRET'),

    // true = enviar al cliente a `sandbox_init_point`. Con usuarios de prueba normalmente va en false.
    'sandbox' => (bool) env('MERCADOPAGO_SANDBOX', false),

    // Dirección pública (HTTPS) del webhook. Por defecto APP_URL; en local, la del túnel.
    'notification_url' => env('MERCADOPAGO_NOTIFICATION_URL', rtrim((string) env('APP_URL', ''), '/') . '/api/webhooks/mercadopago'),

    'base_url' => 'https://api.mercadopago.com',

    // Horas que una orden espera el pago antes de expirar.
    'expire_hours' => (int) env('WEB_ORDER_EXPIRE_HOURS', 24),
];
