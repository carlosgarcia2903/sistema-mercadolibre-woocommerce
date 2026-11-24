<?php

return [

    'model' => env('ANTHROPIC_MODEL', 'claude-opus-5-5'),

    // Profundidad de razonamiento (low | medium | high | xhigh | max). En Opus 5.5 el
    // pensamiento siempre está activo y el valor por defecto de la API es `medium`.
    'effort' => env('ANTHROPIC_EFFORT', 'high'),

    'max_tokens' => 16000,

    // Cómo corre cada turno del chat: `queue` (cola; requiere un worker, en producción el
    // cron de schedule:run), `after_response` (en el mismo proceso, tras responder) o `sync`.
    'run_mode' => env('PUBLISHER_RUN_MODE', 'queue'),

    // Fotos hacia Mercado Libre: `url` (ML las descarga; exige APP_URL pública), `upload`
    // (se suben a ML; sirve en local) o `auto` (según APP_URL).
    'ml_picture_mode' => env('PUBLISHER_ML_PICTURE_MODE', 'auto'),

    // Tope de vueltas modelo→herramientas por turno del chat.
    'max_iterations' => (int) env('PUBLISHER_MAX_TOOL_ITERATIONS', 8),

    'daily_budget_usd' => (float) env('PUBLISHER_DAILY_BUDGET_USD', 5),
    'conversation_budget_usd' => (float) env('PUBLISHER_CONVERSATION_BUDGET_USD', 2),

    // `strict: true` en las herramientas obliga a la API a respetar el esquema. El
    // borrador igualmente se valida en PHP (DraftValidator), así que es opcional.
    'strict_tools' => (bool) env('PUBLISHER_STRICT_TOOLS', false),

    // Canales que el agente puede redactar hoy (Falabella se suma en la Fase 7).
    'channels' => ['site', 'mercadolibre'],

    // USD por millón de tokens (precios publicados al 2026-11-03; revisar al cambiar de modelo).
    'pricing' => [
        'claude-opus-5-5' => ['input' => 4.00, 'output' => 20.00, 'cache_read' => 0.20, 'cache_write' => 5.00],
        'claude-sonnet-5-5' => ['input' => 2.00, 'output' => 10.00, 'cache_read' => 0.10, 'cache_write' => 2.50],
        'claude-haiku-5-5' => ['input' => 0.10, 'output' => 0.50, 'cache_read' => 0.01, 'cache_write' => 0.125],
    ],
];
