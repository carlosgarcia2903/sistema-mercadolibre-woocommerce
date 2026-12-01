<?php

namespace App\Services\Stock;

use App\Models\Order;
use App\Models\ProductVariant;
use App\Models\Sale;
use App\Models\StockLink;
use Illuminate\Support\Facades\DB;

/**
 * Asocia lo que se vendió en un canal con una variante del catálogo maestro.
 * Clave de una venta: (canal, ID de la publicación, talla, color). Un enlace con talla o color
 * vacío vale para «cualquiera»; entre varios enlaces gana el más específico.
 */
class StockLinker
{
    // Canales cuyos productos sincronizados llevan el ID de la publicación en products.source_id.
    const SYNCED_PLATFORMS = ['mercadolibre', 'falabella', 'paris', 'woocommerce'];

    /** @return array{platform: string, external_id: string, size: string, color: string}|null */
    public function keyFor(Order $order, Sale $sale): ?array
    {
        // En el POS la «publicación» es la propia variante del POS.
        $externalId = $order->platform === 'presencial'
            ? ($sale->variant_id ? (string) $sale->variant_id : null)
            : $sale->product?->source_id;

        if ($externalId === null || $externalId === '') {
            return null;
        }

        return [
            'platform' => $order->platform,
            'external_id' => (string) $externalId,
            'size' => $order->platform === 'presencial' ? '' : trim((string) $sale->size),
            'color' => $order->platform === 'presencial' ? '' : trim((string) $sale->color),
        ];
    }

    public function resolve(Order $order, Sale $sale): ?StockLink
    {
        // El sitio vende directamente variantes del catálogo maestro: no necesita enlace.
        if ($order->platform === 'web') {
            return $sale->variant_id ? (new StockLink())->forceFill(['variant_id' => $sale->variant_id, 'created_at' => '2000-01-01']) : null;
        }

        $key = $this->keyFor($order, $sale);

        return $key ? $this->resolveKey($key['platform'], $key['external_id'], $key['size'], $key['color']) : null;
    }

    public function resolveKey(string $platform, string $externalId, string $size = '', string $color = '', ?\Illuminate\Support\Collection $preloaded = null): ?StockLink
    {
        $size = mb_strtolower($size);
        $color = mb_strtolower($color);

        $links = $preloaded
            ? $preloaded->get($platform . '|' . $externalId, collect())
            : StockLink::where(['platform' => $platform, 'external_id' => $externalId])->get();

        return $links
            ->filter(fn (StockLink $l) => ($l->size === '' || mb_strtolower($l->size) === $size)
                && ($l->color === '' || mb_strtolower($l->color) === $color))
            ->sortByDesc(fn (StockLink $l) => ($l->size !== '' ? 2 : 0) + ($l->color !== '' ? 1 : 0))
            ->first();
    }

    /** Crea o actualiza un enlace. `variantId` null = ignorar ese producto (no toca el stock). */
    public function link(string $platform, string $externalId, string $size, string $color, ?int $variantId, string $source = 'manual'): StockLink
    {
        $link = StockLink::updateOrCreate(
            ['platform' => $platform, 'external_id' => $externalId, 'size' => trim($size), 'color' => trim($color)],
            ['variant_id' => $variantId, 'source' => $source],
        );

        // Un enlace cambiado empieza a regir desde ahora: el stock maestro ya refleja lo vendido antes.
        if (!$link->wasRecentlyCreated && $link->wasChanged('variant_id')) {
            $link->forceFill(['created_at' => now()])->save();
        }

        return $link;
    }

    /**
     * Enlaza por SKU los productos de los canales cuyo SKU coincide con el de UNA sola variante
     * del catálogo maestro. Los ambiguos (dos variantes con el mismo SKU) se dejan para hacerlo a mano.
     *
     * @return int enlaces creados
     */
    public function autoLinkBySku(): int
    {
        $bySku = ProductVariant::query()
            ->whereNotNull('sku')->where('sku', '!=', '')
            ->whereHas('product', fn ($q) => $q->where('source', 'catalogo'))
            ->get()
            ->groupBy(fn ($v) => mb_strtolower(trim($v->sku)));

        $created = 0;
        foreach ($this->unlinked(days: 365) as $row) {
            if ($row['platform'] === 'presencial') {
                continue;
            }
            // En Falabella y Paris el SKU del vendedor es el ID del producto sincronizado; products.sku trae el ShopSku propio de Falabella.
            $candidates = array_filter([$row['sku'], in_array($row['platform'], ['falabella', 'paris'], true) ? $row['external_id'] : null]);
            $matches = collect($candidates)->map(fn ($sku) => $bySku->get(mb_strtolower(trim((string) $sku))))->first(fn ($m) => $m && $m->count() === 1);
            if (!$matches) {
                continue;
            }
            $this->link($row['platform'], $row['external_id'], $row['size'], $row['color'], $matches->first()->id, 'sku');
            $created++;
        }

        return $created;
    }

    /**
     * Productos vendidos en los últimos días que todavía no tienen enlace (ni «ignorar»).
     *
     * @return array<int, array{platform: string, external_id: string, size: string, color: string, name: string, sku: ?string, units: int, sales: int, last_at: ?string}>
     */
    public function unlinked(int $days = 90): array
    {
        $sales = Sale::query()
            ->join('orders', 'orders.id', '=', 'sales.order_id')
            ->leftJoin('products', 'products.id', '=', 'sales.product_id')
            ->where('orders.ordered_at', '>=', now()->subDays($days))
            ->where('orders.platform', '!=', 'web')
            ->select([
                'orders.platform',
                'sales.variant_id',
                'products.source_id',
                'products.name',
                'products.sku',
                'sales.size',
                'sales.color',
                'sales.quantity',
                'orders.ordered_at',
            ])
            ->get();

        $groups = [];
        foreach ($sales as $s) {
            $presencial = $s->platform === 'presencial';
            $externalId = $presencial ? ($s->variant_id ? (string) $s->variant_id : null) : $s->source_id;
            if ($externalId === null || $externalId === '') {
                continue;
            }
            $size = $presencial ? '' : trim((string) $s->size);
            $color = $presencial ? '' : trim((string) $s->color);
            $key = implode('|', [$s->platform, $externalId, $size, $color]);

            $groups[$key] ??= [
                'platform' => $s->platform, 'external_id' => (string) $externalId, 'size' => $size, 'color' => $color,
                'name' => $s->name ?: 'Sin nombre', 'sku' => $s->sku, 'units' => 0, 'sales' => 0, 'last_at' => null,
            ];
            $groups[$key]['units'] += (int) $s->quantity;
            $groups[$key]['sales']++;
            $at = $s->ordered_at ? (string) $s->ordered_at : null;
            if ($at && (!$groups[$key]['last_at'] || $at > $groups[$key]['last_at'])) {
                $groups[$key]['last_at'] = $at;
            }
        }

        $links = StockLink::all()->groupBy(fn ($l) => $l->platform . '|' . $l->external_id);

        return collect($groups)
            ->reject(fn ($g) => $this->resolveKey($g['platform'], $g['external_id'], $g['size'], $g['color'], $links) !== null)
            ->sortByDesc('units')
            ->values()
            ->all();
    }
}
