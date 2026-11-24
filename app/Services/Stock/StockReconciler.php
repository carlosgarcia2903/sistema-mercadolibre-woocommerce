<?php

namespace App\Services\Stock;

use App\Models\ChannelListing;
use App\Models\ProductVariant;
use App\Services\Channels\ChannelManager;

/**
 * Pregunta a cada canal cuánto stock tiene realmente una variante y lo compara con el sistema.
 * Hoy solo Mercado Libre informa stock por la API; Falabella (GetStock) queda pendiente.
 */
class StockReconciler
{
    public function __construct(
        protected ChannelManager $channels,
        protected StockService $stock,
    ) {
    }

    /**
     * @return array<int, array{listing_id: int, platform: string, system: int, reported: ?int, ok: ?bool, note: ?string}>
     */
    public function check(ProductVariant $variant): array
    {
        $rows = [];

        foreach (ChannelListing::where('variant_id', $variant->id)->whereNotNull('external_id')->whereIn('platform', config('stock.push_platforms'))->get() as $listing) {
            $expected = $this->stock->available($variant);
            $row = ['listing_id' => $listing->id, 'platform' => $listing->platform, 'system' => $expected, 'reported' => null, 'ok' => null, 'note' => null];

            if ($listing->platform !== 'mercadolibre') {
                $row['note'] = 'Falabella no informa el stock por este medio todavía: revísalo en Seller Center.';
                $rows[] = $row;
                continue;
            }

            try {
                $status = $this->channels->for('mercadolibre')->status($listing);
            } catch (\Throwable $e) {
                $row['note'] = 'No se pudo consultar Mercado Libre.';
                $rows[] = $row;
                continue;
            }

            $reported = isset($status['stock']) ? (int) $status['stock'] : null;
            $listing->update(['reported_stock' => $reported, 'reported_at' => now()]);

            $row['reported'] = $reported;
            $row['ok'] = $reported === null ? null : $reported === $expected;
            $row['note'] = ($status['status'] ?? null) === 'not_found' ? 'La publicación ya no existe en Mercado Libre.' : null;
            $rows[] = $row;
        }

        return $rows;
    }
}
