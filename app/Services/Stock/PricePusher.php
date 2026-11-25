<?php

namespace App\Services\Stock;

use App\Models\ChannelListing;
use App\Services\Channels\ChannelManager;
use App\Services\Channels\FalabellaPublisher;
use App\Services\FalabellaRateLimitedException;
use Illuminate\Support\Collection;

/**
 * Envía a cada plataforma el precio que le corresponde. Precio de una publicación = el propio de esa
 * plataforma (`channel_listings.price`) o, si no tiene, el del sitio (`product_variants.sale_price`).
 *
 * Igual que el stock, se detecta por comparación con lo último enviado (`synced_price`): lo que falla se
 * reintenta solo. Protecciones antes de tocar un precio real:
 *  - un cambio mayor a `price.max_change_pct` queda retenido hasta que alguien lo confirme;
 *  - Mercado Libre: no se envía un precio bajo el mínimo de la categoría;
 *  - nunca se envía un precio menor o igual a 0.
 */
class PricePusher
{
    public function __construct(protected ChannelManager $channels)
    {
    }

    public function desired(ChannelListing $listing): int
    {
        return (int) ($listing->price ?? round((float) $listing->variant->sale_price));
    }

    /** Publicaciones cuyo precio en el canal no coincide con el que les corresponde. */
    public function pending(): Collection
    {
        return ChannelListing::query()
            ->whereIn('platform', config('stock.push_platforms'))
            ->whereNotNull('variant_id')
            ->whereNotNull('external_id')
            ->whereIn('status', StockPusher::PUSHABLE)
            ->with('variant')
            ->orderBy('id')
            ->get()
            ->filter(fn (ChannelListing $l) => $l->variant && $l->synced_price !== $this->desired($l))
            ->values();
    }

    /**
     * @return array{mercadolibre: array{pushed: int, failed: int, held: int}, falabella: array{pushed: int, failed: int, held: int, waiting: int}, pending: int}
     */
    public function run(?int $limit = null, bool $dryRun = false, ?Collection $only = null): array
    {
        $report = [
            'mercadolibre' => ['pushed' => 0, 'failed' => 0, 'held' => 0],
            'falabella' => ['pushed' => 0, 'failed' => 0, 'held' => 0, 'waiting' => 0],
            'pending' => 0,
        ];

        // $only: procesar solo esas publicaciones (p. ej. al confirmar un cambio retenido).
        $pending = ($only ?? $this->pending())->when($limit, fn ($c) => $c->take($limit));
        $report['pending'] = $pending->count();
        if ($dryRun) {
            return $report;
        }

        $ready = ['mercadolibre' => collect(), 'falabella' => collect()];
        foreach ($pending as $listing) {
            if ($this->guard($listing)) {
                $ready[$listing->platform]->push($listing);
            } else {
                $report[$listing->platform][$listing->price_held ? 'held' : 'failed']++;
            }
        }

        foreach ($ready['mercadolibre'] as $listing) {
            $this->pushMercadoLibre($listing, $report['mercadolibre']);
        }
        if ($ready['falabella']->isNotEmpty()) {
            $this->pushFalabella($ready['falabella'], $report['falabella']);
        }

        return $report;
    }

    /** @return bool true si el precio se puede enviar; si no, deja anotado por qué. */
    protected function guard(ChannelListing $listing): bool
    {
        $desired = $this->desired($listing);

        if ($desired <= 0) {
            return $this->block($listing, 'El precio debe ser mayor que 0.');
        }

        if ($listing->platform === 'mercadolibre' && ($categoryId = $listing->last_payload['category_id'] ?? null)) {
            try {
                $min = $this->channels->for('mercadolibre')->categoryRules((string) $categoryId)['min_price'] ?? null;
            } catch (\Throwable) {
                $min = null;   // si no se puede consultar, ML mismo rechazará un precio inválido
            }
            if ($min && $desired < $min) {
                return $this->block($listing, 'El precio ($' . number_format($desired, 0, ',', '.') . ') es menor que el mínimo de la categoría ($' . number_format($min, 0, ',', '.') . ').');
            }
        }

        $previous = $listing->synced_price;
        if ($previous && !$listing->price_confirmed) {
            $pct = abs($desired - $previous) / $previous * 100;
            if ($pct > config('price.max_change_pct')) {
                return $this->block(
                    $listing,
                    sprintf('Cambio de $%s a $%s (%d%%): confírmalo para enviarlo.', number_format($previous, 0, ',', '.'), number_format($desired, 0, ',', '.'), round($pct)),
                    held: true
                );
            }
        }

        return true;
    }

    protected function block(ChannelListing $listing, string $message, bool $held = false): bool
    {
        $listing->update(['price_error' => $message, 'price_held' => $held]);

        return false;
    }

    protected function pushMercadoLibre(ChannelListing $listing, array &$report): void
    {
        $price = $this->desired($listing);

        try {
            $result = $this->channels->for('mercadolibre')->updatePrice($listing, $price);
        } catch (\Throwable $e) {
            $listing->update(['price_error' => 'No se pudo conectar con Mercado Libre: ' . $e->getMessage()]);
            $report['failed']++;

            return;
        }

        if ($result->ok) {
            $this->markSynced($listing, $price);
            $report['pushed']++;
        } else {
            $listing->update(['price_error' => implode(' · ', $result->messages())]);
            $report['failed']++;
        }
    }

    protected function pushFalabella(Collection $listings, array &$report): void
    {
        /** @var FalabellaPublisher $channel */
        $channel = $this->channels->for('falabella');
        $batch = $listings->take(FalabellaPublisher::MAX_BATCH);
        $prices = $batch->mapWithKeys(fn ($l) => [$l->external_id => $this->desired($l)])->all();

        try {
            $result = $channel->updatePriceBatch($prices, $batch->pluck('id')->all());
        } catch (FalabellaRateLimitedException) {
            $report['waiting'] = $listings->count();

            return;
        } catch (\Throwable $e) {
            $listings->each(fn ($l) => $l->update(['price_error' => 'No se pudo enviar a Falabella: ' . $e->getMessage()]));
            $report['failed'] += $listings->count();

            return;
        }

        foreach ($batch as $l) {
            if ($result->ok) {
                $this->markSynced($l, $prices[$l->external_id]);
                $report['pushed']++;
            } else {
                $l->update(['price_error' => implode(' · ', $result->messages())]);
                $report['failed']++;
            }
        }
    }

    protected function markSynced(ChannelListing $listing, int $price): void
    {
        $listing->update([
            'synced_price' => $price, 'price_synced_at' => now(),
            'price_error' => null, 'price_held' => false, 'price_confirmed' => false,
        ]);
    }
}
