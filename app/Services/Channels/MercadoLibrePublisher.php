<?php

namespace App\Services\Channels;

use App\Models\ChannelListing;
use App\Services\MercadoLibreService;
use Illuminate\Http\Client\Response;

/**
 * Adaptador de Mercado Libre Chile (MLC).
 *
 * En MLC el ítem se publica con `family_name` en vez de `title` y NO admite
 * `variations`: cada combinación talla+color es un ítem propio (verificado contra
 * `POST /items/validate` real, ver documentacion/plan-publicador-ia.md §9). El
 * `payload` que reciben validate()/publish() es el cuerpo de ese ítem; la clave
 * opcional `description` (texto plano) se publica aparte en
 * `/items/{id}/description` y no viaja en el cuerpo.
 */
class MercadoLibrePublisher implements ChannelPublisher
{
    public function __construct(
        protected MercadoLibreService $ml,
        protected CatalogCache $cache,
        protected MercadoLibreErrorTranslator $translator,
    ) {
    }

    public function platform(): string
    {
        return 'mercadolibre';
    }

    public function suggestCategories(string $query, int $limit = 5): array
    {
        return collect($this->ml->domainDiscovery($query, $limit))
            ->map(fn ($r) => [
                'id' => (string) $r['category_id'],
                'name' => (string) ($r['category_name'] ?? ''),
                'path' => trim(($r['domain_name'] ?? '') . ' · ' . ($r['category_name'] ?? ''), ' ·'),
            ])
            ->values()
            ->all();
    }

    public function attributes(string $categoryId): array
    {
        $raw = $this->cache->remember(
            $this->platform(), 'attributes', $categoryId, CatalogCache::TTL_ATTRIBUTES_MINUTES,
            fn () => $this->ml->getCategoryAttributes($categoryId)
        );

        return collect($raw)->map(function ($a) {
            $tags = array_keys(array_filter((array) ($a['tags'] ?? [])));
            $has = fn (string $t) => in_array($t, $tags, true);
            // `read_only` = lo fija ML y no se puede enviar. `hidden` solo significa que la
            // interfaz de ML no lo muestra por defecto (ej. EMPTY_GTIN_REASON, SELLER_SKU): sí se envía.

            return [
                'id' => (string) $a['id'],
                'name' => (string) ($a['name'] ?? $a['id']),
                'type' => (string) ($a['value_type'] ?? 'string'),
                'required' => $has('required'),
                'conditional_required' => $has('conditional_required'),
                'fixed' => $has('fixed'),
                'editable' => !$has('read_only'),
                'hidden' => $has('hidden'),
                'allow_variations' => $has('allow_variations'),
                'max_length' => isset($a['value_max_length']) ? (int) $a['value_max_length'] : null,
                'values' => collect($a['values'] ?? [])
                    ->map(fn ($v) => ['id' => (string) $v['id'], 'name' => (string) $v['name']])
                    ->values()->all(),
                'hint' => $a['hint'] ?? null,
            ];
        })->values()->all();
    }

    public function categoryRules(string $categoryId): array
    {
        $category = $this->cache->remember(
            $this->platform(), 'category', $categoryId, CatalogCache::TTL_CATEGORY_MINUTES,
            fn () => $this->ml->getCategory($categoryId)
        );

        $s = $category['settings'] ?? [];

        return [
            'id' => $categoryId,
            'name' => $category['name'] ?? null,
            'path' => collect($category['path_from_root'] ?? [])->pluck('name')->implode(' > '),
            'max_title_length' => $s['max_title_length'] ?? 60,
            'min_price' => $s['minimum_price'] ?? null,
            'max_pictures' => $s['max_pictures_per_item'] ?? 12,
            'max_description_length' => $s['max_description_length'] ?? null,
            'conditions' => $s['item_conditions'] ?? ['new'],
            'listing_allowed' => $s['listing_allowed'] ?? true,
        ];
    }

    public function validate(array $payload): ChannelResult
    {
        unset($payload['description']);

        return $this->toResult($this->ml->validateItem($payload));
    }

    public function publish(array $payload): ChannelResult
    {
        $description = isset($payload['description']) ? trim((string) $payload['description']) : '';
        unset($payload['description']);

        $result = $this->toResult($this->ml->createItem($payload));
        if (!$result->ok || !$result->externalId || $description === '') {
            return $result;
        }

        // El ítem ya existe: si falla la descripción no se pierde la publicación, se avisa.
        $desc = $this->ml->setItemDescription($result->externalId, $description);
        if ($desc->successful()) {
            return $result;
        }

        $translated = $this->translator->translate($desc->json());
        $warning = ['code' => 'description_failed', 'field' => 'description',
            'message' => 'El ítem se publicó, pero la descripción no se pudo guardar: ' . ($translated['errors'][0]['message'] ?? "HTTP {$desc->status()}")];

        return new ChannelResult(true, [], array_merge($result->warnings, [$warning]), $result->externalId, $result->url, $result->status, $result->raw);
    }

    public function updateStock(ChannelListing $listing, int $quantity): ChannelResult
    {
        return $this->toResult($this->ml->updateItem($this->itemId($listing), ['available_quantity' => max(0, $quantity)]));
    }

    public function updatePrice(ChannelListing $listing, float $price): ChannelResult
    {
        return $this->toResult($this->ml->updateItem($this->itemId($listing), ['price' => (int) round($price)]));
    }

    public function status(ChannelListing $listing): array
    {
        $item = $this->ml->getItem($this->itemId($listing));

        if (!$item) {
            return ['status' => 'not_found', 'url' => null, 'stock' => null, 'price' => null];
        }

        return [
            'status' => $item['status'] ?? null,
            'sub_status' => $item['sub_status'] ?? [],
            'url' => $item['permalink'] ?? null,
            'stock' => $item['available_quantity'] ?? null,
            'price' => $item['price'] ?? null,
        ];
    }

    protected function itemId(ChannelListing $listing): string
    {
        if (!$listing->external_id) {
            throw new \InvalidArgumentException('La publicación aún no tiene ID en Mercado Libre.');
        }

        return $listing->external_id;
    }

    /**
     * ML responde 2xx cuando todo está bien y 400 con `cause[]` cuando no. Un 400
     * con solo advertencias (`type: warning`) cuenta como correcto.
     */
    protected function toResult(Response $response): ChannelResult
    {
        $body = $response->json();
        $translated = $this->translator->translate(is_array($body) ? $body : null);

        if ($response->successful()) {
            return new ChannelResult(
                true, [], $translated['warnings'],
                isset($body['id']) ? (string) $body['id'] : null,
                $body['permalink'] ?? null,
                $body['status'] ?? null,
                is_array($body) ? $body : [],
            );
        }

        $errors = $translated['errors'];
        if (!$errors) {
            $errors[] = [
                'code' => 'http_' . $response->status(),
                'field' => null,
                'message' => "Mercado Libre respondió HTTP {$response->status()} sin detalle.",
            ];
        }

        return new ChannelResult(false, $errors, $translated['warnings'], null, null, null, is_array($body) ? $body : []);
    }
}
