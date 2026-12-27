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
}
