<?php

namespace App\Services\Stock;

use App\Models\ProductVariant;
use App\Models\StockMovement;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Único punto por donde cambia el stock de una variante del catálogo maestro. Cada cambio:
 *  - ocurre en una transacción con la fila de la variante bloqueada (dos ventas simultáneas de
 *    la última unidad se aplican una tras otra, nunca sobre el mismo valor);
 *  - deja un movimiento en la bitácora (stock_movements);
 *  - es idempotente cuando trae `ref` (la misma venta no descuenta dos veces).
 *
 * El stock nunca queda negativo. Una VENTA que supera lo disponible (sobreventa real: un canal
 * vendió algo que ya no había) se aplica hasta 0 y lo que faltó queda anotado en el movimiento;
 * un ajuste MANUAL que dejaría negativo se rechaza.
 */
class StockService
{
    public function adjust(
        ProductVariant|int $variant,
        int $delta,
        string $reason,
        ?string $ref = null,
        ?string $note = null,
        ?int $userId = null,
        array $meta = [],
    ): StockMovement {
        $variantId = $variant instanceof ProductVariant ? $variant->id : $variant;

        return DB::transaction(function () use ($variantId, $delta, $reason, $ref, $note, $userId, $meta) {
            $row = ProductVariant::query()->whereKey($variantId)->lockForUpdate()->firstOrFail();

            if ($ref !== null) {
                $existing = StockMovement::where(['variant_id' => $variantId, 'reason' => $reason, 'ref' => $ref])->first();
                if ($existing) {
                    return $existing;
                }
            }

            $current = (int) $row->stock;
            $applied = $delta;

            if ($current + $delta < 0) {
                if ($reason !== 'sale') {
                    throw ValidationException::withMessages([
                        'stock' => "El stock no puede quedar negativo (hay {$current} y se intentó restar " . abs($delta) . ').',
                    ]);
                }
                $applied = -$current;
                $meta['oversold'] = abs($delta) - $current;
            }

            $row->update(['stock' => $current + $applied]);

            return StockMovement::create([
                'variant_id' => $variantId,
                'delta' => $applied,
                'stock_after' => $current + $applied,
                'reason' => $reason,
                'ref' => $ref,
                'note' => $note,
                'meta' => ($meta + ['requested' => $delta]) ?: null,
                'user_id' => $userId,
                'created_at' => now(),
            ]);
        });
    }

    /** Fija el stock a un valor exacto (conteo físico): registra la diferencia como un ajuste manual. */
    public function set(ProductVariant|int $variant, int $quantity, ?string $note = null, ?int $userId = null): ?StockMovement
    {
        if ($quantity < 0) {
            throw ValidationException::withMessages(['stock' => 'El stock no puede ser negativo.']);
        }

        return DB::transaction(function () use ($variant, $quantity, $note, $userId) {
            $id = $variant instanceof ProductVariant ? $variant->id : $variant;
            $current = (int) ProductVariant::query()->whereKey($id)->lockForUpdate()->value('stock');

            return $quantity === $current
                ? null
                : $this->adjust($id, $quantity - $current, 'manual', null, $note ?: "Conteo: de {$current} a {$quantity}", $userId);
        });
    }

    /** Stock que se ofrece a los canales (descuenta el colchón de seguridad). */
    public function available(ProductVariant $variant): int
    {
        return max(0, (int) $variant->stock - (int) config('stock.safety_buffer'));
    }
}
