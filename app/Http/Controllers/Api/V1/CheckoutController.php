<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\ShippingMethod;
use App\Models\WebOrder;
use App\Services\Site\CustomerAuth;
use App\Services\Web\CheckoutException;
use App\Services\Web\CheckoutService;
use App\Services\Web\MercadoPago;
use App\Services\Web\Webpay;
use App\Services\Web\WebOrderPresenter;
use App\Support\Rut;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

class CheckoutController extends Controller
{
    public function __construct(
        protected CheckoutService $checkout,
        protected WebOrderPresenter $present,
        protected CustomerAuth $auth,
        protected MercadoPago $mp,
        protected Webpay $webpay,
    ) {
    }

    public function shippingMethods(Request $request): JsonResponse
    {
        $f = $request->validate(['region' => ['nullable', 'string', 'max:80'], 'commune' => ['nullable', 'string', 'max:80'], 'subtotal' => ['nullable', 'integer', 'min:0'], 'units' => ['nullable', 'integer', 'min:0', 'max:100000']]);
        $filtering = isset($f['region']) || isset($f['commune']);

        return $this->json(['data' => ShippingMethod::active()->orderBy('sort_order')->orderBy('id')->get()
            ->filter(fn ($m) => !$m->usesRates() || ($f['region'] ?? null) !== null)
            ->filter(fn ($m) => !$filtering || $m->covers($f['region'] ?? null, $f['commune'] ?? null))
            ->map(fn ($m) => [
                'id' => $m->id, 'name' => $m->name, 'description' => $m->descriptionFor((int) ($f['units'] ?? 0)),
                'price' => isset($f['subtotal']) || $m->usesRates() ? $m->priceFor((int) ($f['subtotal'] ?? 0), $f['region'] ?? null, (int) ($f['units'] ?? 0)) : $m->price,
                'base_price' => $m->usesRates() ? $m->rateFor($f['region'] ?? null, (int) ($f['units'] ?? 0)) : $m->price, 'free_from' => $m->free_from, 'is_pickup' => $m->is_pickup,
                'regions' => $m->is_pickup ? [] : ($m->usesRates() ? array_keys($m->region_rates) : ($m->regions ?? [])), 'communes' => $m->is_pickup ? [] : ($m->communes ?? []),
            ])->values()]);
    }

    /** Formas de pago que se pueden ofrecer ahora (solo las configuradas); la primera es la predeterminada. */
    public function paymentMethods(): JsonResponse
    {
        return $this->json(['data' => collect($this->availableMethods())->map(fn ($id) => [
            'id' => $id, 'name' => $id === 'webpay' ? 'Webpay Plus' : 'Mercado Pago',
            'description' => $id === 'webpay' ? 'Tarjetas de crédito, débito y prepago' : 'Tarjetas y otros medios de Mercado Pago',
        ])->values()]);
    }

    public function quote(Request $request): JsonResponse
    {
        $data = $request->validate($this->itemRules() + [
            'shipping_method_id' => ['nullable', 'integer'], 'region' => ['nullable', 'string', 'max:80'], 'commune' => ['nullable', 'string', 'max:80'],
        ]);
        $q = $this->checkout->quote($data['items'], $data['shipping_method_id'] ?? null, $data['region'] ?? null, $data['commune'] ?? null);
        unset($q['method']);
        $q['lines'] = array_map(fn ($l) => collect($l)->except('product_id')->all(), $q['lines']);

        return $this->json(['data' => $q]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->limit('checkout', $request, 10, 600);

        if (is_string($request->input('customer.email'))) {
            $request->merge(['customer' => ['email' => Str::lower(trim($request->input('customer.email')))] + (array) $request->input('customer')]);
        }
        $request->merge(['document_type' => $request->input('document_type') ?: 'boleta']);
        $factura = $request->input('document_type') === 'factura';
        $required = $factura ? ['required'] : ['nullable'];
        $data = $request->validate($this->itemRules() + [
            'document_type' => ['required', 'in:boleta,factura'],
            'payment_method' => ['nullable', 'in:mercadopago,webpay'],
            'invoice' => $factura ? ['required', 'array'] : ['nullable', 'array'],
            'invoice.rut' => [...$required, 'string', 'max:20', function ($attr, $value, $fail) use ($factura) {
                if ($factura && !Rut::isValid($value)) {
                    $fail('Escribe un RUT válido (con dígito verificador).');
                }
            }],
            'invoice.business_name' => [...$required, 'string', 'max:160'],
            'invoice.activity' => [...$required, 'string', 'max:160'],
            'invoice.address' => [...$required, 'string', 'max:200'],
            'invoice.commune' => [...$required, 'string', 'max:80'],
            'invoice.city' => [...$required, 'string', 'max:80'],
            'invoice.email' => ['nullable', 'email', 'max:190'],
            'idempotency_key' => ['required', 'string', 'min:8', 'max:100'],
            'customer.name' => ['required', 'string', 'max:120'],
            'customer.email' => ['required', 'email', 'max:190'],
            'customer.phone' => ['required', 'string', 'max:30', 'regex:/^[0-9+() -]{8,}$/'],
            'shipping.method_id' => ['required', 'integer'],
            'shipping.address' => ['nullable', 'string', 'max:200'],
            'shipping.commune' => ['nullable', 'string', 'max:80'],
            'shipping.region' => ['nullable', 'string', 'max:80'],
            'shipping.notes' => ['nullable', 'string', 'max:500'],
        ], [
            'required' => 'Este campo es obligatorio.', 'email' => 'Escribe un correo válido.',
            'customer.phone.regex' => 'Escribe un teléfono válido.', 'in' => 'Elige una opción válida.', 'max' => 'Es demasiado largo.',
        ]);

        // Con token de cliente inválido no se compra «como invitado» sin avisar: la compra no quedaría en su historial.
        $customer = null;
        if ($token = $request->header('X-Customer-Token')) {
            $customer = $this->auth->session($token)?->customer;
            if (!$customer) {
                return $this->json(['message' => 'La sesión no es válida o venció.', 'code' => 'session_expired'], 401);
            }
        }
        $method = $this->resolveMethod($data['payment_method'] ?? null);

        return $this->guard(function () use ($data, $customer, $method) {
            $web = $this->checkout->create($data, $customer);
            $payment = $web->canPay() ? $this->checkout->payment($web, $method) : null;

            return $this->json(['data' => [
                'order_number' => $web->order->platform_order_id, 'access_token' => $web->accessToken(),
                'payment_url' => $payment['url'] ?? null, 'payment_method' => $method, 'total' => (int) $web->order->total,
            ] + (isset($payment['token']) ? ['payment_token' => $payment['token']] : [])], 201);
        });
    }

    public function show(Request $request, string $number): JsonResponse
    {
        return $this->json(['data' => $this->present->result($this->find($request, $number))]);
    }

    public function pay(Request $request, string $number): JsonResponse
    {
        $this->limit('pay', $request, 10, 600);
        $web = $this->find($request, $number);
        if (!$web->canPay()) {
            return $this->json(['message' => 'Esta orden ya no se puede pagar. Haz una compra nueva.', 'status' => $web->order->status], 409);
        }
        $request->validate(['payment_method' => ['nullable', 'in:mercadopago,webpay']]);
        $method = $this->resolveMethod($request->input('payment_method'));

        return $this->guard(function () use ($web, $method) {
            $payment = $this->checkout->payment($web, $method);

            return $this->json(['data' => ['payment_url' => $payment['url'], 'payment_method' => $method] + (isset($payment['token']) ? ['payment_token' => $payment['token']] : [])]);
        });
    }

    /** El número es correlativo: sin la clave correcta la respuesta es la misma que si no existiera. */
    protected function find(Request $request, string $number): WebOrder
    {
        $key = 'order-token:' . $this->clientIp($request);
        if (RateLimiter::tooManyAttempts($key, 20)) {
            throw new HttpResponseException($this->json(['message' => 'Demasiados intentos. Espera unos minutos.'], 429));
        }
        $web = WebOrder::with('order.sales.product.images')
            ->whereHas('order', fn ($q) => $q->where('platform', 'web')->where('platform_order_id', $number))->first();
        $token = (string) $request->query('access_token', '');
        if (!$web || $token === '' || !hash_equals($web->accessToken(), $token)) {
            RateLimiter::hit($key, 600);
            throw new HttpResponseException($this->json(['message' => 'Orden no encontrada.'], 404));
        }

        return $web;
    }

    protected function itemRules(): array
    {
        return [
            'items' => ['required', 'array', 'min:1', 'max:30'],
            'items.*.variant_id' => ['required', 'integer'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:20'],
        ];
    }

    /** @return array<int, string> */
    protected function availableMethods(): array
    {
        if (!config('site.public_url')) {
            return [];
        }

        return array_values(array_filter(['mercadopago', 'webpay'], fn ($m) => $m === 'webpay' ? $this->webpay->configured() : $this->mp->configured()));
    }

    /** La forma de pago pedida (o la predeterminada). 503 si no hay ninguna disponible, 422 si la pedida no lo está. */
    protected function resolveMethod(?string $requested): string
    {
        $available = $this->availableMethods();
        if (!$available) {
            throw new HttpResponseException($this->json(['message' => 'El pago en línea no está disponible por ahora.'], 503));
        }
        if ($requested !== null && $requested !== '' && !in_array($requested, $available, true)) {
            throw new HttpResponseException($this->json(['message' => 'Esa forma de pago no está disponible.', 'errors' => ['payment_method' => ['Elige otra forma de pago.']]], 422));
        }

        return $requested ?: $available[0];
    }

    protected function guard(callable $action): JsonResponse
    {
        try {
            return $action();
        } catch (CheckoutException $e) {
            return $this->json(array_filter(['message' => $e->getMessage(), 'item_errors' => $e->itemErrors, 'errors' => $e->fieldErrors]), $e->status);
        } catch (\Illuminate\Http\Client\RequestException | \Illuminate\Http\Client\ConnectionException $e) {
            report($e);

            return $this->json(['message' => 'No pudimos conectar con la pasarela de pago. Inténtalo de nuevo.'], 502);
        }
    }

    protected function limit(string $name, Request $request, int $max, int $seconds): void
    {
        $key = "{$name}:" . $this->clientIp($request);
        if (RateLimiter::tooManyAttempts($key, $max)) {
            $wait = RateLimiter::availableIn($key);
            throw new HttpResponseException($this->json(['message' => 'Demasiados intentos. Espera unos minutos.', 'retry_after' => $wait], 429)->header('Retry-After', (string) $wait));
        }
        RateLimiter::hit($key, $seconds);
    }

    protected function clientIp(Request $request): string
    {
        $ip = (string) $request->header('X-Client-Ip');

        return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : (string) $request->ip();
    }

    protected function json(array $body, int $status = 200): JsonResponse
    {
        return response()->json($body, $status, ['Cache-Control' => 'no-store']);
    }
}
