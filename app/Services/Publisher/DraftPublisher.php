<?php

namespace App\Services\Publisher;

use App\Models\ChannelListing;
use App\Models\ListingDraft;
use App\Models\Product;
use App\Services\Channels\ChannelManager;
use App\Services\Channels\MlItemBuilder;
use Illuminate\Validation\ValidationException;

/**
 * Publica un borrador APROBADO en un canal. Reglas que no se saltan:
 *  - el borrador debe seguir idéntico a lo aprobado (hash);
 *  - antes de crear nada se valida TODO con el canal: si una variante falla, no se publica ninguna;
 *  - es idempotente: una variante que ya tiene ID en el canal no se vuelve a crear.
 */
class DraftPublisher
{
    const PLATFORMS = ['mercadolibre', 'site'];

    public function __construct(
        protected CatalogMaterializer $materializer,
        protected MlItemBuilder $builder,
        protected ChannelManager $channels,
    ) {
    }

    /**
     * @return array{published: int, already: int, failed: int, errors: string[]}
     */
    public function publish(ListingDraft $draft, string $platform): array
    {
        if (!in_array($platform, self::PLATFORMS, true)) {
            throw new PublishBlockedException('Ese canal todavía no se puede publicar desde aquí.');
        }

        $this->assertApproved($draft);

        try {
            $product = $this->materializer->fromDraft($draft);
        } catch (ValidationException $e) {
            throw new PublishBlockedException($e->validator->errors()->first());
        }

        if ($platform === 'site') {
            return $this->publishToSite($product);
        }

        $built = $this->builder->build($draft, $product);
        if ($built['errors']) {
            throw new PublishBlockedException("No se publicó nada. Corrige esto y vuelve a intentar:\n- " . implode("\n- ", $built['errors']));
        }

        $listings = [];
        foreach ($product->variants as $variant) {
            $listings[$variant->id] = ChannelListing::firstOrCreate(
                ['product_id' => $product->id, 'variant_id' => $variant->id, 'platform' => $platform],
                ['status' => 'pending']
            );
        }

        $channel = $this->channels->for($platform);
        $pending = array_filter($built['items'], fn ($payload, $variantId) => !$listings[$variantId]->external_id, ARRAY_FILTER_USE_BOTH);
        $already = collect($listings)->filter(fn ($l) => $l->external_id)->count();

        // 1) Validar todo antes de crear nada.
        $problems = [];
        foreach ($pending as $variantId => $payload) {
            $result = $channel->validate($payload);
            if (!$result->ok) {
                $message = implode(' · ', $result->messages());
                $listings[$variantId]->update(['status' => 'error', 'last_error' => $message, 'last_payload' => $payload]);
                $problems[] = $this->builder->label($product->variants->firstWhere('id', $variantId)) . ': ' . $message;
            }
        }
        if ($problems) {
            throw new PublishBlockedException("Mercado Libre rechazó el borrador; no se publicó nada:\n- " . implode("\n- ", $problems));
        }

        // 2) Publicar de a una (el orden de las variantes se conserva).
        $published = 0;
        $errors = [];
        foreach ($pending as $variantId => $payload) {
            $result = $channel->publish($payload);

            if ($result->ok) {
                $listings[$variantId]->update([
                    'status' => ($result->status ?? 'active') === 'active' ? 'live' : $result->status,
                    'external_id' => $result->externalId,
                    'external_url' => $result->url,
                    'last_payload' => $payload,
                    'last_error' => $result->warnings ? implode(' · ', array_column($result->warnings, 'message')) : null,
                    'published_at' => now(),
                    // Precio propio solo si el dueño lo fijó; si no, esta publicación sigue al precio del sitio.
                    'price' => $this->ownPrice($draft, $product, $variantId),
                    'synced_price' => $payload['price'],
                    'price_synced_at' => now(),
                ]);
                $published++;
                continue;
            }

            $message = implode(' · ', $result->messages());
            $listings[$variantId]->update(['status' => 'error', 'last_error' => $message, 'last_payload' => $payload]);
            $errors[] = $this->builder->label($product->variants->firstWhere('id', $variantId)) . ': ' . $message;
        }

        return ['published' => $published, 'already' => $already, 'failed' => count($errors), 'errors' => $errors];
    }

    /**
     * El sitio lee el catálogo en vivo, así que publicar es dejar el producto activo con el
     * contenido aprobado (la materialización ya lo actualizó). Repetirlo actualiza la ficha.
     */
    protected function publishToSite(Product $product): array
    {
        $channel = $this->channels->for('site');
        $payload = ['product_id' => $product->id];

        $check = $channel->validate($payload);
        if (!$check->ok) {
            throw new PublishBlockedException("No se publicó en el sitio:\n- " . implode("\n- ", $check->messages()));
        }

        $listing = ChannelListing::firstOrNew(['product_id' => $product->id, 'platform' => 'site', 'variant_id' => null]);
        $wasLive = (bool) $listing->external_id;

        $result = $channel->publish($payload);
        $where = $result->url ?: $product->slug;

        $listing->fill([
            'status' => 'live',
            'external_id' => $result->externalId,
            'external_url' => $result->url,
            'last_payload' => $payload,
            'last_error' => $result->warnings ? implode(' · ', array_column($result->warnings, 'message')) : null,
            'published_at' => $listing->published_at ?? now(),
        ])->save();

        return [
            'published' => $wasLive ? 0 : 1,
            'already' => 0,
            'failed' => 0,
            'errors' => [],
            'summary' => ($wasLive ? 'Ficha del sitio actualizada: ' : 'Publicado en el sitio: ') . $where . '.'
                . ($result->warnings ? "\nAvisos:\n- " . implode("\n- ", array_column($result->warnings, 'message')) : ''),
        ];
    }

    protected function ownPrice(ListingDraft $draft, Product $product, int $variantId): ?int
    {
        $variant = $product->variants->firstWhere('id', $variantId);
        $draftVariant = $variant ? \App\Support\ChannelPrices::find($draft->payload['product']['variants'] ?? [], $variant->size, $variant->color) : null;

        return $draftVariant && \App\Support\ChannelPrices::hasOwn($draftVariant, 'mercadolibre')
            ? \App\Support\ChannelPrices::price($draftVariant, 'mercadolibre')
            : null;
    }

    protected function assertApproved(ListingDraft $draft): void
    {
        if ($draft->status !== 'approved') {
            throw new PublishBlockedException('El borrador no está aprobado.');
        }
        if (ListingDraft::hashOf($draft->payload) !== $draft->payload_hash) {
            throw new PublishBlockedException('El borrador cambió después de aprobarse: revísalo y apruébalo de nuevo.');
        }
    }
}
