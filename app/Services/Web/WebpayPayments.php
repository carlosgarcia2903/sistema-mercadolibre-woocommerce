<?php

namespace App\Services\Web;

use App\Models\WebOrder;
use App\Models\WebpayTransaction;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;

/** Ciclo de un pago con Webpay Plus: crear el intento, confirmarlo al volver el cliente y conciliar. */
class WebpayPayments
{
    public function __construct(protected Webpay $webpay, protected PaymentProcessor $payments)
    {
    }

    /**
     * Crea un intento nuevo (cada uno con su token, que vive pocos minutos). El navegador debe enviar el token por POST
     * (campo `token_ws`) a la dirección de Transbank.
     *
     * @return array{url: string, token: string}
     */
    public function start(WebOrder $web): array
    {
        $order = $web->order;
        $attempt = $web->webpayTransactions()->count() + 1;
        $buyOrder = $order->platform_order_id . ($attempt > 1 ? "-{$attempt}" : '');
        $amount = (int) round($order->total);

        $res = $this->webpay->create($buyOrder, $order->platform_order_id, $amount, (string) config('webpay.return_url'));
        if (empty($res['token']) || empty($res['url'])) {
            throw new CheckoutException('Webpay no entregó la página de pago. Inténtalo de nuevo.', 502);
        }

        $tx = $web->webpayTransactions()->create([
            'token' => $res['token'], 'buy_order' => $buyOrder, 'amount' => $amount, 'url' => $res['url'],
        ]);
        $web->update(['payment_gateway' => 'webpay']);

        return ['url' => $tx->url, 'token' => $tx->token];
    }

    /**
     * Confirma el pago con Transbank cuando el cliente vuelve del formulario. El navegador solo aporta el token:
     * lo que cuenta es la respuesta de Transbank. Una orden que ya se pagó por otra vía no se confirma
     * (un intento sin confirmar no cobra).
     */
    public function settle(WebpayTransaction $tx): void
    {
        $lock = Cache::lock("webpay-order-{$tx->web_order_id}", 30);
        try {
            $lock->block(15);
        } catch (LockTimeoutException) {
            return;   // otro proceso lo está confirmando; si algo falla, la conciliación lo recoge
        }

        try {
            $tx->refresh();
            $web = $tx->webOrder()->with('order')->first();

            if ($tx->committed_at !== null) {
                $res = $this->webpay->status($tx->token);
            } elseif (in_array($web->order->status, [WebOrder::PAID, WebOrder::REFUNDED], true)) {
                $tx->update(['status' => 'unused']);

                return;
            } else {
                try {
                    $res = $this->webpay->commit($tx->token);
                } catch (RequestException) {
                    // Ya confirmado, vencido o rechazado: se lee el estado real.
                    $res = $this->webpay->status($tx->token);
                }
            }

            if ($res) {
                $this->payments->applyWebpay($tx, $res);
            }
        } finally {
            $lock->release();
        }
    }

    /** El cliente anuló el pago (TBK_TOKEN) o el formulario venció: no hubo cobro, la orden sigue pudiendo pagarse. */
    public function abandon(WebpayTransaction $tx, string $reason): void
    {
        if ($tx->status !== 'created') {
            return;
        }
        $tx->update(['status' => $reason]);
        $tx->webOrder()->first()?->update(['payment_gateway' => 'webpay', 'payment_status' => $reason]);
    }

    /** Intentos sin resolver de los últimos 7 días (lo que dura la consulta en Transbank): recoge un pago confirmado que no llegamos a registrar. */
    public function reconcile(WebOrder $web): void
    {
        $web->webpayTransactions()->whereIn('status', ['created', 'aborted', 'timeout'])->where('created_at', '>', now()->subDays(7))->get()
            ->each(function (WebpayTransaction $tx) {
                $res = $this->webpay->status($tx->token);
                if ($res) {
                    $this->payments->applyWebpay($tx, $res);
                }
                if ($tx->fresh()->status === 'created' && $tx->created_at->lt(now()->subMinutes(30))) {
                    $tx->update(['status' => 'expired']);
                }
            });
    }
}
