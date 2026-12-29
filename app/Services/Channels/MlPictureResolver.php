<?php

namespace App\Services\Channels;

use App\Models\Product;
use App\Services\ImageService;
use App\Services\MercadoLibreService;
use App\Services\Publisher\PublishBlockedException;

/**
 * Fotos de un producto en el formato que pide Mercado Libre. ML descarga las fotos por
 * URL (`source`), lo que exige una dirección pública; en local (localhost / .test) no la
 * hay, así que se suben directamente a ML (`id`) y se recuerda el id para no repetir.
 */
class MlPictureResolver
{
    const LOCAL_HOSTS = '/^(localhost|127\.0\.0\.1|\[::1\]|.*\.(test|local|localhost))$/i';

    public function __construct(
        protected MercadoLibreService $ml,
        protected CatalogCache $cache,
        protected ImageService $images,
    ) {
    }

    public function mode(): string
    {
        $mode = config('publisher.ml_picture_mode', 'auto');
        if ($mode !== 'auto') {
            return $mode;
        }

        $host = (string) parse_url((string) config('app.url'), PHP_URL_HOST);

        return preg_match(self::LOCAL_HOSTS, $host) ? 'upload' : 'url';
    }

    /** @return array<int, array{source?: string, id?: string}> */
    public function pictures(Product $product, int $max, ?string $color = null): array
    {
        $images = $product->imagesFor($color)->take($max);
        if ($images->isEmpty()) {
            throw new PublishBlockedException('El producto no tiene fotos: adjunta al menos una en el chat.');
        }

        if ($this->mode() === 'url') {
            return $images->map(fn ($i) => ['source' => $i->url()])->values()->all();
        }

        return $images->map(function ($image) {
            $data = $this->cache->remember('mercadolibre', 'picture', "img-{$image->id}", 30 * 24 * 60, function () use ($image) {
                $response = $this->ml->uploadPicture($this->images->disk()->get($image->path), basename($image->path));
                $id = $response->json('id');

                if (!$response->successful() || !$id) {
                    throw new PublishBlockedException("Mercado Libre no aceptó una de las fotos (HTTP {$response->status()}). Prueba con otra imagen.");
                }

                return ['id' => (string) $id];
            });

            return ['id' => $data['id']];
        })->values()->all();
    }
}
