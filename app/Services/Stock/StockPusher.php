<?php

namespace App\Services\Stock;

use App\Models\ChannelListing;
use App\Services\Channels\ChannelManager;
use App\Services\Channels\FalabellaPublisher;
use App\Services\Channels\MercadoLibrePublisher;
use App\Services\FalabellaRateLimitedException;

/**
 * Empuja el stock del catálogo maestro a las publicaciones de cada canal.
 *
 * Detecta lo pendiente comparando el stock que se debe ofrecer con el último valor enviado
 * (`synced_stock`): no depende de eventos, así que un envío que falló o se perdió se reintenta
 * solo en la pasada siguiente. Mercado Libre se actualiza publicación por publicación; Falabella
 * en UN solo feed por pasada (su API limita las llamadas).
 */
class StockPusher
{
    // Estados de una publicación a la que sí tiene sentido enviarle stock.
    const PUSHABLE = ['live', 'active', 'paused'];

    public function __construct(
        protected ChannelManager $channels,
        protected StockService $stock,
    ) {
    }

    /**
     * @return array{mercadolibre: array{pushed: int, failed: int}, falabella: array{pushed: int, failed: int, waiting: int}, pending: int}
     */
    public function run(?int $limit = null, bool $dryRun = false): array
    {
        $report = [
            'mercadolibre' => ['pushed' => 0, 'failed' => 0],
            'falabella' => ['pushed' => 0, 'failed' => 0, 'waiting' => 0],
            'pending' => 0,
        ];

        $pending = $this->pending()->when($limit, fn ($c) => $c->take($limit));
        $report['pending'] = $pending->count();
        if ($dryRun) {
            return $report;
        }

        foreach ($pending->where('platform', 'mercadolibre') as $listing) {
            $this->pushMercadoLibre($listing, $report['mercadolibre']);
        }

        $falabella = $pending->where('platform', 'falabella')->values();
        if ($falabella->isNotEmpty()) {
            $this->pushFalabella($falabella, $report['falabella']);
        }

        return $report;
    }

    /** Publicaciones cuyo stock en el canal no coincide con el que se debe ofrecer. */
    public function pending()
    {
        return ChannelListing::query()
            ->whereIn('platform', config('stock.push_platforms'))
            ->whereNotNull('variant_id')
            ->whereNotNull('external_id')
            ->whereIn('status', self::PUSHABLE)
            ->with('variant')
            ->orderBy('id')
            ->get()
            ->filter(fn (ChannelListing $l) => $l->variant && $l->synced_stock !== $this->stock->available($l->variant))
            ->values();
    }

    protected function pushMercadoLibre(ChannelListing $listing, array &$report): void
    {
        $quantity = $this->stock->available($listing->variant);

        try {
            $result = $this->channels->for('mercadolibre')->updateStock($listing, $quantity);
        } catch (\Throwable $e) {
            $listing->update(['stock_error' => 'No se pudo conectar con Mercado Libre: ' . $e->getMessage()]);
            $report['failed']++;

            return;
        }

        if ($result->ok) {
            $listing->update(['synced_stock' => $quantity, 'stock_synced_at' => now(), 'stock_error' => null]);
            $report['pushed']++;
        } else {
            $listing->update(['stock_error' => implode(' · ', $result->messages())]);
            $report['failed']++;
        }
    }

    protected function pushFalabella($listings, array &$report): void
    {
        /** @var FalabellaPublisher $channel */
        $channel = $this->channels->for('falabella');
        $batch = [];
        foreach ($listings->take(FalabellaPublisher::MAX_BATCH) as $l) {
            $batch[$l->external_id] = $this->stock->available($l->variant);
        }

        try {
            $result = $channel->updateStockBatch($batch, $listings->take(FalabellaPublisher::MAX_BATCH)->pluck('id')->all());
        } catch (FalabellaRateLimitedException) {
            $report['waiting'] = $listings->count();   // Falabella pidió esperar: se reintenta en la próxima pasada

            return;
        } catch (\Throwable $e) {
            $listings->each(fn ($l) => $l->update(['stock_error' => 'No se pudo enviar a Falabella: ' . $e->getMessage()]));
            $report['failed'] += $listings->count();

            return;
        }

        foreach ($listings->take(FalabellaPublisher::MAX_BATCH) as $l) {
            if ($result->ok) {
                $l->update(['synced_stock' => $batch[$l->external_id], 'stock_synced_at' => now(), 'stock_error' => null]);
                $report['pushed']++;
            } else {
                $l->update(['stock_error' => implode(' · ', $result->messages())]);
                $report['failed']++;
            }
        }
    }
}
