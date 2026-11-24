<?php

namespace Tests\Feature\Stock;

use App\Models\Order;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\Stock\StockOrderSync;
use Illuminate\Support\Facades\Http;

/** Los puntos donde el stock se actualiza solo: POS, cancelaciones tardías de ML y cambio de estado en WooCommerce. */
class StockHooksTest extends StockTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::factory()->create());
    }

    protected function posVariant(): \App\Models\ProductVariant
    {
        $pos = Product::create(['name' => 'Polera', 'source' => 'presencial', 'price' => 0]);

        return $pos->variants()->create(['size' => 'M', 'sale_price' => 5000]);
    }

    public function test_a_pos_sale_discounts_the_linked_master_variant(): void
    {
        $master = $this->variant(10);
        $pos = $this->posVariant();
        $this->link('presencial', (string) $pos->id, $master);

        $this->post('/pos/checkout', ['items' => [['variant_id' => $pos->id, 'quantity' => 3]]])->assertSessionHasNoErrors();

        $this->assertSame(7, $master->fresh()->stock);
        $order = Order::where('platform', 'presencial')->first();
        $this->assertSame("order:{$order->id}", StockMovement::first()->ref);
        $this->assertStringContainsString('Venta presencial #PDV-00001', StockMovement::first()->note);
    }

    public function test_a_pos_sale_without_a_link_still_works_and_touches_nothing(): void
    {
        $master = $this->variant(10);
        $pos = $this->posVariant();

        $this->post('/pos/checkout', ['items' => [['variant_id' => $pos->id, 'quantity' => 2]]])->assertSessionHasNoErrors();

        $this->assertSame(1, Order::where('platform', 'presencial')->count());
        $this->assertSame(10, $master->fresh()->stock);
        $this->assertSame(0, StockMovement::count());
    }

    public function test_a_pos_sale_larger_than_the_stock_is_still_charged(): void
    {
        $master = $this->variant(2);
        $pos = $this->posVariant();
        $this->link('presencial', (string) $pos->id, $master);

        $this->post('/pos/checkout', ['items' => [['variant_id' => $pos->id, 'quantity' => 5]]])->assertSessionHasNoErrors();

        $this->assertSame(0, $master->fresh()->stock);                           // la venta física ya ocurrió
        $this->assertSame(1, Order::where('platform', 'presencial')->count());
        $this->assertSame(3, StockMovement::first()->meta['oversold']);
    }

    public function test_a_stock_failure_never_blocks_the_pos_sale(): void
    {
        $pos = $this->posVariant();
        $this->app->bind(StockOrderSync::class, fn () => new class extends StockOrderSync {
            public function __construct() {}
            public function apply(Order $order): array
            {
                throw new \RuntimeException('falla');
            }
        });

        $this->post('/pos/checkout', ['items' => [['variant_id' => $pos->id, 'quantity' => 1]]])->assertSessionHasNoErrors();

        $this->assertSame(1, Order::where('platform', 'presencial')->count());
    }

    public function test_the_ml_updates_sync_gives_stock_back_when_ml_reports_a_late_cancellation(): void
    {
        config(['services.mercadolibre.user_id' => '123', 'services.mercadolibre.token' => 't', 'services.mercadolibre.url' => 'https://api.mercadolibre.com']);
        $master = $this->variant(10);
        $this->link('mercadolibre', 'MLC1', $master);
        $order = $this->order('mercadolibre', [['id' => 'MLC1', 'qty' => 2]], number: '5000001');
        app(StockOrderSync::class)->apply($order);
        $this->assertSame(8, $master->fresh()->stock);

        Http::fake(['*/orders/search*' => Http::response([
            'results' => [['id' => '5000001', 'status' => 'cancelled', 'payments' => []]],
            'paging' => ['total' => 1],
        ])]);

        $this->artisan('sync:ml-updates')->assertSuccessful();

        $this->assertSame('cancelled', $order->fresh()->status);
        $this->assertSame(10, $master->fresh()->stock);
        $this->assertSame(['sale', 'cancel'], StockMovement::orderBy('id')->pluck('reason')->all());
    }

    public function test_cancelling_a_woocommerce_order_from_the_panel_gives_stock_back(): void
    {
        config(['services.woocommerce.url' => 'https://tienda.test', 'services.woocommerce.key' => 'ck', 'services.woocommerce.secret' => 'cs']);
        Http::fake(['*' => Http::response(['id' => 1, 'status' => 'cancelled'], 200)]);
        $master = $this->variant(10);
        $this->link('woocommerce', '77', $master);
        $order = $this->order('woocommerce', [['id' => '77', 'qty' => 3]], status: 'processing');
        app(StockOrderSync::class)->apply($order);
        $this->assertSame(7, $master->fresh()->stock);

        $this->patchJson("/orders/{$order->id}/status", ['status' => 'cancelled'])->assertOk();

        $this->assertSame(10, $master->fresh()->stock);
    }

    public function test_the_sync_commands_call_the_stock_hook_after_saving_the_sales(): void
    {
        // Red de seguridad: si alguien quita el enganche de un sync, este test avisa.
        foreach (['SyncMercadoLibre', 'SyncFalabella', 'SyncParis', 'SyncWooCommerce', 'SyncMlUpdates'] as $command) {
            $code = file_get_contents(app_path("Console/Commands/{$command}.php"));
            $this->assertStringContainsString('StockOrderSync::applySafely($order)', $code, "{$command} debe actualizar el stock");
        }
        $this->assertStringContainsString('StockOrderSync::applySafely($order)', file_get_contents(app_path('Http/Controllers/PosController.php')));
        $this->assertStringContainsString('StockOrderSync::applySafely($order)', file_get_contents(app_path('Http/Controllers/OrdersController.php')));
    }
}
