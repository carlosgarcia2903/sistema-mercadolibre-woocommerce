<?php

namespace Tests\Feature;

use App\Mail\PedidoWeb;
use App\Models\Order;
use App\Models\Product;
use App\Models\ShippingMethod;
use App\Models\User;
use App\Models\WebOrder;
use App\Models\WebpayTransaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class WebpayTest extends TestCase
{
    use RefreshDatabase;

    protected Factory $http;
    protected $variant;
    protected ShippingMethod $shipping;
    /** @var array<int, array{method: string, url: string, body: array, headers: array}> */
    protected array $calls = [];
    /** Lo que responde Transbank al confirmar (PUT) y al consultar (GET), por token */
    protected array $commit = [];
    protected array $statuses = [];
    protected ?array $refundReply = null;
    protected int $created = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Mail::fake();
        config([
            'site.api_token' => 'tok-sitio', 'site.public_url' => 'https://gyc.test', 'site.hide_out_of_stock' => false,
            'mercadopago.access_token' => '', 'mail.orders_to' => 'tienda@gyc.test',
            'webpay.commerce_code' => '597055555532', 'webpay.api_secret' => 'secreto-de-prueba', 'webpay.environment' => 'integration',
            'webpay.return_url' => 'https://sistema.test/webpay/return', 'webpay.fee_percent' => 0,
        ]);

        Http::swap($this->http = new Factory());
        $this->http->fake(function (Request $request) {
            $this->calls[] = ['method' => $request->method(), 'url' => $request->url(), 'body' => $request->data(), 'headers' => $request->headers()];
            $token = basename(parse_url($request->url(), PHP_URL_PATH));
            if (str_ends_with($request->url(), '/refunds')) {
                return $this->refundReply ? Http::response($this->refundReply) : Http::response(['error_message' => 'Invalid amount'], 422);
            }
            if ($request->method() === 'POST') {
                $this->created++;

                return Http::response(['token' => 'tok' . str_pad((string) $this->created, 61, 'a'), 'url' => 'https://webpay3gint.transbank.cl/webpayserver/initTransaction']);
            }
            if ($request->method() === 'PUT') {
                return isset($this->commit[$token]) ? Http::response($this->commit[$token]) : Http::response(['error_message' => 'Transaction already locked'], 422);
            }

            return isset($this->statuses[$token]) ? Http::response($this->statuses[$token]) : Http::response(['error_message' => 'not found'], 404);
        });

        $p = Product::create(['name' => 'Body', 'slug' => 'body', 'source' => 'catalogo', 'status' => 'active', 'price' => 0]);
        $this->variant = $p->variants()->create(['size' => 'S', 'color' => 'Blanco', 'sale_price' => 10000, 'cost_price' => 4000, 'stock' => 5]);
        $this->shipping = ShippingMethod::create(['name' => 'Courier', 'price' => 3000, 'seller_cost' => 2500, 'free_from' => 50000]);
    }

    protected function api(string $method, string $path, array $data = [])
    {
        return $this->json($method, "/api/v1{$path}", $data, ['Authorization' => 'Bearer tok-sitio', 'X-Client-Ip' => '10.1.1.1']);
    }

    protected function payload(array $over = []): array
    {
        return array_replace_recursive([
            'idempotency_key' => 'clave-' . uniqid(),
            'customer' => ['name' => 'Ana', 'email' => 'ana@correo.cl', 'phone' => '+56 9 1111 2222'],
            'shipping' => ['method_id' => $this->shipping->id, 'address' => 'Calle 1', 'commune' => 'Maipú', 'region' => 'Metropolitana', 'notes' => ''],
            'items' => [['variant_id' => $this->variant->id, 'quantity' => 2]],
            'payment_method' => 'webpay',
        ], $over);
    }

    /** Compra con Webpay: devuelve [orden, intento de pago]. */
    protected function buy(array $over = []): array
    {
        $res = $this->api('POST', '/checkout', $this->payload($over))->assertCreated();
        $order = Order::where('platform_order_id', $res->json('data.order_number'))->first();

        return [$order, $order->webOrder->webpayTransactions()->latest('id')->first(), $res];
    }

    protected function approved(WebpayTransaction $tx, array $over = []): array
    {
        return $over + [
            'vci' => 'TSY', 'amount' => $tx->amount, 'status' => 'AUTHORIZED', 'buy_order' => $tx->buy_order, 'session_id' => 'x',
            'card_detail' => ['card_number' => '6623'], 'accounting_date' => '1219', 'transaction_date' => '2026-12-19T10:00:00.000Z',
            'authorization_code' => '1213', 'payment_type_code' => 'VN', 'response_code' => 0, 'installments_number' => 0,
        ];
    }

    protected function back(array $params)
    {
        return $this->post('/webpay/return', $params);
    }

    public function test_only_configured_gateways_are_offered(): void
    {
        $this->api('GET', '/payment-methods')->assertOk()->assertJsonPath('data.0.id', 'webpay')->assertJsonCount(1, 'data');

        config(['mercadopago.access_token' => 'TEST-token']);
        $this->api('GET', '/payment-methods')->assertJsonCount(2, 'data')->assertJsonPath('data.0.id', 'mercadopago');

        config(['webpay.commerce_code' => '']);
        $this->api('GET', '/payment-methods')->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', 'mercadopago');
    }

    public function test_checkout_with_webpay_creates_the_transaction_with_server_side_amounts(): void
    {
        [$order, $tx, $res] = $this->buy(['items' => [['quantity' => 2]]]);

        $this->assertSame('webpay', $res->json('data.payment_method'));
        $this->assertSame('https://webpay3gint.transbank.cl/webpayserver/initTransaction', $res->json('data.payment_url'));
        $this->assertSame($tx->token, $res->json('data.payment_token'));      // el sitio lo envía por POST como token_ws
        $this->assertSame('WEB-00001', $tx->buy_order);
        $this->assertSame(23000, $tx->amount);                      // 2 × 10.000 + 3.000 de envío, calculado aquí
        $this->assertSame('webpay', $order->webOrder->payment_gateway);

        $create = $this->calls[0];
        $this->assertSame('POST', $create['method']);
        $this->assertSame('https://webpay3gint.transbank.cl/rswebpaytransaction/api/webpay/v1.2/transactions', $create['url']);
        $this->assertSame('597055555532', $create['headers']['Tbk-Api-Key-Id'][0]);
        $this->assertSame('secreto-de-prueba', $create['headers']['Tbk-Api-Key-Secret'][0]);
        $this->assertSame(['buy_order' => 'WEB-00001', 'session_id' => 'WEB-00001', 'amount' => 23000, 'return_url' => 'https://sistema.test/webpay/return'], $create['body']);
    }

    public function test_an_approved_payment_is_committed_with_transbank_and_marks_the_order_paid(): void
    {
        config(['webpay.fee_percent' => 3.5]);
        [$order, $tx] = $this->buy();
        $this->commit[$tx->token] = $this->approved($tx);

        $res = $this->back(['token_ws' => $tx->token]);

        $res->assertRedirect('https://gyc.test/checkout/resultado?order=WEB-00001&token=' . $order->webOrder->accessToken());
        $order->refresh();
        $this->assertSame(WebOrder::PAID, $order->status);
        $this->assertEquals(805, $order->sale_fees);                                  // 3,5 % de 23.000
        $this->assertEquals(23000 - 805 - 2500, $order->received_amount);
        $web = $order->webOrder->fresh();
        $this->assertSame('webpay', $web->payment_gateway);
        $this->assertSame('authorized', $web->payment_status);
        $this->assertSame('Crédito · ****6623 · aut. 1213', $web->payment_detail);
        $this->assertNotNull($web->paid_at);
        $this->assertSame('authorized', $tx->fresh()->status);
        Mail::assertSent(PedidoWeb::class, fn ($m) => $m->kind === 'paid' && $m->hasTo('ana@correo.cl'));
        Mail::assertSent(PedidoWeb::class, fn ($m) => $m->kind === 'store' && $m->hasTo('tienda@gyc.test'));
        $this->assertEquals(3, $this->variant->fresh()->stock);                       // descontó las 2 unidades
    }

    public function test_a_debit_payment_is_described_as_debit(): void
    {
        [$order, $tx] = $this->buy();
        $this->commit[$tx->token] = $this->approved($tx, ['payment_type_code' => 'VD']);

        $this->back(['token_ws' => $tx->token]);

        $this->assertStringStartsWith('Débito', $order->webOrder->fresh()->payment_detail);
    }

    public function test_a_rejected_payment_leaves_the_order_payable(): void
    {
        [$order, $tx] = $this->buy();
        $this->commit[$tx->token] = $this->approved($tx, ['status' => 'FAILED', 'response_code' => -1]);

        $this->back(['token_ws' => $tx->token])->assertRedirect();

        $order->refresh();
        $this->assertSame(WebOrder::REJECTED, $order->status);
        $this->assertTrue($order->webOrder->fresh()->canPay());
        $this->assertSame('failed', $tx->fresh()->status);
        Mail::assertNothingSent();
    }

    public function test_only_status_authorized_with_response_code_zero_counts_as_paid(): void
    {
        [$order, $tx] = $this->buy();
        $this->commit[$tx->token] = $this->approved($tx, ['response_code' => -1]);

        $this->back(['token_ws' => $tx->token]);

        $this->assertNotSame(WebOrder::PAID, $order->fresh()->status);
    }

    public function test_cancelling_at_webpay_does_not_commit_and_keeps_the_order_open(): void
    {
        [$order, $tx] = $this->buy();
        $before = count($this->calls);

        $this->back(['TBK_TOKEN' => $tx->token, 'TBK_ORDEN_COMPRA' => $tx->buy_order, 'TBK_ID_SESION' => 'WEB-00001'])
            ->assertRedirectContains('/checkout/resultado?order=WEB-00001');

        $this->assertCount($before, $this->calls);                                    // no hubo llamadas a Transbank
        $this->assertSame(WebOrder::PENDING, $order->fresh()->status);
        $this->assertSame('aborted', $tx->fresh()->status);
        $this->assertSame('aborted', $order->webOrder->fresh()->payment_status);
    }

    public function test_a_timeout_is_recorded_without_a_token(): void
    {
        [$order, $tx] = $this->buy();

        $this->back(['TBK_ORDEN_COMPRA' => $tx->buy_order, 'TBK_ID_SESION' => 'WEB-00001'])->assertRedirect();

        $this->assertSame('timeout', $tx->fresh()->status);
        $this->assertSame(WebOrder::PENDING, $order->fresh()->status);
    }

    public function test_the_browser_alone_can_never_mark_an_order_paid(): void
    {
        [$order, $tx] = $this->buy();
        // Transbank no confirma nada (sigue INITIALIZED): ningún parámetro del navegador cambia la orden.
        $this->commit[$tx->token] = ['status' => 'INITIALIZED', 'amount' => $tx->amount, 'response_code' => 0];

        $this->back(['token_ws' => $tx->token, 'status' => 'AUTHORIZED', 'response_code' => 0]);

        $this->assertSame(WebOrder::PENDING, $order->fresh()->status);
    }

    public function test_an_unknown_token_is_a_404_and_calls_nothing(): void
    {
        $this->back(['token_ws' => str_repeat('z', 64)])->assertNotFound();
        $this->post('/webpay/return', [])->assertNotFound();

        $this->assertCount(0, $this->calls);
    }

    public function test_returning_twice_does_not_commit_twice(): void
    {
        [$order, $tx] = $this->buy();
        $this->commit[$tx->token] = $this->approved($tx);
        $this->back(['token_ws' => $tx->token]);
        $this->statuses[$tx->token] = $this->approved($tx);

        $this->get('/webpay/return?token_ws=' . $tx->token)->assertRedirect();   // recargar la página de vuelta

        $puts = array_filter($this->calls, fn ($c) => $c['method'] === 'PUT');
        $this->assertCount(1, $puts);
        $this->assertSame(WebOrder::PAID, $order->fresh()->status);
        Mail::assertSent(PedidoWeb::class, 2);                                        // cliente y tienda, una sola vez
    }

    public function test_an_order_already_paid_is_not_committed_again_by_an_older_attempt(): void
    {
        [$order, $first] = $this->buy();
        $this->api('POST', "/checkout/{$order->platform_order_id}/pay?access_token=" . $order->webOrder->accessToken(), ['payment_method' => 'webpay'])->assertOk();
        $second = $order->webOrder->webpayTransactions()->latest('id')->first();
        $this->assertSame('WEB-00001-2', $second->buy_order);
        $this->assertNotSame($first->token, $second->token);

        $this->commit[$second->token] = $this->approved($second);
        $this->back(['token_ws' => $second->token]);
        $this->assertSame(WebOrder::PAID, $order->fresh()->status);

        $this->commit[$first->token] = $this->approved($first);
        $this->back(['token_ws' => $first->token])->assertRedirect();                // pagó también en la pestaña vieja

        $this->assertCount(1, array_filter($this->calls, fn ($c) => $c['method'] === 'PUT'));
        $this->assertSame('unused', $first->fresh()->status);
    }

    public function test_a_payment_that_does_not_match_the_order_total_is_flagged_not_paid(): void
    {
        [$order, $tx] = $this->buy();
        $this->commit[$tx->token] = $this->approved($tx, ['amount' => 1000]);

        $this->back(['token_ws' => $tx->token]);

        $this->assertNotSame(WebOrder::PAID, $order->fresh()->status);
        $this->assertStringContainsString('no calza', $order->webOrder->fresh()->review_note);
        Mail::assertSent(PedidoWeb::class, fn ($m) => $m->kind === 'review');
    }

    public function test_reconcile_recovers_a_payment_confirmed_but_never_recorded(): void
    {
        [$order, $tx] = $this->buy();
        $this->statuses[$tx->token] = $this->approved($tx);                           // el cliente pagó pero su navegador no volvió

        $this->artisan('web:reconcile')->assertSuccessful();

        $this->assertSame(WebOrder::PAID, $order->fresh()->status);
    }

    public function test_requesting_an_unavailable_gateway_is_a_422_and_creates_nothing(): void
    {
        $this->api('POST', '/checkout', $this->payload(['payment_method' => 'mercadopago']))->assertStatus(422)->assertJsonPath('errors.payment_method.0', 'Elige otra forma de pago.');

        $this->assertSame(0, Order::count());
    }

    public function test_without_any_gateway_the_checkout_answers_503(): void
    {
        config(['webpay.commerce_code' => '']);

        $this->api('POST', '/checkout', $this->payload(['payment_method' => null]))->assertStatus(503);
    }

    /** Orden de $23.000 pagada con Webpay. */
    protected function paid(): array
    {
        [$order, $tx] = $this->buy();
        $this->commit[$tx->token] = $this->approved($tx);
        $this->back(['token_ws' => $tx->token]);

        return [$order->fresh(), $tx->fresh()];
    }

    protected function refundAs(bool $admin, Order $order, int $amount)
    {
        $user = User::factory()->create();
        $user->forceFill(['is_admin' => $admin])->save();

        return $this->actingAs($user)->postJson("/orders/{$order->id}/webpay/refund", ['amount' => $amount]);
    }

    public function test_a_partial_refund_keeps_the_order_paid_and_a_second_one_completes_it(): void
    {
        [$order] = $this->paid();

        $this->refundReply = ['type' => 'NULLIFIED', 'response_code' => 0, 'balance' => 20000, 'nullified_amount' => 3000];
        $this->refundAs(true, $order, 3000)->assertOk()->assertJsonPath('refundable', 20000);
        $order->refresh();
        $this->assertSame(WebOrder::PAID, $order->status);
        $this->assertEquals(3000, $order->refunded_amount);
        $this->assertEquals(3, $this->variant->fresh()->stock);

        $this->refundReply = ['type' => 'NULLIFIED', 'response_code' => 0, 'balance' => 0, 'nullified_amount' => 20000];
        $this->refundAs(true, $order, 20000)->assertOk()->assertJsonPath('status', WebOrder::REFUNDED);
        $this->assertEquals(23000, $order->fresh()->refunded_amount);
        $this->assertEquals(5, $this->variant->fresh()->stock);      // devolución total: vuelve el stock
    }

    public function test_a_reversal_refunds_the_whole_order(): void
    {
        [$order] = $this->paid();
        $this->refundReply = ['type' => 'REVERSED'];

        $this->refundAs(true, $order, 23000)->assertOk();

        $this->assertSame(WebOrder::REFUNDED, $order->fresh()->status);
        $this->assertEquals(23000, $order->fresh()->refunded_amount);
    }

    public function test_refunds_are_limited_to_admins_and_to_what_is_left(): void
    {
        [$order] = $this->paid();
        $this->refundReply = ['type' => 'REVERSED'];

        $this->refundAs(false, $order, 1000)->assertForbidden();
        $this->refundAs(true, $order, 23001)->assertStatus(422);
        $this->refundReply = null;
        $this->refundAs(true, $order, 1000)->assertStatus(422);      // Transbank lo rechaza

        $this->assertEquals(0, $order->fresh()->refunded_amount);
        $this->assertSame(WebOrder::PAID, $order->fresh()->status);
    }

    public function test_refunds_made_in_the_transbank_portal_are_picked_up_by_reconcile(): void
    {
        [$order, $tx] = $this->paid();
        $this->statuses[$tx->token] = $this->approved($tx, ['status' => 'PARTIALLY_NULLIFIED', 'balance' => 18000]);

        $this->artisan('web:reconcile', ['--paid' => true]);
        $this->assertEquals(5000, $order->fresh()->refunded_amount);
        $this->assertSame(WebOrder::PAID, $order->fresh()->status);

        $this->statuses[$tx->token] = $this->approved($tx, ['status' => 'REVERSED']);
        $this->artisan('web:reconcile', ['--paid' => true]);
        $this->assertSame(WebOrder::REFUNDED, $order->fresh()->status);
    }
}
