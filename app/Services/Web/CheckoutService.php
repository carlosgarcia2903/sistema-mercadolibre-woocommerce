<?php

namespace App\Services\Web;

use App\Models\Customer;
use App\Models\Order;
use App\Models\ProductVariant;
use App\Models\ShippingMethod;
use App\Models\WebOrder;
use App\Services\Site\SiteCatalog;
use App\Support\Rut;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Cotiza y crea las órdenes del sitio. Todos los precios salen de aquí; lo que mande el cliente se ignora. */
class CheckoutService
{
    public function __construct(protected SiteCatalog $catalog, protected MercadoPago $mp, protected WebpayPayments $webpay)
    {
    }

    /**
     * @param array<int, array{variant_id: int, quantity: int}> $items
     * @return array{lines: array, subtotal: int, shipping: ?array, total: int, errors: array, method: ?ShippingMethod}
     */
    public function quote(array $items, ?int $methodId = null, ?string $region = null, ?string $commune = null): array
    {
        $quantities = [];
        foreach ($items as $i) {
            $quantities[(int) $i['variant_id']] = ($quantities[(int) $i['variant_id']] ?? 0) + (int) $i['quantity'];
        }

        $variants = ProductVariant::with('product.images')->whereIn('id', array_keys($quantities))->get()->keyBy('id');
        $visible = $this->catalog->visible()->whereIn('products.id', $variants->pluck('product_id'))->pluck('products.id')->flip();
        $strictStock = (bool) config('site.hide_out_of_stock');   // fabricación a pedido: sin esa opción no se exige stock

        $lines = [];
        $errors = [];
        foreach ($quantities as $id => $qty) {
            $v = $variants->get($id);
            if (!$v || !$visible->has($v->product_id) || (int) round($v->sale_price) <= 0) {
                $errors[] = ['variant_id' => $id, 'code' => 'unavailable', 'message' => 'Este producto ya no está disponible.'];
                continue;
            }
            if ($qty > 20) {
                $errors[] = ['variant_id' => $id, 'code' => 'quantity', 'message' => 'Máximo 20 unidades por producto.'];
                continue;
            }
            if ($strictStock && $v->stock < $qty) {
                $errors[] = ['variant_id' => $id, 'code' => 'stock', 'message' => "No hay stock suficiente de «{$v->product->name}»."];
                continue;
            }
            $price = (int) round($v->sale_price);
            $image = $v->product->imagesFor($v->color)->first();
            $lines[] = [
                'variant_id' => $v->id,
                'product_id' => $v->product_id,
                'product_slug' => $v->product->slug,
                'name' => $v->product->name,
                'size' => $v->size,
                'color' => $v->color !== '' ? $v->color : null,
                'quantity' => $qty,
                'unit_price' => $price,
                'total' => $price * $qty,
                'image' => $image ? $this->catalog->imageUrl($image) : null,
            ];
        }

        $subtotal = array_sum(array_column($lines, 'total'));
        $method = null;
        $shipping = null;
        if ($methodId) {
            $method = ShippingMethod::active()->find($methodId);
            if (!$method) {
                $errors[] = ['field' => 'shipping_method_id', 'code' => 'shipping', 'message' => 'Ese método de envío ya no está disponible.'];
            } elseif ($method->usesRates() && trim((string) $region) === '') {
                $errors[] = ['field' => 'shipping_method_id', 'code' => 'shipping', 'message' => 'Elige tu región para calcular el envío.'];
                $method = null;
            } elseif (($region !== null || $commune !== null) && !$method->covers($region, $commune)) {
                $errors[] = ['field' => 'shipping_method_id', 'code' => 'shipping', 'message' => 'Ese método de envío no llega a tu comuna.'];
                $method = null;
            } else {
                $shipping = ['method_id' => $method->id, 'name' => $method->name, 'cost' => $method->priceFor($subtotal, $region, array_sum(array_column($lines, 'quantity'))), 'is_pickup' => $method->is_pickup];
            }
        }

        return ['lines' => $lines, 'subtotal' => $subtotal, 'shipping' => $shipping, 'total' => $subtotal + ($shipping['cost'] ?? 0), 'errors' => $errors, 'method' => $method];
    }

    /**
     * Crea la orden (una sola vez por `idempotency_key`).
     *
     * @throws CheckoutException
     */
    public function create(array $data, ?Customer $customer): WebOrder
    {
        $hash = hash('sha256', json_encode([$data['customer'], $data['shipping'], $data['items'], $customer?->id, $data['document_type'] ?? 'boleta', $data['invoice'] ?? null]));

        if ($existing = WebOrder::with('order')->where('idempotency_key', $data['idempotency_key'])->first()) {
            return $this->repeated($existing, $hash);
        }

        $s = $data['shipping'];
        $quote = $this->quote($data['items'], (int) $s['method_id'], $s['region'] ?? '', $s['commune'] ?? '');
        if ($quote['errors']) {
            throw new CheckoutException('Revisa tu carro: hay productos o envío que no se pueden comprar.', 422, $quote['errors']);
        }
        $method = $quote['method'];
        if (!$method->is_pickup) {
            foreach (['address' => 'la dirección', 'commune' => 'la comuna', 'region' => 'la región'] as $field => $label) {
                if (trim((string) ($s[$field] ?? '')) === '') {
                    throw new CheckoutException("Falta {$label} de envío.", 422, [], ["shipping.{$field}" => ["Escribe {$label}."]]);
                }
            }
        }

        $clean = fn ($v) => ($t = trim(strip_tags((string) $v))) === '' ? null : $t;

        $factura = ($data['document_type'] ?? 'boleta') === 'factura';
        $invoice = $factura ? [
            'invoice_rut' => Rut::format($data['invoice']['rut']),
            'invoice_business_name' => $clean($data['invoice']['business_name']),
            'invoice_activity' => $clean($data['invoice']['activity']),
            'invoice_address' => $clean($data['invoice']['address']),
            'invoice_commune' => $clean($data['invoice']['commune']),
            'invoice_city' => $clean($data['invoice']['city']),
            'invoice_email' => $clean($data['invoice']['email'] ?? ''),
        ] : [];

        try {
            return DB::transaction(function () use ($data, $customer, $quote, $method, $s, $hash, $clean, $factura, $invoice) {
                $order = Order::create([
                    'platform' => 'web', 'platform_order_id' => 'tmp-' . Str::uuid(), 'status' => WebOrder::PENDING,
                    'total' => $quote['total'], 'shipping_cost' => $method->sellerCost($s['region'] ?? null, array_sum(array_column($quote['lines'], 'quantity'))), 'sale_fees' => 0,
                    'received_amount' => 0, 'refunded_amount' => 0, 'currency' => 'CLP', 'ordered_at' => now(),
                    'customer_name' => $clean($data['customer']['name']), 'customer_email' => $data['customer']['email'],
                ]);
                foreach ($quote['lines'] as $l) {
                    $order->sales()->create([
                        'product_id' => $l['product_id'], 'variant_id' => $l['variant_id'], 'size' => $l['size'], 'color' => $l['color'],
                        'quantity' => $l['quantity'], 'unit_price' => $l['unit_price'], 'sale_fee' => 0, 'total' => $l['total'],
                    ]);
                }
                $web = WebOrder::create([
                    'order_id' => $order->id, 'customer_id' => $customer?->id,
                    'idempotency_key' => $data['idempotency_key'], 'request_hash' => $hash, 'access_salt' => Str::random(32),
                    'contact_name' => $order->customer_name ?? '', 'contact_email' => $data['customer']['email'], 'contact_phone' => $data['customer']['phone'],
                    'shipping_method_id' => $method->id, 'shipping_method_name' => $method->name, 'is_pickup' => $method->is_pickup,
                    'shipping_charged' => $quote['shipping']['cost'],
                    'address' => $method->is_pickup ? null : $clean($s['address'] ?? ''),
                    'commune' => $method->is_pickup ? null : $clean($s['commune'] ?? ''),
                    'region' => $method->is_pickup ? null : $clean($s['region'] ?? ''),
                    'notes' => $clean($s['notes'] ?? ''),
                    'document_type' => $factura ? 'factura' : 'boleta',
                    ...$invoice,
                    'expires_at' => now()->addHours((int) config('mercadopago.expire_hours')),
                ]);
                $order->update(['platform_order_id' => sprintf('WEB-%05d', $web->id)]);

                return $web->setRelation('order', $order);
            });
        } catch (QueryException $e) {
            // Dos envíos simultáneos del mismo formulario: gana el primero.
            $existing = WebOrder::with('order')->where('idempotency_key', $data['idempotency_key'])->first() ?? throw $e;

            return $this->repeated($existing, $hash);
        }
    }

    /**
     * A dónde enviar al cliente para pagar. Con Mercado Pago es una dirección (se reutiliza la preferencia vigente);
     * con Webpay cada intento es nuevo (el token vive pocos minutos) y además de la dirección va el token,
     * que el navegador debe enviar por POST.
     *
     * @return array{url: string, token?: string}
     */
    public function payment(WebOrder $web, string $method = 'mercadopago'): array
    {
        if ($method === 'webpay') {
            return $this->webpay->start($web);
        }
        if ($web->payment_url && $web->payment_gateway !== 'webpay') {
            return ['url' => $web->payment_url];
        }

        return ['url' => $this->preparePayment($web)];
    }

    /** Crea una preferencia de pago nueva en Mercado Pago y la deja en la orden. */
    public function preparePayment(WebOrder $web): string
    {
        $order = $web->order->load('sales.product');
        $back = (config('mercadopago.return_base_url') ?: config('site.public_url')) . '/checkout/resultado?order=' . urlencode($order->platform_order_id) . '&token=' . $web->accessToken();

        $items = $order->sales->map(fn ($s) => [
            'id' => (string) $s->variant_id,
            'title' => Str::limit(trim(($s->product?->name ?? 'Producto') . ' ' . $s->size . ' ' . $s->color), 250, ''),
            'quantity' => (int) $s->quantity, 'unit_price' => (int) round($s->unit_price), 'currency_id' => 'CLP',
        ])->values()->all();
        if ($web->shipping_charged > 0) {
            $items[] = ['id' => 'envio', 'title' => "Envío: {$web->shipping_method_name}", 'quantity' => 1, 'unit_price' => $web->shipping_charged, 'currency_id' => 'CLP'];
        }

        $payload = [
            'items' => $items,
            'payer' => ['name' => $web->contact_name, 'email' => $web->contact_email],
            'external_reference' => $order->platform_order_id,
            'back_urls' => ['success' => $back, 'failure' => $back, 'pending' => $back],
            'expires' => true,
            'expiration_date_to' => $web->expires_at->format('Y-m-d\TH:i:s.vP'),
        ];
        // Mercado Pago solo acepta retorno automático y avisos hacia direcciones HTTPS.
        if (str_starts_with($back, 'https://')) {
            $payload['auto_return'] = 'approved';
        }
        if (str_starts_with((string) config('mercadopago.notification_url'), 'https://')) {
            $payload['notification_url'] = config('mercadopago.notification_url');
        }

        $preference = $this->mp->createPreference($payload);
        $url = (string) ($preference[config('mercadopago.sandbox') ? 'sandbox_init_point' : 'init_point'] ?? '');
        if ($url === '') {
            throw new CheckoutException('Mercado Pago no entregó la página de pago. Inténtalo de nuevo.', 502);
        }
        $web->update(['mp_preference_id' => $preference['id'] ?? null, 'payment_url' => $url, 'payment_gateway' => 'mercadopago']);

        return $url;
    }

    protected function repeated(WebOrder $web, string $hash): WebOrder
    {
        if (!hash_equals($web->request_hash, $hash)) {
            throw new CheckoutException('Esta compra ya se envió con otros datos. Vuelve a intentarlo.', 409);
        }

        return $web;
    }
}
