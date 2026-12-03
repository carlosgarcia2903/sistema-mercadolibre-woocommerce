<?php

namespace Tests\Feature;

use App\Mail\NuevaOrdenWooCommerce;
use App\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** El aviso de venta de WooCommerce solo sale cuando el pago ya está hecho, y una sola vez. */
class WooCommerceNotifyTest extends TestCase
{
    use RefreshDatabase;

    protected array $orders = [];

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        config(['services.woocommerce.url' => 'https://tienda.test', 'mail.orders_to' => 'tienda@gyc.test']);
        Http::fake(function ($request) {
            if (str_contains($request->url(), '/orders')) {
                parse_str(parse_url($request->url(), PHP_URL_QUERY) ?? '', $q);

                return Http::response(($q['page'] ?? 1) == 1 ? $this->orders : []);
            }

            return Http::response([]);
        });
    }

    protected function wcOrder(int $id, string $status): array
    {
        return [
            'id' => $id, 'status' => $status, 'total' => '9490', 'currency' => 'CLP', 'date_created_gmt' => '2026-12-02T14:30:00',
            'billing' => ['first_name' => 'Ana', 'last_name' => 'Pérez', 'email' => 'ana@correo.cl', 'phone' => '', 'address_1' => 'Calle 1', 'city' => 'Maipú'],
            'shipping' => ['first_name' => 'Ana', 'last_name' => 'Pérez', 'address_1' => 'Calle 1', 'city' => 'Maipú', 'state' => 'RM', 'postcode' => ''],
            'shipping_lines' => [], 'line_items' => [], 'payment_method_title' => 'Tarjeta', 'shipping_total' => '3500',
        ];
    }

    protected function sync(): void
    {
        $this->artisan('sync:woocommerce')->assertSuccessful();
    }

    public function test_a_pending_order_sends_no_email_until_it_turns_processing(): void
    {
        $this->orders = [$this->wcOrder(9759, 'pending')];
        $this->sync();
        $this->sync();
        Mail::assertNotSent(NuevaOrdenWooCommerce::class);
        $this->assertNull(Order::where('platform_order_id', '9759')->first()->new_order_notified_at);

        $this->orders = [$this->wcOrder(9759, 'processing')];
        $this->sync();
        Mail::assertSent(NuevaOrdenWooCommerce::class, fn ($m) => $m->order['id'] === 9759 && $m->hasTo('tienda@gyc.test'));
        $this->assertNotNull(Order::where('platform_order_id', '9759')->first()->new_order_notified_at);
    }

    public function test_it_notifies_only_once_even_if_the_order_keeps_changing(): void
    {
        $this->orders = [$this->wcOrder(1, 'processing')];
        $this->sync();
        $this->sync();
        $this->orders = [$this->wcOrder(1, 'completed')];
        $this->sync();

        Mail::assertSent(NuevaOrdenWooCommerce::class, 1);
    }

    public function test_orders_that_never_get_paid_never_notify(): void
    {
        $this->orders = [$this->wcOrder(2, 'pending'), $this->wcOrder(3, 'on-hold'), $this->wcOrder(4, 'cancelled'), $this->wcOrder(5, 'failed')];
        $this->sync();
        $this->orders = [$this->wcOrder(2, 'cancelled')];
        $this->sync();

        Mail::assertNotSent(NuevaOrdenWooCommerce::class);
    }

    public function test_an_order_that_arrives_already_completed_still_notifies_once(): void
    {
        $this->orders = [$this->wcOrder(6, 'completed')];
        $this->sync();

        Mail::assertSent(NuevaOrdenWooCommerce::class, 1);
    }

    public function test_a_failed_email_is_retried_on_the_next_sync(): void
    {
        $this->orders = [$this->wcOrder(7, 'processing')];
        Mail::shouldReceive('to')->once()->andThrow(new \RuntimeException('SMTP caído'));
        $this->sync();
        $this->assertNull(Order::where('platform_order_id', '7')->first()->new_order_notified_at);
    }
}
