<?php

namespace App\Services\Publisher;

use App\Models\ListingDraft;
use App\Models\Product;
use App\Services\ImageService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Pasa un borrador aprobado al catálogo maestro (products / product_variants /
 * product_images), que es de donde publican todos los canales. Es repetible: una
 * segunda vez reutiliza el mismo producto y actualiza sus variantes por talla+color.
 */
class CatalogMaterializer
{
    public function __construct(protected ImageService $images)
    {
    }

    public function fromDraft(ListingDraft $draft): Product
    {
        return DB::transaction(function () use ($draft) {
            $conversation = $draft->conversation;
            $data = $draft->payload['product'];
            $site = $draft->payload['channels']['site'] ?? [];

            $product = $conversation->product_id
                ? Product::findOrFail($conversation->product_id)
                // Queda en borrador: el sitio solo muestra los productos activos.
                : new Product(['source' => Product::SOURCE_CATALOG, 'status' => 'draft', 'price' => 0]);

            $product->fill([
                'name' => $data['name'],
                'brand' => $data['brand'] ?? null,
                'material' => $data['material'] ?? null,
                'gender' => $data['gender'] ?? null,
                'age_group' => $data['age_group'] ?? null,
                'description' => $data['description'] ?? null,
                'seo_title' => $site['seo_title'] ?? $product->seo_title,
                'seo_description' => $site['meta_description'] ?? $product->seo_description,
                // Contenido propio de la ficha del sitio; la API lo entrega ya saneado.
                'attributes' => array_merge((array) $product->attributes, ['site' => array_filter([
                    'description_html' => $site['description_html'] ?? null,
                    'bullets' => $site['bullets'] ?? null,
                    'faq' => $site['faq'] ?? null,
                    'focus_keyword' => $site['focus_keyword'] ?? null,
                ], fn ($v) => $v !== null)]),
            ]);
            if (!$product->slug) {
                $product->slug = $this->uniqueSlug($site['slug'] ?? $data['name'], $product->id);
            }
            $product->save();

            foreach (array_values($data['variants']) as $i => $v) {
                $size = $v['size'] ?: null;
                $color = trim((string) ($v['color'] ?? ''));
                $existing = $product->variants()->where('size', $size)->where('color', $color)->first();
                $fields = ['sort_order' => $i, 'sku' => $v['sku'] ?: $existing?->sku];

                // Stock y precio del sitio los gobiernan Stock → (StockService / Precios): el borrador solo los siembra al
                // crear la variante; republicar nunca los pisa (las ventas ya bajaron el stock y el precio pudo cambiar).
                if ($existing) {
                    $existing->update($fields);
                } else {
                    $product->variants()->create(['size' => $size, 'color' => $color, 'stock' => $v['stock'] ?? 0, 'sale_price' => $v['price']] + $fields);
                }
            }

            if ($product->images()->count() === 0) {
                foreach ($this->chatImagePaths($draft) as $path) {
                    $this->images->adoptChatImage($product, $path);
                }
            }

            $conversation->update(['product_id' => $product->id]);
            $draft->update(['product_id' => $product->id]);

            return $product->load(['variants' => fn ($q) => $q->orderBy('sort_order')->orderBy('id'), 'images']);
        });
    }

    protected function chatImagePaths(ListingDraft $draft): array
    {
        return $draft->conversation->messages()->where('role', 'user')->get()
            ->flatMap(fn ($m) => (array) $m->images)
            ->unique()
            ->values()
            ->all();
    }

    protected function uniqueSlug(string $base, ?int $ignoreId): string
    {
        $base = Str::slug($base) ?: 'producto';
        $slug = $base;
        $i = 2;

        while (Product::where('slug', $slug)->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))->exists()) {
            $slug = $base . '-' . $i++;
        }

        return $slug;
    }
}
