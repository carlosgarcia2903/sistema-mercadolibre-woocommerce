<?php

namespace App\Services\Web;

use Illuminate\Support\Facades\Http;

/** Cliente mínimo de la API de Mercado Pago (Checkout Pro). El token sale solo del .env. */
class MercadoPago
{
    public function configured(): bool
    {
        return (string) config('mercadopago.access_token') !== '';
    }

    public function createPreference(array $payload): array
    {
        return $this->send(fn ($http) => $http->post('/checkout/preferences', $payload))->json();
    }

    /** null si el pago no existe. Cualquier otro error se lanza (para que el aviso se reintente). */
    public function payment(string $id): ?array
    {
        $response = $this->http()->get('/v1/payments/' . rawurlencode($id));

        return $response->status() === 404 ? null : $response->throw()->json();
    }

    /** @return array<int, array> pagos de una orden, del más antiguo al más nuevo */
    public function paymentsFor(string $externalReference): array
    {
        return $this->send(fn ($http) => $http->get('/v1/payments/search', [
            'external_reference' => $externalReference, 'sort' => 'date_created', 'criteria' => 'asc', 'limit' => 50,
        ]))->json('results') ?? [];
    }

    protected function send(callable $call)
    {
        return $call($this->http())->throw();
    }

    protected function http()
    {
        return Http::baseUrl(config('mercadopago.base_url'))->withToken((string) config('mercadopago.access_token'))->acceptJson()->timeout(15);
    }
}
