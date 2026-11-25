<?php

namespace App\Services\Channels;

use App\Models\ChannelFeed;
use App\Models\ChannelListing;
use App\Services\FalabellaApiException;
use App\Services\FalabellaService;

/**
 * Adaptador de Falabella Seller Center (Chile).
 *
 * Falabella no tiene «validar sin publicar»: validate() revisa en local todo lo que la
 * documentación exige (categoría hoja, marca existente, atributos obligatorios, medidas del
 * paquete, fotos, descripción…) y publish() envía ProductCreate; el resultado llega después
 * como un feed que sigue FalabellaFeedTracker (y las fotos salen en un segundo feed Image).
 *
 * El payload de validate()/publish() es:
 *  ['products' => [spec…], 'images' => [sku => [url…]], 'listing_ids' => [id…]]
 * (la spec de cada producto está en FalabellaXmlBuilder::products()).
 */
class FalabellaPublisher implements ChannelPublisher
{
    const MAX_IMAGES = 8;
    const MIN_DESCRIPTION = 6;
    const MAX_DESCRIPTION = 25000;
    const MAX_BATCH = 500;

    public function __construct(
        protected FalabellaService $api,
        protected FalabellaCatalog $catalog,
        protected FalabellaXmlBuilder $xml,
        protected FalabellaFeedTracker $tracker,
    ) {
    }

    public function platform(): string
    {
        return 'falabella';
    }

    public function suggestCategories(string $query, int $limit = 5): array
    {
        return $this->catalog->search($query, $limit);
    }

    public function attributes(string $categoryId): array
    {
        return $this->catalog->attributes($categoryId);
    }

    public function categoryRules(string $categoryId): array
    {
        $leaf = $this->catalog->leaf($categoryId);
        if (!$leaf) {
            throw new \InvalidArgumentException("La categoría {$categoryId} no existe o no es una hoja (Falabella solo publica en el último nivel).");
        }

        $condition = collect($this->catalog->attributes($categoryId))->firstWhere('id', 'ConditionType');

        return [
            'id' => $leaf['id'],
            'name' => $leaf['name'],
            'path' => $leaf['path'],
            'attribute_set_id' => $leaf['attribute_set_id'],
            'max_title_length' => null, // la documentación no fija un largo máximo del nombre
            'min_price' => null,
            'max_pictures' => self::MAX_IMAGES,
            'image_min_side' => 500,
            'image_max_side' => 2000,
            'min_description_length' => self::MIN_DESCRIPTION,
            'max_description_length' => self::MAX_DESCRIPTION,
            'conditions' => array_column($condition['values'] ?? [], 'name') ?: ['Nuevo'],
            'listing_allowed' => true,
            'supports_variations' => $this->catalog->supportsVariations($categoryId),
        ];
    }

    public function validate(array $payload): ChannelResult
    {
        $errors = [];
        $warnings = [];
        $products = (array) ($payload['products'] ?? []);
        $images = (array) ($payload['images'] ?? []);

        if (!$products) {
            return $this->result(false, [$this->issue('products', 'No hay productos para publicar.')]);
        }
        if (count($products) > self::MAX_BATCH) {
            $errors[] = $this->issue('products', 'Falabella recomienda lotes de hasta ' . self::MAX_BATCH . ' productos.');
        }

        $seen = [];
        $perCategory = [];
        foreach ($products as $i => $p) {
            $label = 'Producto «' . ($p['seller_sku'] ?? '#' . ($i + 1)) . '»';
            $sku = (string) ($p['seller_sku'] ?? '');

            if ($sku === '') {
                $errors[] = $this->issue('seller_sku', "{$label}: falta el SKU del vendedor.");
            } elseif (isset($seen[$sku])) {
                $errors[] = $this->issue('seller_sku', "{$label}: el SKU está repetido.");
            }
            $seen[$sku] = true;

            if (trim((string) ($p['name'] ?? '')) === '') {
                $errors[] = $this->issue('name', "{$label}: falta el nombre.");
            }

            $description = (string) ($p['description'] ?? '');
            $len = mb_strlen($description);
            if ($len < self::MIN_DESCRIPTION || $len > self::MAX_DESCRIPTION) {
                $errors[] = $this->issue('description', "{$label}: la descripción debe tener entre " . self::MIN_DESCRIPTION . ' y ' . number_format(self::MAX_DESCRIPTION, 0, ',', '.') . " caracteres (tiene {$len}).");
            }

            if (($p['price'] ?? 0) <= 0) {
                $errors[] = $this->issue('price', "{$label}: falta el precio.");
            }
            if (($p['stock'] ?? -1) < 0) {
                $errors[] = $this->issue('stock', "{$label}: falta el stock.");
            }
            foreach (['height' => 'alto', 'width' => 'ancho', 'length' => 'largo', 'weight' => 'peso'] as $key => $name) {
                if (($p['package'][$key] ?? 0) <= 0) {
                    $errors[] = $this->issue("package.{$key}", "{$label}: falta el {$name} del paquete (Falabella lo exige: alto, ancho y largo en cm, peso en kg).");
                }
            }
            if (!empty($p['ean']) && !preg_match('/^\d{8,14}$/', (string) $p['ean'])) {
                $errors[] = $this->issue('ean', "{$label}: el código de barras debe tener entre 8 y 14 dígitos.");
            }

            $this->brand($p, $label, $errors);

            $photos = (array) ($images[$sku] ?? []);
            if (!$photos) {
                $errors[] = $this->issue('images', "{$label}: necesita al menos una foto.");
            } elseif (count($photos) > self::MAX_IMAGES) {
                $errors[] = $this->issue('images', "{$label}: Falabella admite hasta " . self::MAX_IMAGES . ' fotos.');
            }
            foreach ($photos as $url) {
                if (!$this->isPublicUrl((string) $url)) {
                    $errors[] = $this->issue('images', "{$label}: Falabella descarga las fotos por URL y «{$url}» no es una dirección pública (https). En local no se puede publicar en Falabella.");
                    break;
                }
            }

            $categoryId = (string) ($p['category_id'] ?? '');
            $perCategory[$categoryId][] = $p;
        }

        foreach ($perCategory as $categoryId => $group) {
            $this->category((string) $categoryId, $group, $errors, $warnings);
        }

        return $this->result(!$errors, $errors, $warnings);
    }

    public function publish(array $payload): ChannelResult
    {
        $check = $this->validate($payload);
        if (!$check->ok) {
            return $check;
        }

        try {
            $feedId = $this->api->productCreate($this->xml->products($payload['products']));
        } catch (FalabellaApiException $e) {
            return $this->result(false, [$this->issue('api', $e->getMessage())], $check->warnings);
        }

        // Las fotos se envían cuando el feed de creación termina bien (ver FalabellaFeedTracker).
        $this->tracker->track($feedId, 'ProductCreate', (array) ($payload['listing_ids'] ?? []), ['images' => (array) $payload['images']]);

        return new ChannelResult(true, [], $check->warnings, $feedId, null, 'queued', ['feed_id' => $feedId]);
    }

    public function updateStock(ChannelListing $listing, int $quantity): ChannelResult
    {
        return $this->updateStockBatch([$this->sku($listing) => $quantity], [$listing->id]);
    }

    /**
     * Un solo feed para muchos SKU (Falabella recomienda lotes de hasta 500 y limita las llamadas).
     *
     * @param  array<string, int>  $skuToQuantity
     * @param  int[]  $listingIds
     */
    public function updateStockBatch(array $skuToQuantity, array $listingIds = []): ChannelResult
    {
        return $this->submit('UpdateStock', fn () => $this->api->updateStock($this->xml->stock(array_slice($skuToQuantity, 0, self::MAX_BATCH, true))), $listingIds);
    }

    /**
     * Un solo feed de precios para muchos SKU.
     *
     * @param  array<string, int|float>  $skuToPrice
     * @param  int[]  $listingIds
     */
    public function updatePriceBatch(array $skuToPrice, array $listingIds = []): ChannelResult
    {
        return $this->submit('ProductUpdate', fn () => $this->api->productUpdate(
            $this->xml->prices(array_slice($skuToPrice, 0, self::MAX_BATCH, true), (string) config('services.falabella.operator_code'))
        ), $listingIds);
    }

    public function updatePrice(ChannelListing $listing, float $price): ChannelResult
    {
        return $this->submit('ProductUpdate', fn () => $this->api->productUpdate(
            $this->xml->prices([$this->sku($listing) => $price], (string) config('services.falabella.operator_code'))
        ), [$listing->id]);
    }

    public function status(ChannelListing $listing): array
    {
        $feed = ChannelFeed::where('platform', 'falabella')->latest('id')->get()
            ->first(fn ($f) => in_array($listing->id, (array) $f->listing_ids, true));

        return [
            'status' => $listing->status,
            'url' => $listing->external_url,
            'stock' => null,
            'price' => null,
            'feed' => $feed ? [
                'id' => $feed->feed_id, 'action' => $feed->action, 'status' => $feed->status,
                'failed' => $feed->failed_records, 'errors' => $feed->errors,
            ] : null,
        ];
    }

    // ---- validación ----

    protected function brand(array $p, string $label, array &$errors): void
    {
        $name = trim((string) ($p['brand'] ?? ''));
        if ($name === '') {
            $errors[] = $this->issue('brand', "{$label}: falta la marca.");
        } elseif (!$this->catalog->brand($name)) {
            $errors[] = $this->issue('brand', "{$label}: la marca «{$name}» no existe en Falabella. Usa una marca existente (por ejemplo «GENERICO») o pide a Falabella que la cree.");
        }
    }

    protected function category(string $categoryId, array $group, array &$errors, array &$warnings): void
    {
        $leaf = $categoryId !== '' ? $this->catalog->leaf($categoryId) : null;
        if (!$leaf) {
            $errors[] = $this->issue('category_id', "La categoría «{$categoryId}» no existe o no es una hoja: Falabella solo permite publicar en el último nivel.");

            return;
        }

        $attributes = collect($this->catalog->attributes($categoryId))->keyBy('id');
        $condition = $attributes->get('ConditionType');

        foreach ($group as $p) {
            $label = 'Producto «' . ($p['seller_sku'] ?? '?') . '»';
            $given = array_merge((array) ($p['attributes'] ?? []), (array) ($p['variation_attributes'] ?? []));

            foreach ($attributes as $id => $def) {
                if ($def['required'] && $def['editable'] && !isset($given[$id])) {
                    $errors[] = $this->issue($id, "{$label}: falta el atributo obligatorio «{$def['name']}» ({$id}).");
                }
            }
            foreach ($given as $id => $value) {
                $def = $attributes->get($id);
                if (!$def) {
                    $errors[] = $this->issue($id, "{$label}: el atributo «{$id}» no existe en la categoría {$leaf['name']}.");
                } elseif ($def['type'] === 'list' && $def['values'] && !in_array($value, array_column($def['values'], 'name'), true)) {
                    $errors[] = $this->issue($id, "{$label}: «{$value}» no es un valor permitido de «{$def['name']}».");
                }
            }

            $conditions = array_column($condition['values'] ?? [], 'name');
            if ($conditions && !in_array($p['condition'] ?? 'Nuevo', $conditions, true)) {
                $errors[] = $this->issue('condition', "{$label}: la condición debe ser una de: " . implode(', ', $conditions) . '.');
            }
        }

        $parents = collect($group)->filter(fn ($p) => !empty($p['parent_sku']))->groupBy('parent_sku');
        if ($parents->contains(fn ($g) => $g->count() > 1) && !$this->catalog->supportsVariations($categoryId)) {
            $errors[] = $this->issue('variations', "La categoría «{$leaf['name']}» no admite variaciones en un mismo producto (tiene el atributo Variation): publica cada talla/color como un producto aparte.");
        }
    }

    protected function isPublicUrl(string $url): bool
    {
        $parts = parse_url($url);
        $host = (string) ($parts['host'] ?? '');

        return ($parts['scheme'] ?? '') === 'https'
            && $host !== ''
            && !preg_match(MlPictureResolver::LOCAL_HOSTS, $host);
    }

    // ---- utilidades ----

    protected function submit(string $action, callable $send, array $listingIds): ChannelResult
    {
        try {
            $feedId = $send();
        } catch (FalabellaApiException $e) {
            return $this->result(false, [$this->issue('api', $e->getMessage())]);
        }

        $this->tracker->track($feedId, $action, $listingIds);

        return new ChannelResult(true, [], [], $feedId, null, 'queued', ['feed_id' => $feedId]);
    }

    protected function sku(ChannelListing $listing): string
    {
        if (!$listing->external_id) {
            throw new \InvalidArgumentException('La publicación aún no tiene SKU en Falabella.');
        }

        return $listing->external_id;
    }

    protected function result(bool $ok, array $errors = [], array $warnings = []): ChannelResult
    {
        return new ChannelResult($ok, $errors, $warnings);
    }

    protected function issue(string $field, string $message): array
    {
        return ['code' => $field, 'field' => $field, 'message' => $message];
    }
}
