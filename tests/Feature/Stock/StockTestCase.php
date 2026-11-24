<?php

namespace Tests\Feature\Stock;

use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Sale;
use App\Models\StockLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

abstract class StockTestCase extends TestCase
{
    use RefreshDatabase;

    protected function variant(int $stock = 10, ?string $size = '3-6 meses', string $color = 'Blanco', ?string $sku = null, string $name = 'Body Algodón'): ProductVariant
    {
        $product = Product::firstOrCreate(
            ['source' => 'catalogo', 'name' => $name],
            ['slug' => str($name)->slug()->toString(), 'status' => 'active', 'price' => 0]
        );

        return $product->variants()->create([
            'size' => $size, 'color' => $color, 'sale_price' => 9990, 'stock' => $stock, 'sku' => $sku,
            'sort_order' => $product->variants()->count(),
        ]);
    }

    /** Enlace venta→variante creado hace un día (para que las órdenes de hoy cuenten). */
    protected function link(string $platform, string $externalId, ?ProductVariant $variant, string $size = '', string $color = '', ?Carbon $createdAt = null): StockLink
    {
        $link = StockLink::create([
            'platform' => $platform, 'external_id' => $externalId, 'size' => $size, 'color' => $color,
            'variant_id' => $variant?->id, 'source' => 'manual',
        ]);
        $link->forceFill(['created_at' => $createdAt ?? now()->subDay()])->save();

        return $link;
    }

    /**
     * Orden de un canal con sus líneas, tal como las deja un sync: un producto «sincronizado»
     * (source = canal, source_id = ID de la publicación) y una venta por línea.
     *
     * @param  array<int, array{id: string, qty?: int, size?: ?string, color?: ?string, name?: string, sku?: ?string}>  $lines
     */
    protected function order(string $platform, array $lines, string $status = 'paid', ?Carbon $at = null, float $total = 10000, float $refunded = 0, ?string $number = null): Order
    {
        static $seq = 0;

        $order = Order::create([
            'platform' => $platform, 'platform_order_id' => $number ?? 'T-' . ++$seq, 'status' => $status,
            'total' => $total, 'refunded_amount' => $refunded, 'currency' => 'CLP', 'ordered_at' => $at ?? now(),
        ]);

        foreach ($lines as $l) {
            $product = Product::updateOrCreate(
                ['source' => $platform, 'source_id' => $l['id']],
                ['name' => $l['name'] ?? 'Producto ' . $l['id'], 'sku' => $l['sku'] ?? null, 'price' => 0]
            );
            Sale::create([
                'order_id' => $order->id, 'product_id' => $product->id, 'variant_id' => null,
                'size' => $l['size'] ?? null, 'color' => $l['color'] ?? null,
                'quantity' => $l['qty'] ?? 1, 'unit_price' => 5000, 'sale_fee' => 0, 'total' => 5000 * ($l['qty'] ?? 1),
            ]);
        }

        return $order->fresh();
    }
}
