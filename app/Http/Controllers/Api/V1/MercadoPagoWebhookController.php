<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Web\MercadoPago;
use App\Services\Web\PaymentProcessor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Aviso de Mercado Pago. Es público: se autentica con la firma `x-signature` y del aviso solo se usa el id
 * del pago, que luego se consulta a la API. Un error propio responde 500 para que Mercado Pago reintente.
 */
class MercadoPagoWebhookController extends Controller
{
    public function __invoke(Request $request, MercadoPago $mp, PaymentProcessor $payments): JsonResponse
    {
        $secret = (string) config('mercadopago.webhook_secret');
        if ($secret === '' || !$mp->configured()) {
            return response()->json(['message' => 'Mercado Pago no está configurado.'], 503);
        }

        // PHP convierte «data.id» de la URL en «data_id».
        $dataId = (string) ($request->query('data_id') ?? $request->input('data.id') ?? '');

        if (!$this->validSignature($request, $dataId, $secret)) {
            return response()->json(['message' => 'Firma inválida.'], 401);
        }

        $type = (string) ($request->query('type') ?? $request->input('type') ?? '');
        if ($type !== 'payment' || !ctype_digit($dataId)) {
            return response()->json(['result' => 'ignored']);
        }

        $payment = $mp->payment($dataId);

        return response()->json(['result' => $payment ? $payments->apply($payment) : 'ignored']);
    }

    protected function validSignature(Request $request, string $dataId, string $secret): bool
    {
        $parts = [];
        foreach (explode(',', (string) $request->header('x-signature')) as $piece) {
            [$k, $v] = array_pad(explode('=', trim($piece), 2), 2, '');
            $parts[$k] = $v;
        }
        if (empty($parts['ts']) || empty($parts['v1'])) {
            return false;
        }

        $requestId = (string) $request->header('x-request-id');
        $manifest = ($dataId !== '' ? 'id:' . strtolower($dataId) . ';' : '')
            . ($requestId !== '' ? "request-id:{$requestId};" : '')
            . "ts:{$parts['ts']};";

        return hash_equals(hash_hmac('sha256', $manifest, $secret), $parts['v1']);
    }
}
