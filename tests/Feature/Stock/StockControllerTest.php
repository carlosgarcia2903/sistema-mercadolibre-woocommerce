<?php

namespace Tests\Feature\Stock;

use App\Models\ChannelListing;
use App\Models\Product;
use App\Models\StockLink;
use App\Models\StockMovement;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;

class StockControllerTest extends StockTestCase
{
    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->user = User::factory()->create(['name' => 'Carlos']);
        $this->actingAs($this->user);
        config(['stock.low_threshold' => 3, 'stock.safety_buffer' => 0]);
    }

    public function test_requires_authentication(): void
    {
        auth()->logout();

        $this->get('/stock')->assertRedirect('/login');
        $this->post('/stock/variants/1/adjust')->assertRedirect('/login');
    }

    public function test_index_lists_only_master_catalog_variants_with_their_channels_and_summary(): void
    {
        $low = $this->variant(2, 'S', 'Rojo', 'A', 'Body');
        $this->variant(0, 'M', 'Rojo', 'B', 'Body');
        $this->variant(20, 'L', 'Rojo', 'C', 'Body');
        Product::create(['name' => 'Del POS', 'source' => 'presencial', 'price' => 0])->variants()->create(['size' => 'M', 'sale_price' => 1, 'stock' => 0]);
        $archived = Product::create(['name' => 'Archivado', 'source' => 'catalogo', 'status' => 'archived', 'price' => 0]);
        $archived->variants()->create(['size' => 'S', 'sale_price' => 1, 'stock' => 0]);
        ChannelListing::create(['product_id' => $low->product_id, 'variant_id' => $low->id, 'platform' => 'mercadolibre', 'external_id' => 'MLC1', 'status' => 'live', 'synced_stock' => 5]);
        ChannelListing::create(['product_id' => $low->product_id, 'variant_id' => $low->id, 'platform' => 'site', 'external_id' => 'slug', 'status' => 'live']);

        $this->get('/stock')->assertInertia(fn (Assert $p) => $p
            ->component('Stock/Index')
            ->has('variants.data', 3)
            ->where('variants.data.0.stock', 0)                      // primero lo más urgente
            ->where('summary.variants', 3)
            ->where('summary.low', 2)
            ->where('summary.out', 1)
            ->where('summary.pending_push', 1)                       // se enviaron 5 y ahora hay 2: está pendiente
            ->etc());
        $row = collect($this->get('/stock')->viewData('page')['props']['variants']['data'])->firstWhere('id', $low->id);
        $this->assertCount(1, $row['listings']);                     // el sitio no es un canal de stock
        $this->assertSame(['mercadolibre', 5], [$row['listings'][0]['platform'], $row['listings'][0]['synced_stock']]);
        $this->assertTrue($row['low']);
    }

    public function test_pending_push_counts_listings_whose_stock_differs(): void
    {
        $v = $this->variant(2);
        ChannelListing::create(['product_id' => $v->product_id, 'variant_id' => $v->id, 'platform' => 'mercadolibre', 'external_id' => 'MLC1', 'status' => 'live', 'synced_stock' => 5]);

        $this->get('/stock')->assertInertia(fn (Assert $p) => $p->where('summary.pending_push', 1)->etc());
    }

    public function test_search_and_low_filter(): void
    {
        $this->variant(2, 'S', 'Rojo', 'BODY-R', 'Body Algodón');
        $this->variant(20, 'M', 'Azul', 'POL-A', 'Polera');

        $this->get('/stock?q=polera')->assertInertia(fn (Assert $p) => $p->has('variants.data', 1)->where('variants.data.0.product', 'Polera')->etc());
        $this->get('/stock?q=BODY-R')->assertInertia(fn (Assert $p) => $p->has('variants.data', 1)->etc());
        $this->get('/stock?low=1')->assertInertia(fn (Assert $p) => $p->has('variants.data', 1)->where('variants.data.0.product', 'Body Algodón')->etc());
    }

    public function test_the_page_lists_unlinked_sales_and_variant_options(): void
    {
        $this->variant(5, 'S', 'Rojo', 'A', 'Body');
        $this->order('mercadolibre', [['id' => 'MLC1', 'qty' => 2, 'name' => 'Body viejo']]);

        $this->get('/stock')->assertInertia(fn (Assert $p) => $p
            ->where('summary.unlinked', 1)
            ->where('unlinked.0.external_id', 'MLC1')
            ->where('unlinked.0.units', 2)
            ->has('variantOptions', 1)
            ->where('variantOptions.0.label', 'Body · S / Rojo (A)')
            ->etc());
    }

    public function test_count_mode_sets_the_exact_stock_and_records_who_and_why(): void
    {
        $v = $this->variant(10);

        $this->post("/stock/variants/{$v->id}/adjust", ['mode' => 'set', 'value' => 4, 'note' => 'Conteo de bodega'])
            ->assertSessionHasNoErrors()->assertSessionHas('success');

        $this->assertSame(4, $v->fresh()->stock);
        $m = StockMovement::first();
        $this->assertSame([-6, 4, 'manual', 'Conteo de bodega', $this->user->id], [$m->delta, $m->stock_after, $m->reason, $m->note, $m->user_id]);
    }

    public function test_delta_mode_adds_and_subtracts_but_never_below_zero(): void
    {
        $v = $this->variant(3);

        $this->post("/stock/variants/{$v->id}/adjust", ['mode' => 'delta', 'value' => 5])->assertSessionHasNoErrors();
        $this->assertSame(8, $v->fresh()->stock);

        $this->post("/stock/variants/{$v->id}/adjust", ['mode' => 'delta', 'value' => -20])->assertSessionHasErrors('stock');
        $this->assertSame(8, $v->fresh()->stock);

        $this->post("/stock/variants/{$v->id}/adjust", ['mode' => 'delta', 'value' => 0])->assertSessionHasErrors('value');
        $this->assertSame(1, StockMovement::count());               // solo el +5; lo rechazado no deja rastro
    }

    public function test_adjust_validates_input_and_only_touches_catalog_variants(): void
    {
        $v = $this->variant(3);
        $this->post("/stock/variants/{$v->id}/adjust", ['mode' => 'otro', 'value' => 1])->assertSessionHasErrors('mode');
        $this->post("/stock/variants/{$v->id}/adjust", ['mode' => 'set', 'value' => 'abc'])->assertSessionHasErrors('value');
        $this->post("/stock/variants/{$v->id}/adjust", ['mode' => 'set', 'value' => -1])->assertSessionHasErrors('stock');

        $pos = Product::create(['name' => 'POS', 'source' => 'presencial', 'price' => 0])->variants()->create(['size' => 'M', 'sale_price' => 1, 'stock' => 5]);
        $this->post("/stock/variants/{$pos->id}/adjust", ['mode' => 'set', 'value' => 9])->assertNotFound();
        $this->assertSame(5, $pos->fresh()->stock);
    }

    public function test_movements_are_listed_newest_first(): void
    {
        $v = $this->variant(10);
        $this->post("/stock/variants/{$v->id}/adjust", ['mode' => 'delta', 'value' => -2, 'note' => 'Merma']);
        app(\App\Services\Stock\StockService::class)->adjust($v, -20, 'sale', 'order:1', 'Venta x');

        $rows = $this->getJson("/stock/variants/{$v->id}/movements")->assertOk()->json('data');

        $this->assertSame(['sale', 'manual'], array_column($rows, 'reason'));
        $this->assertSame(8, $rows[1]['stock_after']);
        $this->assertSame(12, $rows[0]['oversold']);                  // se vendieron 20 y solo había 8
        $this->assertSame('Carlos', $rows[1]['user']);
    }

    public function test_check_asks_the_channels_for_their_real_stock(): void
    {
        config(['services.mercadolibre.token' => 't', 'services.mercadolibre.url' => 'https://api.mercadolibre.com']);
        $v = $this->variant(5);
        ChannelListing::create(['product_id' => $v->product_id, 'variant_id' => $v->id, 'platform' => 'mercadolibre', 'external_id' => 'MLC1', 'status' => 'live']);
        Http::fake(['*/items/MLC1' => Http::response(['status' => 'active', 'available_quantity' => 9, 'permalink' => 'u', 'price' => 1])]);

        $row = $this->postJson("/stock/variants/{$v->id}/check")->assertOk()->json('data.0');

        $this->assertSame([5, 9, false], [$row['system'], $row['reported'], $row['ok']]);
    }

    public function test_push_now_sends_pending_stock_and_reports_it(): void
    {
        config(['services.mercadolibre.token' => 't', 'services.mercadolibre.url' => 'https://api.mercadolibre.com']);
        $v = $this->variant(5);
        $l = ChannelListing::create(['product_id' => $v->product_id, 'variant_id' => $v->id, 'platform' => 'mercadolibre', 'external_id' => 'MLC1', 'status' => 'live']);
        Http::fake(['*/items/MLC1' => Http::response(['id' => 'MLC1', 'status' => 'active'])]);

        $this->post('/stock/push')->assertSessionHas('success', fn ($m) => str_contains($m, 'Mercado Libre 1'));

        $this->assertSame(5, $l->fresh()->synced_stock);
    }

    public function test_linking_connects_a_channel_item_to_a_variant_and_starts_counting_from_now(): void
    {
        $v = $this->variant(10);

        $this->post('/stock/links', ['platform' => 'mercadolibre', 'external_id' => 'MLC1', 'size' => 'S', 'color' => 'Rojo', 'variant_id' => $v->id])
            ->assertSessionHasNoErrors();

        $link = StockLink::first();
        $this->assertSame([$v->id, 'manual', 'S', 'Rojo'], [$link->variant_id, $link->source, $link->size, $link->color]);

        // Un pedido de ayer (anterior al enlace) no descuenta; uno de hoy sí.
        app(\App\Services\Stock\StockOrderSync::class)->apply($this->order('mercadolibre', [['id' => 'MLC1', 'size' => 'S', 'color' => 'Rojo', 'qty' => 2]], at: now()->subDay()));
        $this->assertSame(10, $v->fresh()->stock);
        app(\App\Services\Stock\StockOrderSync::class)->apply($this->order('mercadolibre', [['id' => 'MLC1', 'size' => 'S', 'color' => 'Rojo', 'qty' => 2]], at: now()->addMinute()));
        $this->assertSame(8, $v->fresh()->stock);
    }

    public function test_ignoring_a_product_creates_a_link_without_variant(): void
    {
        $this->post('/stock/links', ['platform' => 'mercadolibre', 'external_id' => 'MLC9', 'variant_id' => null])->assertSessionHasNoErrors();

        $this->assertNull(StockLink::first()->variant_id);
    }

    public function test_linking_validates_platform_and_variant(): void
    {
        $this->post('/stock/links', ['platform' => 'amazon', 'external_id' => 'X'])->assertSessionHasErrors('platform');
        $this->post('/stock/links', ['platform' => 'mercadolibre'])->assertSessionHasErrors('external_id');

        $pos = Product::create(['name' => 'POS', 'source' => 'presencial', 'price' => 0])->variants()->create(['size' => 'M', 'sale_price' => 1]);
        $this->postJson('/stock/links', ['platform' => 'mercadolibre', 'external_id' => 'X', 'variant_id' => $pos->id])->assertStatus(422);
        $this->assertSame(0, StockLink::count());
    }

    public function test_auto_link_by_sku_endpoint(): void
    {
        $this->variant(5, 'S', 'Rojo', 'SKU-1', 'Body');
        $this->order('mercadolibre', [['id' => 'MLC1', 'sku' => 'SKU-1', 'size' => 'S', 'color' => 'Rojo']]);

        $this->post('/stock/links/auto')->assertSessionHas('success', fn ($m) => str_contains($m, '1 producto(s) enlazado(s)'));
        $this->post('/stock/links/auto')->assertSessionHas('success', fn ($m) => str_contains($m, 'No hubo coincidencias'));
    }

    public function test_the_dashboard_low_stock_card_counts_master_variants(): void
    {
        $this->variant(1, 'S', 'Rojo', 'A', 'Body');
        $this->variant(2, 'M', 'Rojo', 'B', 'Body');
        $this->variant(50, 'L', 'Rojo', 'C', 'Body');
        // El conteo viejo (products.stock) ya no cuenta.
        Product::create(['name' => 'Viejo', 'source' => 'woocommerce', 'price' => 0, 'stock' => 1]);

        // Un producto en borrador (p. ej. recién importado de WooCommerce, con stock 0) no debe disparar la alerta.
        $draft = $this->variant(0, 'S', 'Rojo', 'D', 'Importado');
        $draft->product->update(['status' => 'draft']);

        // El Dashboard usa SQL de MySQL (GREATEST) y no corre sobre SQLite: se prueba la misma consulta que usa
        // y se vigila que la ruta siga apoyándose en ella.
        $count = fn () => \App\Http\Controllers\StockController::variantsQuery()
            ->whereHas('product', fn ($p) => $p->where('status', 'active'))
            ->where('stock', '<=', config('stock.low_threshold'))->count();
        $this->assertSame(2, $count());
        $this->assertStringContainsString("->whereHas('product', fn (\$p) => \$p->where('status', 'active'))->where('stock', '<=', config('stock.low_threshold'))->count()", file_get_contents(base_path('routes/web.php')));
    }
}
