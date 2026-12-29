<?php

namespace App\Support;

use App\Models\Product;

/** Forma en que el catálogo maestro viaja a las pantallas de edición (Catálogo y Productos). */
class CatalogPresenter
{
    /**
     * Dirección de la foto para las pantallas del sistema: relativa, así se ve igual desde cualquier
     * dirección con que se abra (localhost, sistemagyc.test, el dominio real) sin depender de APP_URL.
     */
    public static function photo($image): string
    {
        return config('catalog.image_disk') === 'public' ? '/storage/' . ltrim($image->path, '/') : $image->url();
    }

    public static function product(Product $p): array
    {
        $site = (array) ($p->attributes['site'] ?? []);
        $woo = (array) ($p->attributes['woocommerce'] ?? []);
        $prices = $p->variants->pluck('sale_price')->map(fn ($v) => (float) $v)->filter(fn ($v) => $v > 0);

        return [
            'id' => $p->id,
            'name' => $p->name,
            'brand' => $p->brand,
            'material' => $p->material,
            'gender' => $p->gender,
            'age_group' => $p->age_group,
            'status' => $p->status,
            'description' => $p->description,
            'seo_title' => $p->seo_title,
            'seo_description' => $p->seo_description,
            'slug' => $p->slug,
            'sku' => $p->sku,
            'stock' => (int) $p->variants->sum('stock'),
            'price_from' => $prices->isEmpty() ? null : $prices->min(),
            'price_to' => $prices->isEmpty() ? null : $prices->max(),
            'colors' => array_map(fn ($c) => ['name' => $c, 'hex' => Colors::hex($p, $c)], Colors::of($p)),
            'categories' => $p->categories->map(fn ($c) => ['id' => $c->id, 'slug' => $c->slug, 'name' => $c->name, 'is_active' => $c->is_active])->values()->all(),
            'description_html' => $site['description_html'] ?? '',
            'focus_keyword' => $site['focus_keyword'] ?? '',
            'bullets' => array_values((array) ($site['bullets'] ?? [])),
            'faq' => array_values((array) ($site['faq'] ?? [])),
            'woo' => $woo ? [
                'id' => $woo['id'] ?? null,
                'permalink' => $woo['permalink'] ?? null,
                'status' => $woo['status'] ?? null,
                'stock_status' => $woo['stock_status'] ?? null,
                'tags' => $woo['tags'] ?? [],
                'imported_at' => $woo['imported_at'] ?? null,
            ] : null,
            'cover_url' => ($first = $p->images->first()) ? self::photo($first) : null,
            'images' => $p->images->map(fn ($i) => [
                'id' => $i->id,
                'url' => self::photo($i),
                'alt_text' => $i->alt_text,
                'color' => $i->color,
                'width' => $i->width,
                'height' => $i->height,
            ])->values(),
            'variants' => $p->variants->map(fn ($v) => [
                'id' => $v->id,
                'size' => $v->size,
                'color' => $v->color,
                'sku' => $v->sku,
                'ean' => $v->ean,
                'sale_price' => (float) $v->sale_price,
                'stock' => (int) $v->stock,
            ])->values(),
        ];
    }
}
