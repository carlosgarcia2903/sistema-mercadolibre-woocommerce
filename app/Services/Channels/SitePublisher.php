<?php

namespace App\Services\Channels;

use App\Models\ChannelListing;
use App\Models\Product;
use App\Services\Site\SiteCatalog;
use Illuminate\Support\Facades\Http;

/**
 * El sitio web propio lee el catálogo maestro por la API de solo lectura (/api/v1), así que
 * «publicar en el sitio» es dejar el producto `active` (y avisar al sitio, si hay webhook).
 * No hay categorías externas ni precio/stock que empujar: el sitio los lee en vivo.
 *
 * El payload de validate()/publish() es `['product_id' => int]`.
 */
class SitePublisher extends UnimplementedPublisher
{
    public function __construct(protected SiteCatalog $catalog)
    {
    }

    public function platform(): string
    {
        return 'site';
    }

    public function validate(array $payload): ChannelResult
    {
        $product = Product::catalog()->with(['images', 'variants'])->find($payload['product_id'] ?? 0);
        if (!$product) {
            return $this->fail('product', 'El producto no existe en el catálogo.');
        }

        $errors = [];
        $warnings = [];

        if (!$product->slug) {
            $errors[] = $this->issue('slug', 'El producto no tiene slug (URL).');
        }
        if ($product->images->isEmpty()) {
            $errors[] = $this->issue('images', 'El producto no tiene fotos: el sitio necesita al menos una.');
        }
        if (!$product->variants->contains(fn ($v) => $v->sale_price > 0)) {
            $errors[] = $this->issue('variants', 'Ninguna variante tiene precio.');
        }

        if (config('site.hide_out_of_stock') && !$product->variants->contains(fn ($v) => $v->stock > 0)) {
            $warnings[] = $this->issue('stock', 'Ninguna variante tiene stock: el producto quedará activo pero no se verá en el sitio hasta que lo tenga.');
        }
        if (!$product->seo_title || !$product->seo_description) {
            $warnings[] = $this->issue('seo', 'Faltan el título o la descripción SEO; el sitio usará el nombre y un extracto de la descripción.');
        }
        if (!config('site.public_url')) {
            $warnings[] = $this->issue('url', 'SITE_PUBLIC_URL no está configurada: las URL canónicas y los datos estructurados irán sin dirección absoluta.');
        }

        return new ChannelResult(!$errors, $errors, $warnings, $product->slug, $this->catalog->canonicalUrl($product), $product->status);
    }

    public function publish(array $payload): ChannelResult
    {
        $check = $this->validate($payload);
        if (!$check->ok) {
            return $check;
        }

        $product = Product::catalog()->findOrFail($payload['product_id']);
        $product->update(['status' => 'active']);

        $warnings = $check->warnings;
        if ($warning = $this->notifySite($product)) {
            $warnings[] = $warning;
        }

        return new ChannelResult(true, [], $warnings, $product->slug, $this->catalog->canonicalUrl($product), 'active');
    }

    // El sitio lee precio y stock del catálogo en cada consulta: no hay nada que empujar.
    public function updateStock(ChannelListing $listing, int $quantity): ChannelResult
    {
        return new ChannelResult(true);
    }

    public function updatePrice(ChannelListing $listing, float $price): ChannelResult
    {
        return new ChannelResult(true);
    }

    public function status(ChannelListing $listing): array
    {
        $product = Product::find($listing->product_id);

        return [
            'status' => $product?->status,
            'url' => $product ? $this->catalog->canonicalUrl($product) : null,
            'stock' => $product?->variants()->sum('stock'),
            'price' => null,
        ];
    }

    /** Aviso opcional al sitio para que renueve su caché. Si falla, no se pierde la publicación. */
    protected function notifySite(Product $product): ?array
    {
        $url = config('site.revalidate_url');
        if (!$url) {
            return null;
        }

        try {
            $response = Http::timeout(5)
                ->withHeaders(['X-Revalidate-Secret' => (string) config('site.revalidate_secret')])
                ->post($url, [
                    'event' => 'product.published',
                    'slug' => $product->slug,
                    'path' => $this->catalog->canonicalPath($product),
                ]);

            if ($response->successful()) {
                return null;
            }
            $reason = "HTTP {$response->status()}";
        } catch (\Throwable $e) {
            $reason = 'sin conexión';
        }

        return $this->issue('webhook', "El producto quedó activo, pero no se pudo avisar al sitio para renovar su caché ({$reason}). Se verá cuando el sitio actualice por su cuenta.");
    }

    protected function fail(string $field, string $message): ChannelResult
    {
        return new ChannelResult(false, [$this->issue($field, $message)]);
    }

    protected function issue(string $field, string $message): array
    {
        return ['code' => $field, 'field' => $field, 'message' => $message];
    }
}
