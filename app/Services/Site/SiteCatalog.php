<?php

namespace App\Services\Site;

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Support\Colors;
use App\Support\HtmlSanitizer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Lo que el sitio web puede ver del catálogo maestro y cómo se le entrega. Regla de oro:
 * solo datos pensados para el público. Nunca costos, precio mayorista, stock exacto ni
 * ids de otras plataformas.
 */
class SiteCatalog
{
    /** Productos del catálogo publicados en el sitio (y con stock, si así se configuró). */
    public function visible(): Builder
    {
        return Product::catalog()
            ->where('status', 'active')
            ->whereNotNull('slug')
            ->when(config('site.hide_out_of_stock'), fn ($q) => $q->whereHas('variants', fn ($v) => $v->where('stock', '>', 0)));
    }

    public function canonicalPath(Product $p): string
    {
        return str_replace('{slug}', $p->slug, config('site.product_path'));
    }

    public function canonicalUrl(Product $p): ?string
    {
        $base = config('site.public_url');

        return $base ? $base . $this->canonicalPath($p) : null;
    }

    public function summary(Product $p): array
    {
        $prices = $this->prices($p);
        $cover = $p->images->first();

        return [
            'slug' => $p->slug,
            'name' => $p->name,
            'brand' => $p->brand,
            'gender' => $p->gender,
            'age_group' => $p->age_group,
            'categories' => $this->categories($p),
            'price_from' => $prices ? min($prices) : null,
            'price_to' => $prices ? max($prices) : null,
            'in_stock' => $p->variants->contains(fn ($v) => $v->stock > 0),
            'image' => $cover ? $this->image($p, $cover) : null,
            'colors' => $this->colors($p),
            'canonical_path' => $this->canonicalPath($p),
            'updated_at' => $p->updated_at?->toIso8601String(),
        ];
    }

    public function detail(Product $p): array
    {
        $site = (array) ($p->attributes['site'] ?? []);
        $html = ($site['description_html'] ?? null) !== null && trim(strip_tags((string) $site['description_html'])) !== ''
            ? HtmlSanitizer::clean($site['description_html'])
            : HtmlSanitizer::fromPlainText($p->description);

        return $this->summary($p) + [
            'material' => $p->material,
            'description' => $p->description,
            'description_html' => $html,
            'bullets' => array_values(array_map('strval', (array) ($site['bullets'] ?? []))),
            'faq' => collect($site['faq'] ?? [])
                ->filter(fn ($f) => !empty($f['question']) && !empty($f['answer']))
                ->map(fn ($f) => ['question' => (string) $f['question'], 'answer' => (string) $f['answer']])
                ->values()->all(),
            'images' => $p->images->map(fn ($i) => $this->image($p, $i))->values()->all(),
            'variants' => $p->variants->map(fn (ProductVariant $v) => [
                'id' => $v->id,
                'sku' => $v->sku,
                'size' => $v->size,
                'color' => $v->color !== '' ? $v->color : null,
                'price' => (int) round($v->sale_price),
                'in_stock' => $v->stock > 0,
            ])->values()->all(),
            'seo' => [
                'title' => $p->seo_title ?: $p->name,
                'description' => $p->seo_description ?: Str::limit(trim(strip_tags($html)), 160),
                'canonical_path' => $this->canonicalPath($p),
                'canonical_url' => $this->canonicalUrl($p),
                'json_ld' => $this->jsonLd($p),
            ],
        ];
    }

    /** Un «puntito» por color, con la foto a la que debe cambiar la tarjeta. */
    protected function colors(Product $p): array
    {
        return collect(Colors::of($p))->map(function (string $name) use ($p) {
            $photo = $p->images->firstWhere('color', $name);

            return [
                'name' => $name,
                'hex' => Colors::hex($p, $name),
                'in_stock' => $p->variants->contains(fn ($v) => $v->color === $name && $v->stock > 0),
                'image' => $photo ? $this->image($p, $photo) : null,
            ];
        })->all();
    }

    /** Datos estructurados schema.org/Product listos para incrustar en la ficha. */
    public function jsonLd(Product $p): array
    {
        $variants = $p->variants;
        $prices = $this->prices($p);
        $inStock = $variants->contains(fn ($v) => $v->stock > 0);
        $availability = 'https://schema.org/' . ($inStock ? 'InStock' : 'OutOfStock');

        $offers = count($prices) <= 1 || min($prices) === max($prices)
            ? ['@type' => 'Offer', 'priceCurrency' => 'CLP', 'price' => $prices ? min($prices) : 0, 'availability' => $availability]
            : ['@type' => 'AggregateOffer', 'priceCurrency' => 'CLP', 'lowPrice' => min($prices), 'highPrice' => max($prices), 'offerCount' => $variants->count(), 'availability' => $availability];

        if ($url = $this->canonicalUrl($p)) {
            $offers['url'] = $url;
        }

        return array_filter([
            '@context' => 'https://schema.org',
            '@type' => 'Product',
            'name' => $p->name,
            'description' => $p->seo_description ?: Str::limit(trim((string) $p->description), 160),
            'image' => $p->images->map(fn ($i) => $this->imageUrl($i))->values()->all() ?: null,
            'brand' => $p->brand ? ['@type' => 'Brand', 'name' => $p->brand] : null,
            'material' => $p->material,
            'sku' => $variants->count() === 1 ? $variants->first()->sku : null,
            'url' => $this->canonicalUrl($p),
            'offers' => $offers,
        ], fn ($v) => $v !== null && $v !== '');
    }

    /**
     * Categorías que el sitio puede mostrar: activas y con al menos un producto visible. El conteo de
     * una categoría principal incluye los productos de sus subcategorías activas.
     *
     * @return \Illuminate\Support\Collection<int, array{category: Category, count: int}>
     */
    public function visibleCategories()
    {
        $visible = $this->visible()->pluck('products.id')->all();
        $pairs = $visible ? DB::table('category_product')->whereIn('product_id', $visible)->get(['category_id', 'product_id']) : collect();
        $own = $pairs->groupBy('category_id')->map(fn ($g) => $g->pluck('product_id')->all());

        $categories = Category::active()->with('parent')->orderBy('sort_order')->orderBy('name')->get();
        $childrenOf = $categories->groupBy('parent_id');

        return $categories->map(function (Category $c) use ($own, $childrenOf) {
            $ids = collect($own->get($c->id, []));
            foreach ($childrenOf->get($c->id, []) as $child) {
                $ids = $ids->merge($own->get($child->id, []));
            }

            return ['category' => $c, 'count' => $ids->unique()->count()];
        })->filter(fn ($r) => $r['count'] > 0)->values();
    }

    /** Categoría tal como la ve el sitio (menú y página de categoría), con su SEO y su padre. */
    public function category(Category $c, int $productCount): array
    {
        $path = str_replace('{slug}', $c->slug, config('site.category_path'));
        $base = config('site.public_url');
        $raw = (string) $c->description;
        $html = $raw === '' ? '' : (str_contains($raw, '<') ? HtmlSanitizer::clean($raw) : HtmlSanitizer::fromPlainText($raw));
        $plain = trim(preg_replace('/\s+/u', ' ', strip_tags($html)));
        $parent = $c->parent && $c->parent->is_active ? $c->parent : null;

        return [
            'slug' => $c->slug,
            'name' => $c->name,
            'title' => $c->title ?: $c->name,
            'description' => $plain !== '' ? $plain : null,
            'description_html' => $html !== '' ? $html : null,
            'image' => $c->banner_path ? ['url' => $this->assetUrl($c->banner_path), 'alt' => $c->banner_alt ?: $c->name] : null,
            'parent_slug' => $parent?->slug,
            'parent' => $parent ? ['slug' => $parent->slug, 'name' => $parent->name] : null,
            'product_count' => $productCount,
            'sort_order' => (int) $c->sort_order,
            'seo' => [
                'title' => $c->seo_title ?: ($c->title ?: $c->name),
                'description' => $c->seo_description ?: ($plain !== '' ? Str::limit($plain, 160) : null),
                'canonical_path' => $path,
                'canonical_url' => $base ? $base . $path : null,
            ],
        ];
    }

    /** @return array<int, array{slug: string, name: string}> */
    public function categories(Product $p): array
    {
        return $p->categories->where('is_active', true)
            ->map(fn ($c) => ['slug' => $c->slug, 'name' => $c->name])
            ->values()->all();
    }

    /** @return int[] precios de las variantes con stock (o de todas si ninguna tiene) */
    protected function prices(Product $p): array
    {
        $available = $p->variants->filter(fn ($v) => $v->stock > 0);
        $pool = $available->isNotEmpty() ? $available : $p->variants;

        return $pool->map(fn ($v) => (int) round($v->sale_price))->values()->all();
    }

    /** Dirección absoluta de una imagen del sitio (banner, hero…) guardada como ruta relativa en el disco de fotos. */
    public function assetUrl(?string $path): ?string
    {
        if (!$path) {
            return null;
        }
        $base = config('site.assets_url');

        return $base ? $base . '/storage/' . ltrim($path, '/') : Storage::disk(config('catalog.image_disk'))->url($path);
    }

    /** Dirección pública de la foto. `SITE_ASSETS_URL` la fija aparte de APP_URL (útil en local o con un CDN). */
    public function imageUrl($image): string
    {
        $base = config('site.assets_url');

        return $base ? $base . '/storage/' . ltrim($image->path, '/') : $image->url();
    }

    protected function image(Product $p, $image): array
    {
        return [
            'url' => $this->imageUrl($image),
            'alt' => $image->alt_text ?: $p->name,
            'width' => $image->width,
            'height' => $image->height,
            'color' => $image->color,
        ];
    }
}
