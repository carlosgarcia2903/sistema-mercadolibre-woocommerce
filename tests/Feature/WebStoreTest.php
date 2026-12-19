<?php

namespace Tests\Feature;

use App\Mail\PedidoWeb;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Product;
use App\Models\ShippingMethod;
use App\Models\User;
use App\Models\WebOrder;
use App\Services\Site\CustomerAuth;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class WebStoreTest extends TestCase
{
    use RefreshDatabase;

    const SECRET = 'secreto-webhook';

    /** @var array<string, array> pagos que «tiene» Mercado Pago */
    protected array $payments = [];
    protected Factory $mp;
    protected $variant;
    protected ShippingMethod $shipping;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Mail::fake();
        config([
            'site.api_token' => 'tok-sitio', 'site.public_url' => 'https://gyc.test', 'site.hide_out_of_stock' => false,
            'mercadopago.access_token' => 'TEST-token', 'mercadopago.webhook_secret' => self::SECRET,
            'mercadopago.notification_url' => 'https://sistema.test/api/webhooks/mercadopago', 'mail.orders_to' => 'tienda@gyc.test',
        ]);

        Http::swap($this->mp = new Factory());
        $this->mp->fake(function ($request) {
            $url = $request->url();
            if (str_contains($url, '/checkout/preferences')) {
                return Http::response(['id' => 'pref-1', 'init_point' => 'https://mp.test/pagar/' . uniqid()]);
            }
            if (str_contains($url, '/v1/payments/search')) {
                parse_str(parse_url($url, PHP_URL_QUERY), $q);

                return Http::response(['results' => array_values(array_filter($this->payments, fn ($p) => $p['external_reference'] === $q['external_reference']))]);
            }
            $id = basename(parse_url($url, PHP_URL_PATH));

            return isset($this->payments[$id]) ? Http::response($this->payments[$id]) : Http::response(['message' => 'not found'], 404);
        });

        $p = Product::create(['name' => 'Body', 'slug' => 'body', 'source' => 'catalogo', 'status' => 'active', 'price' => 0]);
        $this->variant = $p->variants()->create(['size' => 'S', 'color' => 'Blanco', 'sale_price' => 10000, 'wholesale_price' => 7000, 'cost_price' => 4000, 'stock' => 0]);
        $this->shipping = ShippingMethod::create(['name' => 'Courier', 'price' => 3000, 'seller_cost' => 2500, 'free_from' => 50000]);
    }

    protected function api(string $method, string $path, array $data = [], array $headers = [])
    {
        return $this->json($method, "/api/v1{$path}", $data, $headers + ['Authorization' => 'Bearer tok-sitio', 'X-Client-Ip' => '10.1.1.1']);
    }

    protected function payload(array $over = []): array
    {
        return array_replace_recursive([
            'idempotency_key' => 'clave-' . uniqid(),
            'customer' => ['name' => 'Ana', 'email' => 'ana@correo.cl', 'phone' => '+56 9 1111 2222'],
            'shipping' => ['method_id' => $this->shipping->id, 'address' => 'Calle 1', 'commune' => 'Maipú', 'region' => 'Metropolitana', 'notes' => ''],
            'items' => [['variant_id' => $this->variant->id, 'quantity' => 2]],
        ], $over);
    }

    protected function buy(array $over = [], array $headers = []): Order
    {
        $number = $this->api('POST', '/checkout', $this->payload($over), $headers)->assertCreated()->json('data.order_number');

        return Order::where('platform_order_id', $number)->first();
    }

    protected function payment(Order $order, array $over = []): array
    {
        $p = $over + [
            'id' => 1000 + count($this->payments), 'status' => 'approved', 'status_detail' => 'accredited',
            'external_reference' => $order->platform_order_id, 'transaction_amount' => (float) $order->total, 'currency_id' => 'CLP',
            'transaction_amount_refunded' => 0, 'fee_details' => [['type' => 'mercadopago_fee', 'amount' => 800, 'fee_payer' => 'collector'], ['amount' => 99, 'fee_payer' => 'payer']],
        ];

        return $this->payments[(string) $p['id']] = $p;
    }

    protected function webhook(string $id, array $over = [])
    {
        $ts = '1700000000';
        $signature = $over['signature'] ?? hash_hmac('sha256', "id:{$id};request-id:req-1;ts:{$ts};", self::SECRET);

        return $this->postJson("/api/webhooks/mercadopago?data.id={$id}&type=payment", ['type' => 'payment', 'data' => ['id' => $id]], [
            'x-signature' => "ts={$ts},v1={$signature}", 'x-request-id' => 'req-1',
        ]);
    }

    protected function paidOrder(array $over = [], array $headers = []): Order
    {
        $order = $this->buy($over, $headers);
        $this->webhook((string) $this->payment($order)['id'])->assertOk();

        return $order->fresh();
    }

    // ---- checkout ----

    public function test_prices_come_from_the_system_and_client_prices_are_ignored(): void
    {
        $r = $this->api('POST', '/checkout', $this->payload([
            'total' => 1, 'items' => [['variant_id' => $this->variant->id, 'quantity' => 3, 'price' => 1, 'unit_price' => 1]], 'shipping' => ['cost' => 0, 'price' => 0],
        ]))->assertCreated();

        $this->assertSame(['order_number', 'access_token', 'payment_url', 'payment_method', 'total'], array_keys($r->json('data')));
        $this->assertSame(33000, $r->json('data.total'));                        // 3 × 10.000 (precio normal, no mayorista) + 3.000
        $order = Order::first();
        $this->assertMatchesRegularExpression('/^WEB-\d{5}$/', $order->platform_order_id);
        $this->assertSame(['web', 'pending_payment', 'pending'], [$order->platform, $order->status, $order->fresh()->fulfillment_status]);
        $this->assertSame([$this->variant->id, 3, 'S'], [$order->sales[0]->variant_id, (int) $order->sales[0]->quantity, $order->sales[0]->size]);

        $this->mp->assertSent(function ($req) use ($order, $r) {
            $d = $req->data();

            return $d['external_reference'] === $order->platform_order_id
                && array_sum(array_map(fn ($i) => $i['quantity'] * $i['unit_price'], $d['items'])) === 33000
                && str_contains($d['back_urls']['success'], "/checkout/resultado?order={$order->platform_order_id}&token=" . $r->json('data.access_token'))
                && $d['notification_url'] === 'https://sistema.test/api/webhooks/mercadopago'
                && $req->hasHeader('Authorization', 'Bearer TEST-token');
        });
    }

    public function test_quote_calculates_totals_free_shipping_and_item_errors(): void
    {
        $draft = Product::create(['name' => 'Oculto', 'slug' => 'oculto', 'source' => 'catalogo', 'status' => 'draft', 'price' => 0]);
        $hidden = $draft->variants()->create(['size' => 'S', 'color' => '', 'sale_price' => 5000]);

        $d = $this->api('POST', '/checkout/quote', ['shipping_method_id' => $this->shipping->id, 'items' => [
            ['variant_id' => $this->variant->id, 'quantity' => 5], ['variant_id' => $hidden->id, 'quantity' => 1], ['variant_id' => 9999, 'quantity' => 1],
        ]])->assertOk()->json('data');

        $this->assertSame([50000, 0, 50000], [$d['subtotal'], $d['shipping']['cost'], $d['total']]);
        $this->assertSame([$hidden->id, 9999], array_column($d['errors'], 'variant_id'));
        $this->assertStringNotContainsString('cost_price', json_encode($d));
        $this->assertStringNotContainsString('wholesale', json_encode($d));
        $this->api('POST', '/checkout', $this->payload(['items' => [['variant_id' => $hidden->id]]]))->assertStatus(422)->assertJsonPath('item_errors.0.variant_id', $hidden->id);
        $this->assertDatabaseCount('orders', 0);
    }

    protected function blueMethod(string $tier = 'S'): ShippingMethod
    {
        return ShippingMethod::create([
            'name' => 'Blue Express', 'price' => 0, 'rate_tier' => $tier,
            'region_rates' => ['Valparaíso' => ['XS' => 3900, 'S' => 4500, 'M' => 6000], 'Aysén' => ['S' => 9500], 'Metropolitana de Santiago' => ['S' => 3650]],
        ]);
    }

    public function test_a_rate_table_method_charges_the_regions_rate_for_the_chosen_tier_and_only_covers_listed_regions(): void
    {
        $blue = $this->blueMethod();
        $items = [['variant_id' => $this->variant->id, 'quantity' => 1]];

        $q = fn (array $extra) => $this->api('POST', '/checkout/quote', ['shipping_method_id' => $blue->id, 'items' => $items] + $extra)->assertOk()->json('data');
        $this->assertSame(4500, $q(['region' => 'valparaiso'])['shipping']['cost']);        // sin tildes ni mayúsculas
        $this->assertSame(9500, $q(['region' => 'Aysén'])['shipping']['cost']);
        $this->assertSame('shipping', $q(['region' => 'Los Lagos'])['errors'][0]['code']);   // sin tarifa: no llega
        $this->assertSame('shipping', $q([])['errors'][0]['code']);                          // sin región no se puede calcular

        $blue->update(['rate_tier' => 'M']);
        $this->assertSame(6000, $q(['region' => 'Valparaíso'])['shipping']['cost']);
        $this->assertSame('shipping', $q(['region' => 'Aysén'])['errors'][0]['code']);       // ese tramo no tiene tarifa ahí
    }

    public function test_a_rate_table_order_charges_and_costs_the_same_rate(): void
    {
        $blue = $this->blueMethod();
        $order = $this->buy(['shipping' => ['method_id' => $blue->id, 'region' => 'Valparaíso', 'commune' => 'Viña del Mar']]);

        $this->assertSame(4500, (int) $order->webOrder->shipping_charged);
        $this->assertSame(4500.0, (float) $order->shipping_cost);
        $this->assertSame(24500.0, (float) $order->total);                                   // 2 × 10.000 + envío
        $this->api('POST', '/checkout', $this->payload(['shipping' => ['method_id' => $blue->id, 'region' => 'Los Lagos'], 'idempotency_key' => 'otra']))->assertStatus(422);
    }

    public function test_the_shipping_methods_list_shows_rate_methods_only_with_a_region_and_with_its_price(): void
    {
        $this->blueMethod();

        $this->assertSame(['Courier'], array_column($this->api('GET', '/shipping-methods')->json('data'), 'name'));
        $rows = collect($this->api('GET', '/shipping-methods?region=' . urlencode('Valparaíso'))->json('data'))->keyBy('name');
        $this->assertSame(4500, $rows['Blue Express']['price']);
        $this->assertSame(3000, $rows['Courier']['price']);
        $this->assertNull(collect($this->api('GET', '/shipping-methods?region=' . urlencode('Los Lagos'))->json('data'))->firstWhere('name', 'Blue Express'));
    }

    public function test_admins_save_a_rate_table_and_junk_is_dropped(): void
    {
        $this->actingAs(\App\Models\User::factory()->create(['is_admin' => true]))
            ->post(route('site.shipping.store'), [
                'name' => 'Blue', 'price' => 0, 'rate_tier' => 'L',
                'region_rates' => ['Valparaíso' => ['S' => '4500', 'ZZ' => '1', 'M' => ''], 'Vacía' => ['S' => '']],
            ])->assertSessionHasNoErrors();

        $m = ShippingMethod::where('name', 'Blue')->first();
        $this->assertSame(['Valparaíso' => ['S' => 4500]], $m->region_rates);
        $this->assertSame('L', $m->rate_tier);
    }

    public function test_stock_only_blocks_when_the_site_hides_out_of_stock_products(): void
    {
        $this->buy();                                                             // stock 0: se fabrica a pedido
        config(['site.hide_out_of_stock' => true]);
        $this->api('POST', '/checkout', $this->payload())->assertStatus(422);
    }

    public function test_shipping_methods_are_filtered_by_area_and_pickup_needs_no_address(): void
    {
        $this->shipping->update(['communes' => ['Maipú']]);
        $pickup = ShippingMethod::create(['name' => 'Retiro', 'price' => 0, 'is_pickup' => true]);
        ShippingMethod::create(['name' => 'Apagado', 'price' => 1, 'is_active' => false]);

        $this->assertSame(['Courier', 'Retiro'], array_column($this->api('GET', '/shipping-methods?commune=maipu')->json('data'), 'name'));
        $this->assertSame(['Retiro'], array_column($this->api('GET', '/shipping-methods?commune=Arica')->json('data'), 'name'));
        $this->assertSame(0, $this->api('GET', '/shipping-methods?subtotal=60000')->json('data.0.price'));
        $this->api('POST', '/checkout', $this->payload(['shipping' => ['commune' => 'Arica', 'region' => 'Arica']]))->assertStatus(422);
        $this->api('POST', '/checkout', $this->payload(['shipping' => ['address' => '']]))->assertStatus(422)->assertJsonValidationErrors('shipping.address');

        $order = $this->buy(['shipping' => ['method_id' => $pickup->id, 'address' => '', 'commune' => '', 'region' => '']]);
        $this->assertSame(20000, (int) $order->total);
    }

    public function test_the_same_idempotency_key_creates_one_order(): void
    {
        $body = $this->payload();
        $a = $this->api('POST', '/checkout', $body)->assertCreated()->json('data');
        $b = $this->api('POST', '/checkout', $body)->assertCreated()->json('data');

        $this->assertSame($a, $b);
        $this->assertDatabaseCount('orders', 1);
        $body['items'][0]['quantity'] = 1;
        $this->api('POST', '/checkout', $body)->assertStatus(409);
    }

    public function test_checkout_needs_configuration_and_a_valid_session_and_is_rate_limited(): void
    {
        $this->api('POST', '/checkout', $this->payload(), ['X-Customer-Token' => 'vencido'])->assertStatus(401)->assertJsonPath('code', 'session_expired');
        config(['mercadopago.access_token' => null]);
        $this->api('POST', '/checkout', $this->payload())->assertStatus(503);
        $this->assertDatabaseCount('orders', 0);
        for ($i = 0; $i < 8; $i++) {
            $this->api('POST', '/checkout', $this->payload());
        }
        $this->api('POST', '/checkout', $this->payload())->assertStatus(429);
        $this->json('POST', '/api/v1/checkout', [])->assertStatus(401);
    }

    public function test_if_mercado_pago_fails_the_retry_reuses_the_order(): void
    {
        $ok = $this->mp;
        Http::swap($down = new Factory());
        $down->fake(['*' => Http::response('x', 500)]);
        $body = $this->payload();
        $this->api('POST', '/checkout', $body)->assertStatus(502);

        Http::swap($up = new Factory());
        $up->fake(['*' => Http::response(['id' => 'p', 'init_point' => 'https://mp.test/ok'])]);
        $this->api('POST', '/checkout', $body)->assertCreated()->assertJsonPath('data.payment_url', 'https://mp.test/ok');
        $this->assertDatabaseCount('orders', 1);
    }

    public function test_the_result_page_requires_the_access_token_and_can_pay_again(): void
    {
        $r = $this->api('POST', '/checkout', $this->payload())->json('data');
        $number = $r['order_number'];

        $this->api('GET', "/checkout/{$number}")->assertNotFound();
        $this->api('GET', "/checkout/{$number}?access_token=malo")->assertNotFound();
        $d = $this->api('GET', "/checkout/{$number}?access_token={$r['access_token']}")->assertOk()->json('data');
        $this->assertSame([$number, 'pending_payment', 23000, true], [$d['number'], $d['status'], $d['total'], $d['can_pay']]);
        $this->assertStringNotContainsString('ana@correo.cl', json_encode($d));

        $this->api('POST', "/checkout/{$number}/pay?access_token={$r['access_token']}")->assertOk()->assertJsonStructure(['data' => ['payment_url']]);
        $this->api('POST', "/checkout/{$number}/pay?access_token=malo")->assertNotFound();

        $this->webhook((string) $this->payment(Order::first())['id']);
        $this->api('POST', "/checkout/{$number}/pay?access_token={$r['access_token']}")->assertStatus(409);
    }

    // ---- pagos ----

    public function test_an_invalid_or_missing_signature_changes_nothing(): void
    {
        $order = $this->buy();
        $id = (string) $this->payment($order)['id'];

        $this->webhook($id, ['signature' => 'falsa'])->assertStatus(401);
        $this->postJson("/api/webhooks/mercadopago?data.id={$id}&type=payment")->assertStatus(401);
        // Una firma válida para otro id tampoco sirve.
        $this->webhook($id, ['signature' => hash_hmac('sha256', 'id:5;request-id:req-1;ts:1700000000;', self::SECRET)])->assertStatus(401);
        $this->assertSame('pending_payment', $order->fresh()->status);

        config(['mercadopago.webhook_secret' => '']);
        $this->webhook($id)->assertStatus(503);
    }

    public function test_an_approved_payment_marks_the_order_paid_with_the_real_fee(): void
    {
        $order = $this->paidOrder();

        $this->assertSame('paid', $order->status);
        $this->assertSame([800.0, 2500.0, 19700.0], [(float) $order->sale_fees, (float) $order->shipping_cost, (float) $order->received_amount]);   // 23.000 − 800 − 2.500
        $this->assertNotNull($order->webOrder->paid_at);
        Mail::assertSent(PedidoWeb::class, fn ($m) => $m->kind === 'paid' && $m->hasTo('ana@correo.cl') && str_contains($m->render(), $order->platform_order_id));
        Mail::assertSent(PedidoWeb::class, fn ($m) => $m->kind === 'store' && $m->hasTo('tienda@gyc.test'));
    }

    public function test_a_duplicated_webhook_is_idempotent(): void
    {
        $order = $this->buy();
        $id = (string) $this->payment($order)['id'];

        $this->webhook($id)->assertOk()->assertJsonPath('result', 'paid');
        $paidAt = $order->webOrder->fresh()->paid_at;
        $this->travel(5)->minutes();
        $this->webhook($id)->assertOk()->assertJsonPath('result', 'unchanged');

        Mail::assertSent(PedidoWeb::class, 2);                                   // cliente y tienda, una sola vez
        $this->assertEquals($paidAt, $order->webOrder->fresh()->paid_at);
    }

    public function test_the_paid_and_store_emails_carry_a_pdf_receipt(): void
    {
        $order = $this->paidOrder();

        Mail::assertSent(PedidoWeb::class, function ($m) use ($order) {
            if ($m->kind !== 'paid') {
                return false;
            }
            $att = $m->attachments();

            return count($att) === 1 && $att[0]->as === "Comprobante-{$order->platform_order_id}.pdf" && $att[0]->mime === 'application/pdf';
        });
        Mail::assertSent(PedidoWeb::class, fn ($m) => $m->kind === 'store' && count($m->attachments()) === 1 && str_contains($m->render(), 'Nueva orden #' . $order->platform_order_id));
    }

    public function test_the_receipt_pdf_is_a_valid_pdf_with_the_order_number(): void
    {
        $order = $this->paidOrder();
        $order = $order->fresh(['sales.product', 'webOrder']);
        $html = view('pdfs.comprobante-pedido-web', ['order' => $order])->render();
        $data = \Barryvdh\DomPDF\Facade\Pdf::loadHTML($html)->output();

        $this->assertStringContainsString($order->platform_order_id, $html);
        $this->assertStringStartsWith('%PDF', $data);
        $this->assertGreaterThan(1500, strlen($data));
    }

    public function test_a_different_amount_or_currency_never_marks_it_paid(): void
    {
        $order = $this->buy();

        $this->webhook((string) $this->payment($order, ['transaction_amount' => 100.0])['id'])->assertJsonPath('result', 'mismatch');
        $this->webhook((string) $this->payment($order, ['currency_id' => 'USD'])['id'])->assertJsonPath('result', 'mismatch');
        $this->assertSame('pending_payment', $order->fresh()->status);
        $this->assertNotNull($order->webOrder->fresh()->review_note);
        Mail::assertNotSent(PedidoWeb::class, fn ($m) => $m->kind === 'paid');
    }

    public function test_unknown_payments_and_foreign_references_are_ignored_and_api_errors_ask_for_a_retry(): void
    {
        $order = $this->buy();

        $this->webhook('123456')->assertOk()->assertJsonPath('result', 'ignored');
        $this->webhook((string) $this->payment($order, ['external_reference' => 'OTRA-1'])['id'])->assertJsonPath('result', 'ignored');

        Http::swap($down = new Factory());
        $down->fake(['*' => Http::response('x', 500)]);
        $this->webhook('777')->assertStatus(500);
    }

    public function test_pending_rejected_and_then_approved(): void
    {
        $order = $this->buy();

        $this->webhook((string) $this->payment($order, ['status' => 'rejected'])['id']);
        $this->assertSame('rejected', $order->fresh()->status);
        $pending = (string) $this->payment($order, ['status' => 'pending'])['id'];
        $this->webhook($pending);
        $this->assertSame('pending_payment', $order->fresh()->status);
        $this->webhook('1000');                                                    // el rechazo viejo no pisa el pago en curso
        $this->assertSame('pending_payment', $order->fresh()->status);

        $this->payments[$pending]['status'] = 'approved';
        $this->webhook($pending);
        $this->assertSame('paid', $order->fresh()->status);
        $this->webhook('1000');
        $this->assertSame('paid', $order->fresh()->status);
    }

    public function test_a_second_approved_payment_is_flagged_without_touching_the_order(): void
    {
        $order = $this->paidOrder();

        $this->webhook((string) $this->payment($order)['id'])->assertJsonPath('result', 'review');

        $this->assertSame(['paid', 800.0], [$order->fresh()->status, (float) $order->fresh()->sale_fees]);
        $this->assertStringContainsString('duplicado', $order->webOrder->fresh()->review_note);
        Mail::assertSent(PedidoWeb::class, fn ($m) => $m->kind === 'review');
    }

    public function test_partial_refund_full_refund_and_chargeback(): void
    {
        $order = $this->paidOrder();
        $id = (string) $order->webOrder->mp_payment_id;

        $this->payments[$id]['transaction_amount_refunded'] = 5000;
        $this->webhook($id);
        $this->assertSame(['paid', 5000.0], [$order->fresh()->status, (float) $order->fresh()->refunded_amount]);
        $this->assertTrue($order->fresh()->isCounted());

        $this->payments[$id]['status'] = 'charged_back';
        $this->webhook($id)->assertJsonPath('result', 'refunded');
        $this->assertSame(['refunded', 23000.0], [$order->fresh()->status, (float) $order->fresh()->refunded_amount]);
        $this->assertFalse($order->fresh()->isCounted());
        $this->assertStringContainsString('Contracargo', $order->webOrder->fresh()->review_note);
    }

    public function test_reconcile_recovers_lost_webhooks_and_expires_unpaid_orders(): void
    {
        $lost = $this->buy();
        $unpaid = $this->buy();
        $cash = $this->buy();
        $this->payment($lost);
        $this->payment($cash, ['status' => 'pending']);
        $this->travel(25)->hours();

        $this->artisan('web:reconcile')->assertSuccessful();

        $this->assertSame(['paid', 'expired', 'pending_payment'], [$lost->fresh()->status, $unpaid->fresh()->status, $cash->fresh()->status]);
        $this->travel(7)->days();
        $this->artisan('web:reconcile');
        $this->assertSame('expired', $cash->fresh()->status);

        // Pago tardío: el dinero entró, así que queda pagada y marcada para revisar.
        $this->webhook((string) $this->payment($unpaid)['id']);
        $this->assertSame('paid', $unpaid->fresh()->status);
        $this->assertNotNull($unpaid->webOrder->fresh()->review_note);
    }

    public function test_reconcile_does_not_expire_when_mercado_pago_cannot_be_reached(): void
    {
        $order = $this->buy();
        $this->travel(25)->hours();
        Http::swap($down = new Factory());
        $down->fake(['*' => Http::response('x', 500)]);

        $this->artisan('web:reconcile')->assertFailed();
        $this->assertSame('pending_payment', $order->fresh()->status);
    }

    public function test_reconcile_paid_finds_refunds(): void
    {
        $order = $this->paidOrder();
        $this->payments[$order->webOrder->mp_payment_id]['status'] = 'refunded';

        $this->artisan('web:reconcile --paid')->assertSuccessful();
        $this->assertSame('refunded', $order->fresh()->status);
    }

    // ---- totales, bodega y panel ----

    public function test_unpaid_orders_stay_out_of_totals_counters_and_profitability(): void
    {
        $pending = $this->buy();
        $rejected = $this->buy();
        $this->webhook((string) $this->payment($rejected, ['status' => 'rejected'])['id']);
        $expired = $this->buy();
        $expired->update(['status' => 'expired']);

        $this->assertSame(0, Order::counted()->count());
        $this->assertSame(0, Order::pendingFulfillmentByPlatform()['byPlatform']['web']);
        $this->assertFalse($pending->isCounted());

        // Rentabilidad usa GREATEST (MySQL); en SQLite se define para la prueba.
        \Illuminate\Support\Facades\DB::connection()->getPdo()->sqliteCreateFunction('GREATEST', fn (...$v) => max($v));
        $this->actingAs(User::factory()->create());
        $this->get('/rentabilidad?tab=web')->assertOk()->assertInertia(fn ($p) => $p
            ->where('summary.total_gross', 0)->where('summary.cancelled_orders', 0)->where('products', [])->etc());
        $this->patchJson("/orders/{$pending->id}/fulfillment", ['fulfillment_status' => 'prepared'])->assertStatus(422);

        $paid = $this->paidOrder();
        $this->assertSame([$paid->id], Order::counted()->pluck('id')->all());
        $this->assertSame(1, Order::pendingFulfillmentByPlatform()['byPlatform']['web']);
        $this->get('/orders?tab=web')->assertOk()->assertInertia(fn ($p) => $p->has('orders.data', 4)->where('fulfillmentCounts.pending', 1)->etc());
    }

    public function test_dispatching_sends_one_email_with_tracking(): void
    {
        $order = $this->paidOrder();
        $this->actingAs(User::factory()->create());

        $this->patch("/orders/{$order->id}/web", ['tracking_number' => 'ABC123', 'tracking_url' => 'javascript:alert(1)'])->assertSessionHasErrors('tracking_url');
        $this->patch("/orders/{$order->id}/web", ['tracking_carrier' => 'Starken', 'tracking_number' => 'ABC123'])->assertSessionHasNoErrors();
        $this->patchJson("/orders/{$order->id}/fulfillment", ['fulfillment_status' => 'dispatched'])->assertOk();
        $this->patchJson("/orders/{$order->id}/fulfillment", ['fulfillment_status' => 'prepared'])->assertOk();
        $this->patchJson("/orders/{$order->id}/fulfillment", ['fulfillment_status' => 'dispatched'])->assertOk();

        $this->assertCount(1, Mail::sent(PedidoWeb::class, fn ($m) => $m->kind === 'dispatched' && str_contains($m->render(), 'ABC123')));
    }

    // ---- mis compras ----

    public function test_customers_only_see_their_own_web_orders(): void
    {
        $ana = Customer::create(['name' => 'Ana', 'email' => 'ana@correo.cl', 'password' => 'clave-segura-1']);
        $eva = Customer::create(['name' => 'Eva', 'email' => 'eva@correo.cl', 'password' => 'clave-segura-1']);
        $a = ['X-Customer-Token' => app(CustomerAuth::class)->startSession($ana)['token']];
        $e = ['X-Customer-Token' => app(CustomerAuth::class)->startSession($eva)['token']];

        $mine = $this->paidOrder([], $a);
        $this->buy();                                                              // invitado con el mismo correo: no se asocia
        Order::create(['platform' => 'woocommerce', 'platform_order_id' => '55', 'status' => 'completed', 'total' => 1, 'customer_email' => 'ana@correo.cl']);

        $list = $this->api('GET', '/customers/orders', [], $a)->assertOk()->json();
        $this->assertSame([$mine->platform_order_id], array_column($list['data'], 'number'));
        $this->assertSame(['number', 'date', 'status', 'document_type', 'status_label', 'fulfillment_label', 'total', 'items_count'], array_keys($list['data'][0]));
        $this->assertSame(['Pagada', 'En preparación', 2, 1], [$list['data'][0]['status_label'], $list['data'][0]['fulfillment_label'], $list['data'][0]['items_count'], $list['meta']['total']]);

        $d = $this->api('GET', "/customers/orders/{$mine->platform_order_id}", [], $a)->assertOk()->json('data');
        $this->assertSame(['name', 'size', 'color', 'quantity', 'unit_price', 'total', 'product_slug', 'image'], array_keys($d['items'][0]));
        $this->assertSame('Calle 1', $d['shipping']['address']);
        foreach (['sale_fees', 'received', 'mp_payment', 'cost_price', 'review_note'] as $secret) {
            $this->assertStringNotContainsString($secret, json_encode($d));
        }

        $this->api('GET', "/customers/orders/{$mine->platform_order_id}", [], $e)->assertNotFound();
        $this->api('GET', '/customers/orders', [], $e)->assertJsonPath('data', []);
        $this->api('GET', '/customers/orders')->assertStatus(401);

        $this->api('DELETE', '/customers/me', ['password' => 'clave-segura-1'], $a)->assertOk();
        $this->assertNull(WebOrder::where('order_id', $mine->id)->value('customer_id'));
        $this->assertDatabaseHas('orders', ['id' => $mine->id]);
    }

    public function test_shipping_methods_are_managed_by_admins_only(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => false]))->post('/sitio-web/envios', ['name' => 'X', 'price' => 1])->assertForbidden();

        $this->actingAs(User::factory()->create());
        $this->post('/sitio-web/envios', ['name' => 'Regiones', 'price' => 5000, 'regions' => ['Biobío', ' ']])->assertSessionHasNoErrors();
        $m = ShippingMethod::where('name', 'Regiones')->first();
        $this->assertSame(['Biobío'], $m->regions);
        $this->patch("/sitio-web/envios/{$m->id}", ['name' => 'Regiones', 'price' => -1])->assertSessionHasErrors('price');
        $this->delete("/sitio-web/envios/{$m->id}")->assertSessionHas('success');
        $this->get('/sitio-web')->assertOk()->assertInertia(fn ($p) => $p->has('shipping', 1)->etc());
    }

    protected function invoice(array $over = []): array
    {
        return $over + [
            'rut' => '76.123.456-K', 'business_name' => 'Textiles Sur SpA', 'activity' => 'Venta de ropa',
            'address' => 'Av. Industrial 123', 'commune' => 'Maipú', 'city' => 'Santiago', 'email' => 'contabilidad@sur.cl',
        ];
    }

    public function test_rut_check_digit_uses_modulo_11(): void
    {
        $this->assertSame('5', \App\Support\Rut::dv('12345678'));
        $this->assertSame('1', \App\Support\Rut::dv('11111111'));
        $this->assertSame('K', \App\Support\Rut::dv('6'));
        $this->assertTrue(\App\Support\Rut::isValid('12.345.678-5'));
        $this->assertTrue(\App\Support\Rut::isValid('12345678-5'));
        $this->assertFalse(\App\Support\Rut::isValid('12.345.678-4'));
        $this->assertFalse(\App\Support\Rut::isValid('abc'));
        $this->assertSame('12.345.678-5', \App\Support\Rut::format('123456785'));
    }

    public function test_a_boleta_is_the_default_and_stores_no_invoice_data(): void
    {
        $order = $this->buy(['invoice' => $this->invoice(['rut' => '12.345.678-5'])]);
        $web = $order->webOrder;

        $this->assertSame('boleta', $web->document_type);
        $this->assertNull($web->invoice_rut);
        $this->assertNull($web->invoiceData());
    }

    public function test_a_factura_is_stored_apart_from_shipping_data_with_a_formatted_rut(): void
    {
        $order = $this->buy(['document_type' => 'factura', 'invoice' => $this->invoice(['rut' => '123456785'])]);
        $web = $order->webOrder;

        $this->assertSame('factura', $web->document_type);
        $this->assertSame('12.345.678-5', $web->invoice_rut);
        $this->assertSame('Textiles Sur SpA', $web->invoice_business_name);
        $this->assertSame('contabilidad@sur.cl', $web->invoice_email);
        $this->assertSame('Calle 1', $web->address);                       // el envío no se mezcla
        $this->assertSame(1, \App\Models\WebOrder::invoiceRequested()->count());
    }

    public function test_a_factura_requires_every_field_but_the_email_and_a_valid_rut(): void
    {
        $r = $this->api('POST', '/checkout', $this->payload(['document_type' => 'factura']))->assertStatus(422);
        foreach (['invoice', 'invoice.rut', 'invoice.business_name', 'invoice.activity', 'invoice.address', 'invoice.commune', 'invoice.city'] as $f) {
            $r->assertJsonValidationErrorFor($f);
        }
        $r->assertJsonMissingValidationErrors('invoice.email');

        $this->api('POST', '/checkout', $this->payload(['document_type' => 'factura', 'invoice' => $this->invoice(['rut' => '12.345.678-4'])]))
            ->assertStatus(422)->assertJsonValidationErrorFor('invoice.rut');
        $this->api('POST', '/checkout', $this->payload(['document_type' => 'factura', 'invoice' => $this->invoice(['email' => 'no-es-correo', 'rut' => '12.345.678-5'])]))
            ->assertStatus(422)->assertJsonValidationErrorFor('invoice.email');
        $this->api('POST', '/checkout', $this->payload(['document_type' => 'otro']))->assertStatus(422)->assertJsonValidationErrorFor('document_type');

        $this->api('POST', '/checkout', $this->payload(['document_type' => 'factura', 'invoice' => $this->invoice(['rut' => '12.345.678-5', 'email' => null])]))->assertCreated();
        $this->assertSame(1, Order::where('platform', 'web')->count());
    }

    public function test_the_document_type_is_part_of_the_idempotency_check(): void
    {
        $key = 'misma-clave-1234';
        $this->api('POST', '/checkout', $this->payload(['idempotency_key' => $key]))->assertCreated();
        $this->api('POST', '/checkout', $this->payload(['idempotency_key' => $key, 'document_type' => 'factura', 'invoice' => $this->invoice(['rut' => '12.345.678-5'])]))->assertStatus(409);
    }

    public function test_document_type_is_exposed_but_tax_data_only_to_the_owner_session(): void
    {
        $ana = \App\Models\Customer::create(['name' => 'Ana', 'email' => 'ana@correo.cl', 'password' => 'secreto-1234']);
        $headers = ['X-Customer-Token' => app(CustomerAuth::class)->startSession($ana)['token']];
        $order = $this->buy(['document_type' => 'factura', 'invoice' => $this->invoice(['rut' => '12.345.678-5'])], $headers);
        $web = $order->webOrder;

        $public = $this->api('GET', "/checkout/{$order->platform_order_id}?access_token=" . $web->accessToken())->assertOk()->json('data');
        $this->assertSame('factura', $public['document_type']);
        $this->assertArrayNotHasKey('invoice', $public);
        $this->assertStringNotContainsString('12.345.678-5', json_encode($public));

        $mine = $this->api('GET', "/customers/orders/{$order->platform_order_id}", [], $headers)->assertOk()->json('data');
        $this->assertSame('factura', $mine['document_type']);
        $this->assertSame('Textiles Sur SpA', $mine['invoice']['business_name']);

        $list = $this->api('GET', '/customers/orders', [], $headers)->assertOk()->json('data');
        $this->assertSame('factura', $list[0]['document_type']);
        $this->assertArrayNotHasKey('invoice', $list[0]);
    }

    public function test_the_admin_order_list_carries_the_invoice_data(): void
    {
        $this->actingAs(\App\Models\User::factory()->create(['is_admin' => true]));
        $order = $this->buy(['document_type' => 'factura', 'invoice' => $this->invoice(['rut' => '12.345.678-5'])]);

        $this->get('/orders?tab=web')->assertOk()->assertInertia(fn ($p) => $p
            ->where('orders.data.0.web.document_type', 'factura')
            ->where('orders.data.0.web.invoice_rut', '12.345.678-5')
            ->where('orders.data.0.web.invoice_business_name', 'Textiles Sur SpA')
            ->etc());
    }

    public function test_blue_express_tables_follow_the_zone_guide(): void
    {
        $home = \App\Support\BlueExpressRates::home();
        $point = \App\Support\BlueExpressRates::point();

        $this->assertSame(5600, $home['Valparaíso']['S']);                       // Santiago → Centro, talla S
        $this->assertSame(4200, $home['Metropolitana de Santiago']['S']);
        $this->assertSame(9500, $home['Aysén']['S']);
        $this->assertSame(9500, $home['Arica y Parinacota']['S']);               // extremo norte = extremo sur
        $this->assertSame(17000, $home['Magallanes y de la Antártica Chilena']['L']);
        $this->assertSame(3700, $point['Metropolitana de Santiago']['S']);
        $this->assertSame(5100, $point['Biobío']['S']);
        $this->assertSame(16500, $point['Aysén']['L']);
        $this->assertSame(['XS', 'S', 'M', 'L'], array_keys($home['Maule']));
        $this->assertCount(16, $home);
    }
}
