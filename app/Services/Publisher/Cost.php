<?php

namespace App\Services\Publisher;

class Cost
{
    /**
     * Costo en USD de una respuesta. Los tokens de caché se facturan aparte de
     * `input_tokens`: escritura a ~1,25x y lectura a ~0,1x del precio de entrada.
     * Un modelo sin precio configurado se cobra como Opus 5.5 (la estimación más alta).
     */
    public static function usd(string $model, int $in, int $out, int $cacheRead = 0, int $cacheWrite = 0): float
    {
        $prices = config("publisher.pricing.{$model}") ?? config('publisher.pricing.claude-opus-5-5');

        return round((
            $in * $prices['input']
            + $out * $prices['output']
            + $cacheRead * $prices['cache_read']
            + $cacheWrite * $prices['cache_write']
        ) / 1_000_000, 4);
    }
}
