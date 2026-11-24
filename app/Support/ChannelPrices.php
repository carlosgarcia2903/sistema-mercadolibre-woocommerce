<?php

namespace App\Support;

/**
 * Precio de cada variante por plataforma. En el borrador, `price` es el precio del sitio y
 * `channel_prices.{plataforma}` el de esa plataforma (cada una cobra comisiones distintas); vacío
 * significa «el mismo que el del sitio». Los precios los escribe el dueño: nada los calcula.
 */
class ChannelPrices
{
    /** Plataformas que admiten un precio propio. */
    const CHANNELS = ['mercadolibre', 'falabella'];

    /** Precio de la variante (una variante del borrador) en una plataforma; sin precio propio, el del sitio. */
    public static function price(array $variant, string $channel): int
    {
        $own = $variant['channel_prices'][$channel] ?? null;

        return (int) (is_numeric($own) && (int) $own > 0 ? $own : ($variant['price'] ?? 0));
    }

    /** ¿La variante tiene un precio propio (distinto de «igual al sitio») en esa plataforma? */
    public static function hasOwn(array $variant, string $channel): bool
    {
        $own = $variant['channel_prices'][$channel] ?? null;

        return $own !== null && $own !== '';
    }

    /** Precio en una plataforma de la variante (talla + color) de un borrador completo. */
    public static function forVariant(array $payload, ?string $size, ?string $color, string $channel, int $fallback): int
    {
        $match = self::find($payload['product']['variants'] ?? [], $size, $color);

        return $match ? self::price($match, $channel) : $fallback;
    }

    /**
     * Cuando llega una versión nueva del borrador sin `channel_prices` en una variante (porque quien la
     * escribió no los conoce), se conservan los de la versión anterior de esa misma variante.
     */
    public static function carryOver(array $previous, array $incoming): array
    {
        $before = $previous['product']['variants'] ?? [];

        foreach ($incoming['product']['variants'] ?? [] as $i => $variant) {
            if (array_key_exists('channel_prices', $variant)) {
                continue;
            }
            $old = self::find($before, $variant['size'] ?? null, $variant['color'] ?? null);
            if ($old && isset($old['channel_prices'])) {
                $incoming['product']['variants'][$i]['channel_prices'] = $old['channel_prices'];
            }
        }

        return $incoming;
    }

    public static function find(array $variants, ?string $size, ?string $color): ?array
    {
        $key = fn (?string $s, ?string $c) => mb_strtolower(trim((string) $s)) . '|' . mb_strtolower(trim((string) $c));
        $wanted = $key($size, $color);

        foreach ($variants as $v) {
            if ($key($v['size'] ?? null, $v['color'] ?? null) === $wanted) {
                return $v;
            }
        }

        return null;
    }
}
