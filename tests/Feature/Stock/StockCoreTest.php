<?php

namespace Tests\Feature\Stock;

use App\Models\Order;
use App\Models\Product;
use App\Models\Sale;
use App\Models\StockLink;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\Stock\StockLinker;
use App\Services\Stock\StockOrderSync;
use App\Services\Stock\StockService;
use Illuminate\Validation\ValidationException;

class StockCoreTest extends StockTestCase
{
    protected function stock(): StockService
    {
        return app(StockService::class);
    }

    protected function sync(): StockOrderSync
    {
        return app(StockOrderSync::class);
    }

    // ---------------- StockService ----------------

    public function test_adjust_changes_stock_and_records_the_movement(): void
    {
        $variant = $this->variant(10);
        $user = User::factory()->create();

        $m = $this->stock()->adjust($variant, -3, 'manual', null, 'Merma', $user->id);

        $this->assertSame(7, $variant->fresh()->stock);
        $this->assertSame([-3, 7, 'manual', 'Merma', $user->id], [$m->delta, $m->stock_after, $m->reason, $m->note, $m->user_id]);
        $this->assertSame(-3, $m->meta['requested']);
    }

    public function test_a_manual_adjustment_cannot_leave_negative_stock(): void
    {
        $variant = $this->variant(2);

        try {
            $this->stock()->adjust($variant, -5, 'manual');
            $this->fail('Debió rechazar el ajuste');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('no puede quedar negativo', $e->errors()['stock'][0]);
        }

        $this->assertSame(2, $variant->fresh()->stock);
        $this->assertSame(0, StockMovement::count());
    }

    public function test_an_oversold_sale_stops_at_zero_and_notes_the_shortfall(): void
    {
        $variant = $this->variant(2);

        $m = $this->stock()->adjust($variant, -5, 'sale', 'order:1');

        $this->assertSame(0, $variant->fresh()->stock);
        $this->assertSame(-2, $m->delta);                 // lo que realmente cambió
        $this->assertSame(3, $m->meta['oversold']);       // lo que un canal vendió sin que hubiera
        $this->assertSame(-5, $m->meta['requested']);
    }

    public function test_two_sales_of_the_last_unit_never_make_stock_negative(): void
    {
        $variant = $this->variant(1);

        $first = $this->stock()->adjust($variant, -1, 'sale', 'order:1');
        $second = $this->stock()->adjust($variant, -1, 'sale', 'order:2');

        $this->assertSame(0, $variant->fresh()->stock);
        $this->assertSame([-1, 0], [$first->delta, $second->delta]);
        $this->assertSame(1, $second->meta['oversold']);
        $this->assertSame(0, StockMovement::min('stock_after'));
    }

    public function test_the_same_reference_is_applied_only_once(): void
    {
        $variant = $this->variant(10);

        $a = $this->stock()->adjust($variant, -2, 'sale', 'order:9');
        $b = $this->stock()->adjust($variant, -2, 'sale', 'order:9');
        $c = $this->stock()->adjust($variant, 2, 'cancel', 'order:9');   // misma ref, otro motivo: es otro movimiento

        $this->assertSame($a->id, $b->id);
        $this->assertSame(10, $variant->fresh()->stock);
        $this->assertSame(2, StockMovement::count());
        $this->assertNotSame($a->id, $c->id);
    }

    public function test_set_records_the_difference_and_does_nothing_if_equal(): void
    {
        $variant = $this->variant(10);

        $m = $this->stock()->set($variant, 4, null, null);
        $this->assertSame(-6, $m->delta);
        $this->assertSame('Conteo: de 10 a 4', $m->note);
        $this->assertSame(4, $variant->fresh()->stock);

        $this->assertNull($this->stock()->set($variant, 4));
        $this->assertSame(1, StockMovement::count());

        $this->expectException(ValidationException::class);
        $this->stock()->set($variant, -1);
    }

    public function test_the_safety_buffer_is_taken_out_of_what_channels_are_offered(): void
    {
        $variant = $this->variant(5);

        config(['stock.safety_buffer' => 2]);
        $this->assertSame(3, $this->stock()->available($variant));

        config(['stock.safety_buffer' => 9]);
        $this->assertSame(0, $this->stock()->available($variant));
    }

    // ---------------- StockLinker ----------------

    public function test_the_most_specific_link_wins_and_matching_ignores_case(): void
    {
        $any = $this->variant(1, 'única', '', 'A', 'P1');
        $bySize = $this->variant(1, '3-6 meses', '', 'B', 'P2');
        $exact = $this->variant(1, '3-6 meses', 'Blanco', 'C', 'P3');
        $this->link('mercadolibre', 'MLC1', $any);
        $this->link('mercadolibre', 'MLC1', $bySize, size: '3-6 meses');
        $this->link('mercadolibre', 'MLC1', $exact, size: '3-6 meses', color: 'Blanco');

        $linker = app(StockLinker::class);

        $this->assertSame($exact->id, $linker->resolveKey('mercadolibre', 'MLC1', '3-6 MESES', 'blanco')->variant_id);
        $this->assertSame($bySize->id, $linker->resolveKey('mercadolibre', 'MLC1', '3-6 meses', 'Rosado')->variant_id);
        $this->assertSame($any->id, $linker->resolveKey('mercadolibre', 'MLC1', '12 meses', 'Rosado')->variant_id);
        $this->assertNull($linker->resolveKey('mercadolibre', 'OTRO'));
        $this->assertNull($linker->resolveKey('falabella', 'MLC1'));      // los enlaces son por canal
    }

    public function test_a_sale_without_a_published_item_id_has_no_key(): void
    {
        $order = $this->order('mercadolibre', [['id' => 'MLC1']]);
        $sale = $order->sales->first();
        $sale->product->update(['source_id' => null]);

        $this->assertNull(app(StockLinker::class)->keyFor($order, $sale->fresh('product')));
    }

    public function test_pos_sales_are_keyed_by_the_pos_variant(): void
    {
        $pos = Product::create(['name' => 'Polera', 'source' => 'presencial', 'price' => 0]);
        $posVariant = $pos->variants()->create(['size' => 'M', 'sale_price' => 5000]);
        $order = Order::create(['platform' => 'presencial', 'platform_order_id' => 'PDV-1', 'status' => 'paid', 'total' => 5000, 'ordered_at' => now()]);
        $sale = Sale::create(['order_id' => $order->id, 'product_id' => $pos->id, 'variant_id' => $posVariant->id, 'size' => 'M', 'quantity' => 1, 'unit_price' => 5000, 'total' => 5000]);

        $key = app(StockLinker::class)->keyFor($order, $sale);

        $this->assertSame(['platform' => 'presencial', 'external_id' => (string) $posVariant->id, 'size' => '', 'color' => ''], $key);
    }

    public function test_changing_a_link_restarts_its_clock_so_old_orders_do_not_count(): void
    {
        $a = $this->variant(5, 'S', 'Rojo', 'A', 'P1');
        $b = $this->variant(5, 'S', 'Azul', 'B', 'P2');
        $linker = app(StockLinker::class);
        $link = $linker->link('mercadolibre', 'MLC1', '', '', $a->id);
        $link->forceFill(['created_at' => now()->subDays(10)])->save();

        $linker->link('mercadolibre', 'MLC1', '', '', $a->id);                 // sin cambio: conserva la fecha
        $this->assertTrue($link->fresh()->created_at->lt(now()->subDays(9)));

        $linker->link('mercadolibre', 'MLC1', '', '', $b->id);                 // apunta a otra variante: empieza de nuevo
        $this->assertTrue($link->fresh()->created_at->gt(now()->subMinute()));
        $this->assertSame(1, StockLink::count());
    }

    public function test_auto_link_by_sku_links_only_unambiguous_matches(): void
    {
        $unique = $this->variant(5, 'S', 'Rojo', 'SKU-UNICO', 'Body');
        $this->variant(5, 'M', 'Rojo', 'SKU-DUP', 'Polera');
        $this->variant(5, 'L', 'Rojo', 'sku-dup', 'Pijama');                    // mismo SKU en otra variante: ambiguo
        $this->order('mercadolibre', [
            ['id' => 'MLC1', 'sku' => 'sku-unico', 'size' => 'S', 'color' => 'Rojo'],
            ['id' => 'MLC2', 'sku' => 'SKU-DUP'],
            ['id' => 'MLC3', 'sku' => null],
            ['id' => 'MLC4', 'sku' => 'NO-EXISTE'],
        ]);

        $created = app(StockLinker::class)->autoLinkBySku();

        $this->assertSame(1, $created);
        $link = StockLink::first();
        $this->assertSame([$unique->id, 'sku', 'MLC1'], [$link->variant_id, $link->source, $link->external_id]);
        $this->assertSame(0, app(StockLinker::class)->autoLinkBySku());         // repetirlo no crea nada
    }

    public function test_unlinked_sales_are_grouped_and_exclude_linked_ignored_and_old_ones(): void
    {
        $variant = $this->variant();
        $this->order('mercadolibre', [['id' => 'MLC1', 'size' => 'S', 'color' => 'Rojo', 'qty' => 2, 'name' => 'Body rojo']]);
        $this->order('mercadolibre', [['id' => 'MLC1', 'size' => 'S', 'color' => 'Rojo', 'qty' => 3, 'name' => 'Body rojo']]);
        $this->order('mercadolibre', [['id' => 'MLC1', 'size' => 'M', 'color' => 'Rojo', 'qty' => 1, 'name' => 'Body rojo']]);
        $this->order('mercadolibre', [['id' => 'LINKED', 'qty' => 1]]);
        $this->order('mercadolibre', [['id' => 'IGNORED', 'qty' => 1]]);
        $this->order('mercadolibre', [['id' => 'VIEJO', 'qty' => 1]], at: now()->subDays(120));
        $this->link('mercadolibre', 'LINKED', $variant);
        $this->link('mercadolibre', 'IGNORED', null);                           // «ignorar» también cuenta como resuelto

        $rows = collect(app(StockLinker::class)->unlinked())->keyBy(fn ($r) => $r['external_id'] . '|' . $r['size']);

        $this->assertEqualsCanonicalizing(['MLC1|S', 'MLC1|M'], $rows->keys()->all());
        $this->assertSame([5, 2, 'Body rojo'], [$rows['MLC1|S']['units'], $rows['MLC1|S']['sales'], $rows['MLC1|S']['name']]);
        $this->assertSame('MLC1|S', $rows->keys()->first());                    // ordenados por unidades vendidas
    }

    public function test_a_listing_links_its_sales_to_its_variant_automatically(): void
    {
        $variant = $this->variant();

        $listing = \App\Models\ChannelListing::create([
            'product_id' => $variant->product_id, 'variant_id' => $variant->id, 'platform' => 'mercadolibre',
            'external_id' => 'MLC999', 'status' => 'live',
        ]);
        $listing->update(['status' => 'paused']);                               // volver a guardar no duplica ni pisa

        $this->assertSame(1, StockLink::count());
        $link = StockLink::first();
        $this->assertSame([$variant->id, 'listing', '', ''], [$link->variant_id, $link->source, $link->size, $link->color]);

        // Publicaciones del sitio o sin variante no generan enlaces de venta.
        \App\Models\ChannelListing::create(['product_id' => $variant->product_id, 'platform' => 'site', 'external_id' => 'slug', 'status' => 'live']);
        $this->assertSame(1, StockLink::count());
    }

    // ---------------- StockOrderSync ----------------

    public function test_a_sale_discounts_the_linked_variant_exactly_once(): void
    {
        $variant = $this->variant(10);
        $this->link('mercadolibre', 'MLC1', $variant);
        $order = $this->order('mercadolibre', [['id' => 'MLC1', 'qty' => 3]], number: '2000001');

        $first = $this->sync()->apply($order);
        $this->sync()->apply($order);
        $this->sync()->apply($order->fresh());

        $this->assertSame(7, $variant->fresh()->stock);
        $this->assertSame(['sold' => 3, 'restored' => 0, 'unlinked' => 0], $first);
        $m = StockMovement::first();
        $this->assertSame(['sale', "order:{$order->id}", 'Venta mercadolibre #2000001'], [$m->reason, $m->ref, $m->note]);
    }

    public function test_resyncing_an_order_that_recreates_its_sales_does_not_discount_again(): void
    {
        $variant = $this->variant(10);
        $this->link('mercadolibre', 'MLC1', $variant);
        $order = $this->order('mercadolibre', [['id' => 'MLC1', 'qty' => 2]]);
        $this->sync()->apply($order);

        // Los syncs hacen $order->sales()->delete() y vuelven a crear las ventas con otros ids.
        $order->sales()->delete();
        Sale::create(['order_id' => $order->id, 'product_id' => Product::where('source_id', 'MLC1')->value('id'), 'quantity' => 2, 'unit_price' => 1, 'total' => 2]);
        $this->sync()->apply($order->fresh());

        $this->assertSame(8, $variant->fresh()->stock);
        $this->assertSame(1, StockMovement::count());
    }

    public function test_a_cancelled_order_gives_the_stock_back_once(): void
    {
        $variant = $this->variant(10);
        $this->link('mercadolibre', 'MLC1', $variant);
        $order = $this->order('mercadolibre', [['id' => 'MLC1', 'qty' => 4]]);
        $this->sync()->apply($order);
        $this->assertSame(6, $variant->fresh()->stock);

        $order->update(['status' => 'cancelled']);
        $result = $this->sync()->apply($order->fresh());
        $this->sync()->apply($order->fresh());

        $this->assertSame(10, $variant->fresh()->stock);
        $this->assertSame(4, $result['restored']);
        $this->assertSame(['sale', 'cancel'], StockMovement::orderBy('id')->pluck('reason')->all());
    }

    public function test_an_order_that_arrives_already_cancelled_never_touches_stock(): void
    {
        $variant = $this->variant(10);
        $this->link('mercadolibre', 'MLC1', $variant);

        $this->sync()->apply($this->order('mercadolibre', [['id' => 'MLC1', 'qty' => 2]], status: 'cancelled'));

        $this->assertSame(10, $variant->fresh()->stock);
        $this->assertSame(0, StockMovement::count());
    }

    public function test_status_rules_follow_the_same_definition_as_the_reports(): void
    {
        $variant = $this->variant(100);
        $this->link('mercadolibre', 'MLC1', $variant);

        foreach (['cancelled', 'canceled', 'refunded', 'returned', 'failed', 'CANCELLED'] as $status) {
            $this->sync()->apply($this->order('mercadolibre', [['id' => 'MLC1']], status: $status));
        }
        $this->assertSame(100, $variant->fresh()->stock);

        // Reembolso parcial: la orden sigue vigente. Reembolso total: se trata como cancelada.
        $partial = $this->order('mercadolibre', [['id' => 'MLC1']], total: 10000, refunded: 3000);
        $full = $this->order('mercadolibre', [['id' => 'MLC1']], total: 10000, refunded: 10000);
        $this->sync()->apply($partial);
        $this->sync()->apply($full);

        $this->assertSame(99, $variant->fresh()->stock);
        $this->assertTrue($partial->isCounted());
        $this->assertFalse($full->isCounted());
    }

    public function test_orders_placed_before_the_link_do_not_count(): void
    {
        $variant = $this->variant(10);
        $this->link('mercadolibre', 'MLC1', $variant, createdAt: now()->subHour());

        $this->sync()->apply($this->order('mercadolibre', [['id' => 'MLC1', 'qty' => 5]], at: now()->subHours(3)));   // antes del enlace
        $this->assertSame(10, $variant->fresh()->stock);

        $this->sync()->apply($this->order('mercadolibre', [['id' => 'MLC1', 'qty' => 2]], at: now()->subMinutes(5)));  // después
        $this->assertSame(8, $variant->fresh()->stock);
    }

    public function test_unlinked_and_ignored_items_do_not_touch_stock(): void
    {
        $variant = $this->variant(10);
        $this->link('mercadolibre', 'IGNORAR', null);
        $order = $this->order('mercadolibre', [['id' => 'SIN-ENLACE', 'qty' => 2], ['id' => 'IGNORAR', 'qty' => 1]]);

        $result = $this->sync()->apply($order);

        $this->assertSame(['sold' => 0, 'restored' => 0, 'unlinked' => 1], $result);   // «ignorar» no se cuenta como pendiente
        $this->assertSame(10, $variant->fresh()->stock);
    }

    public function test_lines_of_the_same_variant_are_added_up_and_each_variant_gets_its_own_movement(): void
    {
        $a = $this->variant(10, 'S', 'Rojo', 'A', 'Body');
        $b = $this->variant(10, 'M', 'Rojo', 'B', 'Polera');
        $this->link('mercadolibre', 'MLC1', $a);
        $this->link('mercadolibre', 'MLC2', $b);
        $this->link('falabella', 'SKU-A', $a);          // otro canal que apunta a la misma variante
        $order = $this->order('mercadolibre', [['id' => 'MLC1', 'qty' => 1], ['id' => 'MLC1', 'qty' => 2], ['id' => 'MLC2', 'qty' => 4]]);

        $this->sync()->apply($order);
        $this->sync()->apply($this->order('falabella', [['id' => 'SKU-A', 'qty' => 1]]));

        $this->assertSame([6, 6], [$a->fresh()->stock, $b->fresh()->stock]);          // a: 10-3-1, b: 10-4
        $this->assertSame(3, StockMovement::count());
    }

    public function test_a_sale_in_any_channel_lowers_the_one_shared_stock(): void
    {
        $variant = $this->variant(10);
        foreach (['mercadolibre' => 'MLC1', 'falabella' => 'SKU-1', 'paris' => 'P-1', 'woocommerce' => '77'] as $platform => $id) {
            $this->link($platform, $id, $variant);
            $this->sync()->apply($this->order($platform, [['id' => $id, 'qty' => 1]]));
        }

        $this->assertSame(6, $variant->fresh()->stock);
        $this->assertSame(4, StockMovement::count());
    }

    public function test_an_oversold_order_restores_only_what_was_really_discounted(): void
    {
        $variant = $this->variant(1);
        $this->link('mercadolibre', 'MLC1', $variant);
        $order = $this->order('mercadolibre', [['id' => 'MLC1', 'qty' => 3]]);
        $this->sync()->apply($order);
        $this->assertSame(0, $variant->fresh()->stock);

        $order->update(['status' => 'cancelled']);
        $this->sync()->apply($order->fresh());

        $this->assertSame(1, $variant->fresh()->stock);   // no se inventan 2 unidades que nunca estuvieron
    }

    public function test_apply_safely_never_breaks_the_caller(): void
    {
        $order = $this->order('mercadolibre', [['id' => 'MLC1']]);
        $this->app->bind(StockOrderSync::class, fn () => new class extends StockOrderSync {
            public function __construct() {}
            public function apply(Order $order): array
            {
                throw new \RuntimeException('falla de stock');
            }
        });

        StockOrderSync::applySafely($order);

        $this->assertTrue(true);   // llegó hasta aquí sin excepción: el sync de órdenes no se corta
    }

    public function test_falabella_and_paris_auto_link_uses_the_seller_sku_not_the_marketplace_sku(): void
    {
        $falabella = $this->variant(5, 'S', 'Rojo', 'GYC-1-1', 'Body');
        $paris = $this->variant(5, 'M', 'Rojo', 'PARIS-7', 'Polera');
        // El sync de Falabella guarda en products.sku el ShopSku propio de Falabella; el SKU del vendedor es source_id.
        $this->order('falabella', [['id' => 'GYC-1-1', 'sku' => 'FAL-SHOP-999', 'size' => 'S']]);
        $this->order('paris', [['id' => 'PARIS-7', 'sku' => 'PARIS-7', 'size' => 'M']]);

        $this->assertSame(2, app(StockLinker::class)->autoLinkBySku());

        $this->assertSame($falabella->id, StockLink::where('platform', 'falabella')->value('variant_id'));
        $this->assertSame($paris->id, StockLink::where('platform', 'paris')->value('variant_id'));
    }
}
