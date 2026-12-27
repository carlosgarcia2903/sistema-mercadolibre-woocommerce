<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class WooCommerceRetiredTest extends TestCase
{
    use RefreshDatabase;

    public function test_old_orders_are_managed_locally_and_nothing_is_synced(): void
    {
        Mail::fake();
        Http::fake();
        config(['services.woocommerce.retired' => true, 'services.woocommerce.url' => 'https://tienda.test']);
        $order = Order::create(['platform' => 'woocommerce', 'platform_order_id' => '9000', 'status' => 'processing', 'total' => 1000, 'currency' => 'CLP', 'customer_email' => 'ana@correo.cl']);

        $this->actingAs(User::factory()->create())->patchJson("/orders/{$order->id}/status", ['status' => 'completed'])->assertOk();
        $this->artisan('sync:woocommerce')->assertSuccessful();

        $this->assertSame('completed', $order->fresh()->status);
        Http::assertNothingSent();
    }

    public function test_old_orders_are_listed_together_with_the_new_store(): void
    {
        $this->withoutVite();
        config(['services.woocommerce.retired' => true]);
        foreach (['woocommerce' => '9000', 'web' => 'WEB-00001'] as $platform => $number) {
            Order::create(['platform' => $platform, 'platform_order_id' => $number, 'status' => 'paid', 'total' => 1000, 'currency' => 'CLP', 'ordered_at' => now()]);
        }

        foreach (['web', 'woocommerce'] as $tab) {
            $this->actingAs(User::factory()->create())->get("/orders?tab={$tab}")
                ->assertInertia(fn ($page) => $page->where('tab', 'web')->has('orders.data', 2));
        }

        config(['services.woocommerce.retired' => false]);
        $this->actingAs(User::factory()->create())->get('/orders?tab=web')->assertInertia(fn ($page) => $page->has('orders.data', 1));
    }

    public function test_pending_counter_of_the_old_store_is_added_to_the_new_one(): void
    {
        config(['services.woocommerce.retired' => true]);
        foreach (['woocommerce' => '9000', 'web' => 'WEB-00001'] as $platform => $number) {
            Order::create(['platform' => $platform, 'platform_order_id' => $number, 'status' => 'paid', 'total' => 1000, 'currency' => 'CLP']);
        }

        $this->assertSame(2, Order::pendingFulfillmentByPlatform()['byPlatform']['web']);
        $this->assertArrayNotHasKey('woocommerce', Order::pendingFulfillmentByPlatform()['byPlatform']);
    }

    public function test_store_order_dates_are_sent_with_their_time_zone(): void
    {
        $this->withoutVite();
        Order::create(['platform' => 'web', 'platform_order_id' => 'WEB-00001', 'status' => 'paid', 'total' => 1000, 'currency' => 'CLP', 'ordered_at' => '2026-12-27 02:03:48']);

        $this->actingAs(User::factory()->create())->get('/orders?tab=web')
            ->assertInertia(fn ($page) => $page->where('orders.data.0.ordered_at', '2026-12-27T02:03:48+00:00'));
    }
}
