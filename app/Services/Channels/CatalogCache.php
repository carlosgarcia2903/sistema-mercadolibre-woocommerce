<?php

namespace App\Services\Channels;

use App\Models\ChannelCatalogCache;

/**
 * Caché en BD de lo que cada canal publica como catálogo (categorías, atributos,
 * marcas): evita repetir llamadas y proteger los límites de las APIs.
 */
class CatalogCache
{
    const TTL_CATEGORY_MINUTES = 7 * 24 * 60;
    const TTL_ATTRIBUTES_MINUTES = 24 * 60;

    public function remember(string $platform, string $kind, string $key, int $ttlMinutes, callable $fetch): array
    {
        $row = ChannelCatalogCache::where(compact('platform', 'kind', 'key'))->first();

        if ($row && $row->fetched_at->gt(now()->subMinutes($ttlMinutes))) {
            return $row->data;
        }

        try {
            $data = $fetch();
        } catch (\Throwable $e) {
            // Si el canal falla pero hay una copia vieja, es mejor servirla que romper el chat.
            if ($row) {
                return $row->data;
            }
            throw $e;
        }

        ChannelCatalogCache::updateOrCreate(
            compact('platform', 'kind', 'key'),
            ['data' => $data, 'fetched_at' => now()]
        );

        return $data;
    }

    public function forget(string $platform, ?string $kind = null, ?string $key = null): int
    {
        return ChannelCatalogCache::where('platform', $platform)
            ->when($kind, fn ($q) => $q->where('kind', $kind))
            ->when($key, fn ($q) => $q->where('key', $key))
            ->delete();
    }
}
