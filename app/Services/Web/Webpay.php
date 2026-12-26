<?php

namespace App\Services\Web;

use Illuminate\Support\Facades\Http;

/**
 * Cliente mínimo de Webpay Plus (API REST de Transbank, v1.2). Las llaves salen solo del .env.
 * Crear la transacción entrega un token; el pago solo existe cuando el comercio lo confirma (commit)
 * con ese token, y el resultado que vale es el que responde Transbank, nunca lo que llegue por el navegador.
 */
class Webpay
{
    public function configured(): bool
    {
        return (string) config('webpay.commerce_code') !== '' && (string) config('webpay.api_secret') !== '';
    }

    public function isProduction(): bool
    {
        return config('webpay.environment') === 'production';
    }

    /** @return array{token: string, url: string} */
    public function create(string $buyOrder, string $sessionId, int $amount, string $returnUrl): array
    {
        return $this->http()->post($this->path(), [
            'buy_order' => $buyOrder, 'session_id' => $sessionId, 'amount' => $amount, 'return_url' => $returnUrl,
        ])->throw()->json();
    }

    /** Confirma el pago. Solo puede hacerse una vez y dentro de los pocos minutos que vive el token. */
    public function commit(string $token): array
    {
        return $this->http()->put($this->path($token))->throw()->json();
    }

    /** Estado de una transacción (disponible 7 días). null si Transbank no la conoce. */
    public function status(string $token): ?array
    {
        $response = $this->http()->get($this->path($token));

        return $response->status() === 404 ? null : $response->throw()->json();
    }

    /** Devuelve dinero (total o parcial). Transbank responde REVERSED o NULLIFIED. */
    public function refund(string $token, int $amount): array
    {
        return $this->http()->post($this->path($token) . '/refunds', ['amount' => $amount])->throw()->json();
    }

    protected function path(string $token = ''): string
    {
        return config('webpay.api_path') . ($token !== '' ? '/' . rawurlencode($token) : '');
    }

    protected function http()
    {
        $base = config('webpay.base_urls')[$this->isProduction() ? 'production' : 'integration'];

        return Http::baseUrl($base)->acceptJson()->asJson()->timeout(20)->withHeaders([
            'Tbk-Api-Key-Id' => (string) config('webpay.commerce_code'),
            'Tbk-Api-Key-Secret' => (string) config('webpay.api_secret'),
        ]);
    }
}
