<?php

namespace App\Services\Publisher;

use App\Models\ChannelListing;
use App\Models\ListingDraft;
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
    const PLATFORMS = ['mercadolibre'];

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
        $already = count($built['items']) - count($pending);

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
