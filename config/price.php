<?php

return [

    // Envía solos a los canales los cambios de precio (cada 5 min). Con false solo se envían desde la pantalla de Stock → Precios.
    'auto_push' => (bool) env('PRICE_AUTO_PUSH', true),

    // Un cambio de precio mayor a este porcentaje (hacia arriba o abajo) no se envía solo: pide confirmación
    // (protege de un cero de más o de menos al escribir un precio).
    'max_change_pct' => (int) env('PRICE_MAX_CHANGE_PCT', 50),

    // Publicaciones por pasada de «Enviar precios ahora» desde la pantalla.
    'manual_push_limit' => 50,
];
