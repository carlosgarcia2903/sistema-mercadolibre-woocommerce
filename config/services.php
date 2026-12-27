<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'woocommerce' => [
        'url' => env('WOOCOMMERCE_URL'),
        'key' => env('WOOCOMMERCE_KEY'),
        'secret' => env('WOOCOMMERCE_SECRET'),
        // La tienda WooCommerce ya no existe: no se sincroniza y sus órdenes se gestionan solo aquí.
        'retired' => (bool) env('WOOCOMMERCE_RETIRED', false),
    ],

    'mercadolibre' => [
        'url' => env('MERCADOLIBRE_URL', 'https://api.mercadolibre.com'),
        'token' => env('MERCADOLIBRE_TOKEN'),
        'refresh_token' => env('MERCADOLIBRE_REFRESH_TOKEN'),
        'user_id' => env('MERCADOLIBRE_USER_ID'),
        'client_id' => env('MERCADOLIBRE_CLIENT_ID'),
        'client_secret' => env('MERCADOLIBRE_CLIENT_SECRET'),
        'redirect_uri' => env('MERCADOLIBRE_REDIRECT_URI'),
    ],

    'falabella' => [
        'url' => env('FALABELLA_URL', 'https://sellercenter-api.falabella.com'),
        'user_id' => env('FALABELLA_USER_ID'),
        'api_key' => env('FALABELLA_API_KEY'),
        // Código de operación del país en BusinessUnit (Chile: facl).
        'operator_code' => env('FALABELLA_OPERATOR_CODE', 'facl'),
        // Confirma solo (pending → ready_to_ship) las órdenes nuevas que trae el sync. Acción irreversible.
        'auto_confirm' => filter_var(env('FALABELLA_AUTO_CONFIRM', false), FILTER_VALIDATE_BOOLEAN),
        // La documentación solo muestra el XML crudo en el body con este tipo de contenido.
        'post_content_type' => env('FALABELLA_POST_CONTENT_TYPE', 'application/x-www-form-urlencoded'),
    ],

    'paris' => [
        'url' => env('PARIS_URL'),
        'api_key' => env('PARIS_API_KEY'),
    ],

    'anthropic' => [
        'key' => env('ANTHROPIC_API_KEY'),
    ],

    'simpleapi' => [
        'url' => env('SIMPLEAPI_URL', 'https://servicios.simpleapi.cl'),
        'api_key' => env('SIMPLEAPI_KEY'),
        'rut_empresa' => env('SII_RUT_EMPRESA'),
        'rut_usuario' => env('SII_RUT_USUARIO'),
        'password' => env('SII_PASSWORD'),
        'monthly_quota' => (int) env('SIMPLEAPI_MONTHLY_QUOTA', 10),
        'cooldown_hours' => (int) env('SIMPLEAPI_COOLDOWN_HOURS', 6),
        'auto_sync' => (bool) env('SIMPLEAPI_AUTO_SYNC', false),
        'auto_min_hours' => (int) env('SIMPLEAPI_AUTO_MIN_HOURS', 72),
        'reserve' => (int) env('SIMPLEAPI_RESERVE', 4),
    ],

];
