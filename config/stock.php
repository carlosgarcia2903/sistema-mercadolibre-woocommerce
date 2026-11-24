<?php

return [

    // Variantes con este stock o menos se marcan como «stock bajo» (pantalla de Stock y Dashboard).
    'low_threshold' => (int) env('STOCK_LOW_THRESHOLD', 3),

    // Unidades que NO se ofrecen en los canales (colchón contra sobreventas): al canal se le informa
    // max(0, stock − colchón).
    'safety_buffer' => (int) env('STOCK_SAFETY_BUFFER', 0),

    // Canales a los que se empuja el stock desde el sistema (los que tienen adaptador de escritura).
    'push_platforms' => ['mercadolibre', 'falabella'],

    // Publicaciones por pasada de «Empujar ahora» desde la pantalla (la tarea programada no tiene tope).
    'manual_push_limit' => 50,
];
