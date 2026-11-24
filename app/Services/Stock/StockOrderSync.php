<?php

namespace App\Services\Stock;

use App\Models\Order;
use App\Models\StockMovement;

/**
 * Deja el stock maestro de acuerdo con el estado de una orden. Es idempotente y se puede llamar
 * cuantas veces haga falta (después de cada sincronización, al cambiar el estado, al cobrar en el POS):
 *
 *  - orden vigente  → descuenta una vez las unidades de cada variante enlazada;
 *  - orden cancelada/devuelta/fallida → devuelve lo que se había descontado (una sola vez).
 *
 * Reglas: solo cuentan los pedidos hechos DESPUÉS de crearse el enlace (el stock maestro ya refleja
 * lo vendido antes); sin enlace, o con enlace «ignorar», la venta no toca el stock; un reembolso
 * parcial no devuelve unidades (hay que revisar la mercadería).
 */
class StockOrderSync
{
    public function __construct(
        protected StockService $stock,
        protected StockLinker $linker,
    ) {
    }

    /** @return array{sold: int, restored: int, unlinked: int} unidades descontadas, devueltas y líneas sin enlace */
    public function apply(Order $order): array
    {
        $order->loadMissing('sales.product');

        $placedAt = $order->ordered_at ?? $order->created_at;
        $counted = $order->isCounted();
        $ref = "order:{$order->id}";
        $note = "Venta {$order->platform} #{$order->platform_order_id}";

        $lines = [];
        $unlinked = 0;
        foreach ($order->sales as $sale) {
            $link = $this->linker->resolve($order, $sale);
            if (!$link) {
                $unlinked++;
                continue;
            }
            if (!$link->variant_id || $placedAt->lt($link->created_at)) {
                continue;
            }
            $lines[$link->variant_id] = ($lines[$link->variant_id] ?? 0) + (int) $sale->quantity;
        }

        $sold = 0;
        $restored = 0;
        foreach ($lines as $variantId => $quantity) {
            $applied = StockMovement::where(['variant_id' => $variantId, 'reason' => 'sale', 'ref' => $ref])->first();

            if ($counted && !$applied) {
                $sold += abs($this->stock->adjust($variantId, -$quantity, 'sale', $ref, $note)->delta);
            } elseif (!$counted && $applied) {
                // Se devuelve lo que realmente se descontó (si hubo sobreventa, no se inventa stock).
                $movement = $this->stock->adjust($variantId, abs($applied->delta), 'cancel', $ref, "{$note} cancelada o devuelta");
                $restored += $movement->delta;
            }
        }

        return ['sold' => $sold, 'restored' => $restored, 'unlinked' => $unlinked];
    }

    /** Para llamarlo desde los syncs: un problema de stock nunca debe cortar la sincronización de órdenes. */
    public static function applySafely(Order $order): void
    {
        try {
            app(self::class)->apply($order);
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
