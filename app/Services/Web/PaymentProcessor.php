<?php

namespace App\Services\Web;

use App\Mail\PedidoWeb;
use App\Models\Order;
use App\Models\WebOrder;
use App\Services\Stock\StockOrderSync;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Aplica a una orden el estado de un pago leído de la API de Mercado Pago (nunca del navegador ni del
 * cuerpo del aviso). Es idempotente: aplicar el mismo pago varias veces deja el mismo resultado.
 */
class PaymentProcessor
{
    const OPEN = ['pending', 'in_process', 'authorized', 'in_mediation'];

    /** @return string qué pasó: ignored|mismatch|paid|pending|rejected|refunded|unchanged|review */
    public function apply(array $payment): string
    {
        $reference = (string) ($payment['external_reference'] ?? '');
        $id = (string) ($payment['id'] ?? '');
        if ($id === '' || !preg_match('/^WEB-\d+$/', $reference)) {
            return 'ignored';
        }

        [$result, $order, $alert] = DB::transaction(function () use ($payment, $reference, $id) {
            $order = Order::where('platform', 'web')->where('platform_order_id', $reference)->lockForUpdate()->first();
            $web = $order?->webOrder()->lockForUpdate()->first();
            if (!$order || !$web) {
                return ['ignored', null, null];
            }

            $status = (string) ($payment['status'] ?? '');
            $amount = (float) ($payment['transaction_amount'] ?? -1);
            $currency = (string) ($payment['currency_id'] ?? '');
            $isCurrent = $web->mp_payment_id === $id;
            $settled = in_array($order->status, [WebOrder::PAID, WebOrder::REFUNDED], true);

            // Otro intento sobre una orden ya pagada: nunca la cambia; si cobró, hay que devolverlo.
            if ($settled && !$isCurrent) {
                if ($status === 'approved' && (float) ($payment['transaction_amount_refunded'] ?? 0) < $amount) {
                    $note = "Pago duplicado {$id} por $ " . number_format($amount, 0, ',', '.') . ': revisar y devolver en Mercado Pago.';
                    if ($web->review_note !== $note) {
                        $web->update(['review_note' => $note]);

                        return ['review', $order, $note];
                    }
                }

                return ['unchanged', $order, null];
            }

            if (in_array($status, ['approved', 'refunded', 'charged_back', 'in_mediation'], true)
                && ($currency !== 'CLP' || (int) round($amount) !== (int) round($order->total))) {
                $note = "El pago {$id} no calza con la orden (monto {$amount} {$currency}, se esperaba " . (int) $order->total . ' CLP). No se marcó como pagada.';
                Log::warning($note, ['order' => $reference]);
                $changed = $web->review_note !== $note;
                $web->update(['review_note' => $note]);

                return ['mismatch', $order, $changed ? $note : null];
            }

            $detail = ['payment_status' => $status, 'payment_detail' => substr((string) ($payment['status_detail'] ?? ''), 0, 80)];

            if ($status === 'in_mediation') {
                if (!$isCurrent) {
                    return ['unchanged', $order, null];
                }
                $note = "El pago {$id} está en mediación (reclamo del comprador).";
                $changed = $web->review_note !== $note;
                $web->update($detail + ['review_note' => $note]);

                return ['review', $order, $changed ? $note : null];
            }

            if (in_array($status, ['approved', 'refunded', 'charged_back'], true)) {
                $refunded = $status === 'approved' ? min((float) ($payment['transaction_amount_refunded'] ?? 0), (float) $order->total) : (float) $order->total;
                $full = $refunded >= (float) $order->total;
                $fee = collect($payment['fee_details'] ?? [])->filter(fn ($f) => ($f['fee_payer'] ?? 'collector') === 'collector')->sum(fn ($f) => (float) ($f['amount'] ?? 0));
                if (!$fee) {
                    $fee = (float) $order->sale_fees;
                }
                $new = $full ? WebOrder::REFUNDED : WebOrder::PAID;
                $before = [$order->status, (float) $order->refunded_amount, (float) $order->sale_fees];
                $note = null;

                if (in_array($order->status, [WebOrder::EXPIRED, WebOrder::CANCELLED], true) && $new === WebOrder::PAID) {
                    $note = "Se pagó después de {$this->label($order->status)}: confirmar que se puede cumplir.";
                }
                if ($status === 'charged_back') {
                    $note = "Contracargo del pago {$id}.";
                }

                $order->update([
                    'status' => $new, 'refunded_amount' => $refunded, 'sale_fees' => round($fee),
                    'received_amount' => round((float) $order->total - $fee - (float) $order->shipping_cost),
                ]);
                $web->update($detail + [
                    'mp_payment_id' => $id,
                    'paid_at' => $web->paid_at ?? now(),
                ] + ($note ? ['review_note' => $note] : []));

                if ($before === [$new, (float) $refunded, (float) round($fee)]) {
                    return ['unchanged', $order, null];
                }

                return [$full ? 'refunded' : 'paid', $order, $note && $before[0] !== $new ? $note : null];
            }

            // Sin dinero todavía: solo afecta a órdenes que siguen esperando el pago.
            if (!in_array($order->status, [WebOrder::PENDING, WebOrder::REJECTED], true)) {
                return ['unchanged', $order, null];
            }
            if (in_array($status, ['pending', 'in_process', 'authorized'], true)) {
                $web->update($detail + ['mp_payment_id' => $id]);
                $order->update(['status' => WebOrder::PENDING]);

                return ['pending', $order, null];
            }
            if (in_array($status, ['rejected', 'cancelled'], true)) {
                // El rechazo de un intento viejo no pisa otro que sigue en curso.
                if (!$isCurrent && in_array($web->payment_status, self::OPEN, true)) {
                    return ['unchanged', $order, null];
                }
                $web->update($detail + ['mp_payment_id' => $id]);
                $order->update(['status' => WebOrder::REJECTED]);

                return ['rejected', $order, null];
            }

            return ['ignored', $order, null];
        });

        if ($order && in_array($result, ['paid', 'refunded'], true)) {
            StockOrderSync::applySafely($order->fresh());
        }
        if ($order && $order->status === WebOrder::PAID) {
            $this->notifyPaid($order->webOrder()->first());
        }
        if ($alert) {
            $this->mail((string) config('mail.orders_to'), new PedidoWeb($order->fresh(), 'review', $alert));
        }

        return $result;
    }

    /** Confirmación al cliente y aviso a la tienda, una sola vez; si el correo falla se reintenta al conciliar. */
    public function notifyPaid(WebOrder $web): void
    {
        $claimed = WebOrder::whereKey($web->id)->whereNull('paid_notified_at')->update(['paid_notified_at' => now()]);
        if (!$claimed) {
            return;
        }
        $order = $web->order;
        $ok = $this->mail($web->contact_email, new PedidoWeb($order, 'paid'));
        $this->mail((string) config('mail.orders_to'), new PedidoWeb($order, 'store'));
        if (!$ok) {
            WebOrder::whereKey($web->id)->update(['paid_notified_at' => null]);
        }
    }

    public function notifyDispatched(WebOrder $web): void
    {
        $claimed = WebOrder::whereKey($web->id)->whereNull('dispatch_notified_at')->update(['dispatch_notified_at' => now()]);
        if ($claimed && !$this->mail($web->contact_email, new PedidoWeb($web->order, 'dispatched'))) {
            WebOrder::whereKey($web->id)->update(['dispatch_notified_at' => null]);
        }
    }

    protected function label(string $status): string
    {
        return $status === WebOrder::EXPIRED ? 'expirar' : 'cancelarse';
    }

    protected function mail(string $to, PedidoWeb $mail): bool
    {
        try {
            Mail::to($to)->send($mail);

            return true;
        } catch (\Throwable $e) {
            Log::error('No se pudo enviar un correo de pedido web.', ['order' => $mail->order->platform_order_id, 'error' => $e->getMessage()]);

            return false;
        }
    }
}
