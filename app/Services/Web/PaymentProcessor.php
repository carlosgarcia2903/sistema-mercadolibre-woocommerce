<?php

namespace App\Services\Web;

use App\Mail\PedidoWeb;
use App\Models\Order;
use App\Models\WebOrder;
use App\Models\WebpayTransaction;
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
                    'mp_payment_id' => $id, 'payment_gateway' => 'mercadopago',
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

        return $this->finish($result, $order, $alert);
    }

    /** Lo que sigue a aplicar un pago (stock, correos), fuera de la transacción. */
    protected function finish(string $result, ?Order $order, ?string $alert): string
    {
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

    /**
     * Aplica a una orden el resultado de un intento de Webpay Plus, leído de la respuesta de Transbank
     * (commit o consulta de estado). Idempotente. Un pago aprobado exige status AUTHORIZED y response_code 0.
     *
     * @return string ignored|paid|rejected|unchanged|mismatch|review
     */
    public function applyWebpay(WebpayTransaction $tx, array $res): string
    {
        [$result, $order, $alert] = DB::transaction(function () use ($tx, $res) {
            $web = WebOrder::whereKey($tx->web_order_id)->lockForUpdate()->first();
            $order = $web ? Order::whereKey($web->order_id)->lockForUpdate()->first() : null;
            $tx = WebpayTransaction::whereKey($tx->id)->lockForUpdate()->first();
            if (!$order || !$tx) {
                return ['ignored', null, null];
            }

            $status = strtoupper((string) ($res['status'] ?? ''));
            $amount = (int) round((float) ($res['amount'] ?? -1));
            $approved = $status === 'AUTHORIZED' && (string) ($res['response_code'] ?? '') === '0';
            $data = array_intersect_key($res, array_flip([
                'status', 'response_code', 'authorization_code', 'payment_type_code', 'installments_number', 'amount',
                'transaction_date', 'accounting_date',
            ])) + ['card_last4' => substr((string) data_get($res, 'card_detail.card_number', ''), -4)];
            $settled = in_array($order->status, [WebOrder::PAID, WebOrder::REFUNDED], true);

            if ($status === 'INITIALIZED' || $status === '') {
                return ['unchanged', $order, null];
            }

            // Ya devuelta (total o parcialmente), p. ej. desde el portal de Transbank: no es un rechazo.
            if (in_array($status, ['REVERSED', 'NULLIFIED', 'PARTIALLY_NULLIFIED'], true)) {
                if ($tx->status !== 'authorized') {
                    return ['unchanged', $order, null];
                }

                return [$this->setWebpayRefunded($order, $this->webpayRefundedAmount($res, (int) $tx->amount)), $order, null];
            }

            if ($approved) {
                if ($tx->status === 'authorized') {
                    return ['unchanged', $order, null];
                }
                $tx->update(['status' => 'authorized', 'data' => $data, 'committed_at' => $tx->committed_at ?? now()]);

                if ($settled) {
                    $note = "Pago Webpay duplicado ({$tx->buy_order}) por $ " . number_format($amount, 0, ',', '.') . ': revisar y anular en Transbank.';
                    $web->update(['review_note' => $note]);

                    return ['review', $order, $note];
                }
                if ($amount !== (int) round($order->total)) {
                    $note = "El pago Webpay {$tx->buy_order} no calza con la orden (monto {$amount}, se esperaba " . (int) $order->total . '). No se marcó como pagada.';
                    Log::warning($note, ['order' => $order->platform_order_id]);
                    $web->update(['review_note' => $note]);

                    return ['mismatch', $order, $note];
                }

                $note = in_array($order->status, [WebOrder::EXPIRED, WebOrder::CANCELLED], true)
                    ? "Se pagó después de {$this->label($order->status)}: confirmar que se puede cumplir." : null;
                $fee = round((float) $order->total * (float) config('webpay.fee_percent') / 100);
                $order->update([
                    'status' => WebOrder::PAID, 'sale_fees' => $fee,
                    'received_amount' => round((float) $order->total - $fee - (float) $order->shipping_cost),
                ]);
                $web->update([
                    'payment_gateway' => 'webpay', 'payment_status' => 'authorized', 'payment_detail' => $this->webpayDetail($data),
                    'paid_at' => $web->paid_at ?? now(),
                ] + ($note ? ['review_note' => $note] : []));

                return ['paid', $order, $note];
            }

            // Rechazada (FAILED) o anulada: sin dinero. Solo afecta a órdenes que siguen esperando el pago.
            $tx->update(['status' => 'failed', 'data' => $data, 'committed_at' => $tx->committed_at ?? now()]);
            if (!in_array($order->status, [WebOrder::PENDING, WebOrder::REJECTED], true)) {
                return ['unchanged', $order, null];
            }
            // El rechazo de un intento viejo no pisa otro que sigue en curso.
            $otherOpen = $web->webpayTransactions()->where('id', '!=', $tx->id)->where('status', 'created')
                ->where('created_at', '>', now()->subMinutes(8))->exists();
            if ($otherOpen) {
                return ['unchanged', $order, null];
            }
            $web->update(['payment_gateway' => 'webpay', 'payment_status' => 'failed', 'payment_detail' => $this->webpayDetail($data)]);
            $order->update(['status' => WebOrder::REJECTED]);

            return ['rejected', $order, null];
        });

        return $this->finish($result, $order, $alert);
    }

    /** Cuánto se ha devuelto en total según Transbank: monto menos saldo, o todo si se reversó. */
    public function webpayRefundedAmount(array $res, int $amount): int
    {
        if (isset($res['balance'])) {
            return max(0, $amount - (int) round((float) $res['balance']));
        }

        return strtoupper((string) ($res['status'] ?? $res['type'] ?? '')) === 'REVERSED' ? $amount : 0;
    }

    /** Registra lo devuelto de un pago Webpay; con devolución total la orden queda reembolsada y vuelve el stock. */
    public function applyWebpayRefund(Order $order, int $refunded): string
    {
        $result = DB::transaction(fn () => $this->setWebpayRefunded(Order::whereKey($order->id)->lockForUpdate()->first(), $refunded));

        return $this->finish($result, $order->fresh(), null);
    }

    /** Nunca reduce lo ya devuelto ni supera el total (idempotente). */
    protected function setWebpayRefunded(Order $order, int $refunded): string
    {
        $new = min(max((int) round($order->refunded_amount), $refunded), (int) round($order->total));
        if ($new === (int) round($order->refunded_amount)) {
            return 'unchanged';
        }
        $full = $new >= (int) round($order->total);
        $order->update(['refunded_amount' => $new] + ($full ? ['status' => WebOrder::REFUNDED] : []));

        return $full ? 'refunded' : 'partial';
    }

    protected function webpayDetail(array $data): string
    {
        $type = strtoupper((string) ($data['payment_type_code'] ?? ''));
        $installments = (int) ($data['installments_number'] ?? 0);
        $label = match (true) {
            $type === 'VD' => 'Débito',
            $type === 'VP' => 'Prepago',
            $type === 'VN' || $installments <= 1 => 'Crédito',
            default => "Crédito en {$installments} cuotas",
        };
        $parts = [$label];
        if (!empty($data['card_last4'])) {
            $parts[] = '****' . $data['card_last4'];
        }
        if (!empty($data['authorization_code'])) {
            $parts[] = 'aut. ' . $data['authorization_code'];
        }

        return substr(implode(' · ', $parts), 0, 80);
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
