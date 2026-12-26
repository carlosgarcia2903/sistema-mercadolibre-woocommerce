<?php

namespace App\Console\Commands;

use App\Models\WebOrder;
use App\Services\Web\MercadoPago;
use App\Services\Web\PaymentProcessor;
use App\Services\Web\Webpay;
use App\Services\Web\WebpayPayments;
use Illuminate\Console\Command;

class ReconcileWebOrders extends Command
{
    protected $signature = 'web:reconcile {--paid : revisar también reembolsos y contracargos de órdenes pagadas (90 días)}';

    protected $description = 'Concilia las órdenes del sitio con Mercado Pago y Webpay y expira las que no se pagaron';

    // Un pago en curso (p. ej. en efectivo) puede tardar días: no se expira antes de este plazo.
    const OPEN_PAYMENT_DAYS = 7;

    public function handle(MercadoPago $mp, PaymentProcessor $payments, Webpay $webpay, WebpayPayments $webpayPayments): int
    {
        if (!$mp->configured() && !$webpay->configured()) {
            $this->warn('No hay pasarela configurada (MERCADOPAGO_ACCESS_TOKEN o WEBPAY_COMMERCE_CODE).');

            return self::SUCCESS;
        }

        $failed = 0;
        $open = WebOrder::with('order')->whereHas('order', fn ($q) => $q->whereIn('status', [WebOrder::PENDING, WebOrder::REJECTED]))->get();

        foreach ($open as $web) {
            try {
                if ($mp->configured()) {
                    foreach ($mp->paymentsFor($web->order->platform_order_id) as $payment) {
                        $payments->apply($payment);
                    }
                }
                if ($webpay->configured()) {
                    $webpayPayments->reconcile($web);
                }
            } catch (\Throwable $e) {
                // Sin saber si se pagó, no se expira.
                report($e);
                $failed++;
                continue;
            }

            $web->refresh()->load('order');
            $inProgress = in_array($web->payment_status, PaymentProcessor::OPEN, true) && $web->created_at->gt(now()->subDays(self::OPEN_PAYMENT_DAYS));
            if (in_array($web->order->status, [WebOrder::PENDING, WebOrder::REJECTED], true) && $web->expires_at?->isPast() && !$inProgress) {
                $web->order->update(['status' => WebOrder::EXPIRED]);
                $this->line("Expirada {$web->order->platform_order_id}");
            }
        }

        if ($this->option('paid') && $mp->configured()) {
            $paid = WebOrder::with('order')->whereNotNull('mp_payment_id')->where('paid_at', '>=', now()->subDays(90))
                ->whereHas('order', fn ($q) => $q->where('status', WebOrder::PAID))->get();
            foreach ($paid as $web) {
                try {
                    if ($payment = $mp->payment($web->mp_payment_id)) {
                        $payments->apply($payment);
                    }
                } catch (\Throwable $e) {
                    report($e);
                    $failed++;
                }
            }
        }

        if ($this->option('paid') && $webpay->configured()) {
            $recent = WebOrder::with(['order', 'webpayTransactions'])->where('payment_gateway', 'webpay')->where('paid_at', '>=', now()->subDays(7))
                ->whereHas('order', fn ($q) => $q->where('status', WebOrder::PAID))->get();
            foreach ($recent as $web) {
                try {
                    $webpayPayments->syncRefunds($web->order->setRelation('webOrder', $web));
                } catch (\Throwable $e) {
                    report($e);
                    $failed++;
                }
            }
        }

        // Correos de confirmación que fallaron antes.
        WebOrder::with('order')->whereNull('paid_notified_at')->whereHas('order', fn ($q) => $q->where('status', WebOrder::PAID))->get()
            ->each(fn ($web) => $payments->notifyPaid($web));

        $this->info("Revisadas {$open->count()} órdenes abiertas" . ($failed ? ", {$failed} con error" : '') . '.');

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
