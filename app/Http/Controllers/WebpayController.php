<?php

namespace App\Http\Controllers;

use App\Models\WebpayTransaction;
use App\Services\Web\WebpayPayments;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Página pública que recibe al cliente cuando vuelve de Webpay Plus. No hay sesión ni login: todo se resuelve
 * por el token de Transbank, que solo existe si lo creamos nosotros, y el pago se confirma contra la API de
 * Transbank, no con lo que traiga el navegador.
 */
class WebpayController extends Controller
{
    /**
     * Vuelta desde Webpay. Según lo ocurrido llegan: token_ws (pagó o fue rechazado), TBK_TOKEN (anuló),
     * ambos (error en el formulario) o solo TBK_ORDEN_COMPRA y TBK_ID_SESION (venció el tiempo).
     */
    public function back(Request $request, WebpayPayments $payments)
    {
        $tokenWs = (string) $request->input('token_ws');
        $tbkToken = (string) $request->input('TBK_TOKEN');
        $buyOrder = (string) $request->input('TBK_ORDEN_COMPRA');

        $tx = match (true) {
            $tbkToken !== '' => WebpayTransaction::where('token', $tbkToken)->first(),
            $tokenWs !== '' => WebpayTransaction::where('token', $tokenWs)->first(),
            $buyOrder !== '' => WebpayTransaction::where('buy_order', $buyOrder)->first(),
            default => null,
        };
        if (!$tx) {
            abort(404);
        }

        try {
            if ($tbkToken === '' && $tokenWs !== '') {
                $payments->settle($tx);
            } else {
                $payments->abandon($tx, $tbkToken !== '' ? 'aborted' : 'timeout');
            }
        } catch (\Throwable $e) {
            // Sin saber si Transbank cobró no se toca la orden; `web:reconcile` consulta el estado real.
            report($e);
            Log::warning('Webpay: no se pudo confirmar el pago al volver el cliente.', ['buy_order' => $tx->buy_order]);
        }

        return $this->backToSite($tx);
    }

    protected function backToSite(?WebpayTransaction $tx)
    {
        $base = (string) config('site.public_url');
        if (!$tx) {
            return redirect()->away($base ?: '/');
        }
        $web = $tx->webOrder()->with('order')->first();

        return redirect()->away($base . '/checkout/resultado?order=' . urlencode($web->order->platform_order_id) . '&token=' . $web->accessToken());
    }
}
