<?php

namespace App\Services\Channels;

use App\Models\ChannelListing;
use App\Models\ListingDraft;
use App\Models\Product;
use App\Models\ProductVariant;

/**
 * Convierte el borrador aprobado + el catálogo maestro en los cuerpos de ítem de
 * Mercado Libre Chile: UN ítem por variante (talla+color), todos con el mismo
 * `family_name`. La verdad del precio, el stock y el SKU es la variante del catálogo.
 */
class MlItemBuilder
{
    public function __construct(
        protected MercadoLibrePublisher $ml,
        protected MlPictureResolver $pictures,
    ) {
    }

    /**
     * @return array{items: array<int, array>, errors: string[]} cuerpos indexados por variant_id
     */
    public function build(ListingDraft $draft, Product $product): array
    {
        $ml = $draft->payload['channels']['mercadolibre'];
        $categoryId = $ml['category_id'];
        $rules = $this->ml->categoryRules($categoryId);
        $defs = collect($this->ml->attributes($categoryId))->keyBy('id');

        $errors = [];
        $items = [];
        $byColor = [];

        // Lo ya publicado no se reconstruye: una variante agotada después de publicarse no debe bloquear el resto.
        $published = ChannelListing::where(['product_id' => $product->id, 'platform' => 'mercadolibre'])
            ->whereNotNull('external_id')->pluck('variant_id')->all();

        foreach ($product->variants as $variant) {
            if (in_array($variant->id, $published, true)) {
                continue;
            }

            $label = $this->label($variant);

            if ($variant->stock < 1) {
                $errors[] = "{$label}: no tiene stock; Mercado Libre pide al menos 1 unidad. Indícalo en la pestaña Producto.";
                continue;
            }
            // Precio propio de Mercado Libre si el dueño lo fijó; si no, el del sitio.
            $price = \App\Support\ChannelPrices::forVariant($draft->payload, $variant->size, $variant->color, 'mercadolibre', (int) round($variant->sale_price));

            if ($rules['min_price'] && $price < $rules['min_price']) {
                $errors[] = "{$label}: el precio en Mercado Libre está bajo el mínimo de la categoría.";
                continue;
            }

            $pictures = $byColor[(string) $variant->color] ??= $this->pictures->pictures($product, (int) $rules['max_pictures'], $variant->color);

            $items[$variant->id] = [
                'family_name' => $ml['family_name'],
                'category_id' => $categoryId,
                'price' => $price,
                'currency_id' => 'CLP',
                'available_quantity' => (int) $variant->stock,
                'buying_mode' => 'buy_it_now',
                'condition' => 'new',
                'listing_type_id' => $ml['listing_type_id'] ?: 'gold_special',
                'pictures' => $pictures,
                'attributes' => $this->attributes($ml, $defs, $variant),
                'description' => $ml['description'] ?? '',
            ];
        }

        if (!$product->variants->count()) {
            $errors[] = 'El producto no tiene variantes para publicar.';
        }

        return ['items' => $items, 'errors' => $errors];
    }

    protected function attributes(array $ml, $defs, ProductVariant $variant): array
    {
        $out = [];
        foreach ((array) ($ml['attributes'] ?? []) as $a) {
            if (in_array($a['id'], ['COLOR', 'SIZE'], true)) {
                continue;
            }
            $out[$a['id']] = array_filter(
                ['id' => $a['id'], 'value_id' => $a['value_id'] ?? null, 'value_name' => $a['value_name'] ?? null],
                fn ($v) => $v !== null
            );
        }

        // Atributos fijos con un único valor posible (ej. GENDER = Bebés): ML los exige y no hay nada que elegir.
        foreach ($defs as $id => $def) {
            if (!isset($out[$id]) && $def['required'] && $def['fixed'] && count($def['values']) === 1) {
                $out[$id] = ['id' => $id, 'value_id' => $def['values'][0]['id']];
            }
        }

        if ($variant->color !== '') {
            $out['COLOR'] = ['id' => 'COLOR', 'value_name' => $variant->color];
        }
        if ($variant->size) {
            $out['SIZE'] = ['id' => 'SIZE', 'value_name' => $variant->size];
        }

        if ($variant->ean) {
            $out['GTIN'] = ['id' => 'GTIN', 'value_name' => $variant->ean];
            unset($out['EMPTY_GTIN_REASON']);
        }
        if ($variant->sku && $defs->has('SELLER_SKU')) {
            $out['SELLER_SKU'] = ['id' => 'SELLER_SKU', 'value_name' => $variant->sku];
        }

        return array_values($out);
    }

    public function label(ProductVariant $variant): string
    {
        $parts = array_filter([$variant->size, $variant->color]);

        return 'Variante «' . ($parts ? implode(' / ', $parts) : 'única') . '»';
    }
}
