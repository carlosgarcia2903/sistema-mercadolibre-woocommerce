<?php

namespace Tests\Feature\Stock;

use App\Models\ChannelFeed;
use App\Models\ChannelListing;
use App\Models\ProductVariant;
use App\Services\Stock\StockPusher;
use App\Services\Stock\StockReconciler;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class StockPushTest extends StockTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.mercadolibre.token' => 'fake-token',
            'services.mercadolibre.url' => 'https://api.mercadolibre.com',
            'services.falabella.url' => 'https://sellercenter-api.falabella.com',
            'services.falabella.user_id' => 'u@gyc.cl',
            'services.falabella.api_key' => 'k',
            'stock.safety_buffer' => 0,
        ]);
    }

    protected function listing(ProductVariant $variant, string $platform, string $externalId, string $status = 'live'): ChannelListing
    {
        return ChannelListing::create([
            'product_id' => $variant->product_id, 'variant_id' => $variant->id,
            'platform' => $platform, 'external_id' => $externalId, 'status' => $status,
        ]);
    }

    /** Respuestas simuladas de ML y Falabella; $ml puede ser una secuencia. */
    protected function fake(mixed $ml = null, mixed $falabella = null): void
    {
        Http::swap(new Factory());
        Http::preventStrayRequests();
        Http::fake([
            'api.mercadolibre.com/*' => $ml ?? Http::response(['id' => 'x', 'status' => 'active'], 200),
            'sellercenter-api.falabella.com/*' => $falabella ?? Http::response(['SuccessResponse' => ['Head' => ['RequestId' => 'feed-stock-1'], 'Body' => []]]),
        ]);
    }

    protected function mlCalls(): array
    {
        return Http::recorded(fn (Request $r) => str_contains($r->url(), 'mercadolibre') && $r->method() === 'PUT')
            ->map(fn ($p) => ['url' => $p[0]->url(), 'body' => $p[0]->data()])->values()->all();
    }

    protected function falabellaCalls(): array
    {
        return Http::recorded(fn (Request $r) => str_contains($r->url(), 'falabella') && $r->method() === 'POST')
            ->map(fn ($p) => $p[0]->body())->values()->all();
    }

    public function test_mercado_libre_only_receives_what_changed(): void
    {
        $v = $this->variant(5);
        $listing = $this->listing($v, 'mercadolibre', 'MLC1');
        $this->fake();

        $r = app(StockPusher::class)->run();

        $this->assertSame(1, $r['mercadolibre']['pushed']);
        $this->assertSame([['url' => 'https://api.mercadolibre.com/items/MLC1', 'body' => ['available_quantity' => 5]]], $this->mlCalls());
        $listing->refresh();
        $this->assertSame(5, $listing->synced_stock);
        $this->assertNotNull($listing->stock_synced_at);

        // Sin cambios no se vuelve a enviar nada.
        $this->fake();
        $this->assertSame(0, app(StockPusher::class)->run()['pending']);
        $this->assertSame([], $this->mlCalls());

        // Una venta baja el stock: se envía solo el valor nuevo.
        $v->update(['stock' => 3]);
        $this->fake();
        app(StockPusher::class)->run();
        $this->assertSame([3], array_column(array_column($this->mlCalls(), 'body'), 'available_quantity'));
    }

    public function test_the_safety_buffer_and_zero_are_respected(): void
    {
        $v = $this->variant(5);
        $this->listing($v, 'mercadolibre', 'MLC1');
        config(['stock.safety_buffer' => 2]);
        $this->fake();

        app(StockPusher::class)->run();
        $this->assertSame(3, $this->mlCalls()[0]['body']['available_quantity']);

        $v->update(['stock' => 1]);                   // menos que el colchón: se ofrece 0, nunca negativo
        $this->fake();
        app(StockPusher::class)->run();
        $this->assertSame(0, $this->mlCalls()[0]['body']['available_quantity']);
    }

    public function test_only_pushable_listings_of_enabled_channels_are_considered(): void
    {
        $v = $this->variant(5);
        $this->listing($v, 'mercadolibre', 'LIVE');
        $this->listing($v, 'mercadolibre', 'PAUSADA', 'paused');
        $this->listing($v, 'mercadolibre', 'ERROR', 'error');
        $this->listing($v, 'mercadolibre', 'PENDIENTE', 'pending');
        ChannelListing::create(['product_id' => $v->product_id, 'variant_id' => null, 'platform' => 'mercadolibre', 'external_id' => 'SIN-VARIANTE', 'status' => 'live']);
        ChannelListing::create(['product_id' => $v->product_id, 'platform' => 'mercadolibre', 'variant_id' => $v->id, 'external_id' => null, 'status' => 'live']);
        ChannelListing::create(['product_id' => $v->product_id, 'platform' => 'site', 'variant_id' => $v->id, 'external_id' => 'slug', 'status' => 'live']);
        $this->fake();

        app(StockPusher::class)->run();

        $this->assertEqualsCanonicalizing(
            ['https://api.mercadolibre.com/items/LIVE', 'https://api.mercadolibre.com/items/PAUSADA'],
            array_column($this->mlCalls(), 'url')
        );
    }

    public function test_a_failed_push_is_recorded_and_retried_next_time(): void
    {
        $v = $this->variant(5);
        $listing = $this->listing($v, 'mercadolibre', 'MLC1');
        $this->fake(Http::response(['message' => 'item not found', 'error' => 'not_found', 'status' => 404], 404));

        $r = app(StockPusher::class)->run();

        $this->assertSame(1, $r['mercadolibre']['failed']);
        $this->assertNull($listing->fresh()->synced_stock);
        $this->assertNotEmpty($listing->fresh()->stock_error);

        $this->fake();                                  // ahora ML responde bien
        $this->assertSame(1, app(StockPusher::class)->run()['mercadolibre']['pushed']);
        $this->assertSame(5, $listing->fresh()->synced_stock);
        $this->assertNull($listing->fresh()->stock_error);
    }

    public function test_one_failing_listing_does_not_stop_the_others(): void
    {
        $a = $this->variant(5, 'S', 'Rojo', null, 'Body');
        $b = $this->variant(7, 'M', 'Rojo', null, 'Polera');
        $this->listing($a, 'mercadolibre', 'MLC-MALO');
        $okListing = $this->listing($b, 'mercadolibre', 'MLC-BUENO');
        $this->fake(Http::sequence()->push(['message' => 'boom'], 500)->push(['id' => 'x', 'status' => 'active'], 200));

        $r = app(StockPusher::class)->run();

        $this->assertSame([1, 1], [$r['mercadolibre']['failed'], $r['mercadolibre']['pushed']]);
        $this->assertSame(7, $okListing->fresh()->synced_stock);
    }

    public function test_falabella_gets_one_feed_for_all_changed_listings(): void
    {
        $a = $this->variant(5, 'S', 'Rojo', null, 'Body');
        $b = $this->variant(7, 'M', 'Rojo', null, 'Polera');
        $la = $this->listing($a, 'falabella', 'SKU-A');
        $lb = $this->listing($b, 'falabella', 'SKU-B');
        $this->fake();

        $r = app(StockPusher::class)->run();

        $calls = $this->falabellaCalls();
        $this->assertCount(1, $calls);                                           // un solo feed, no uno por SKU
        $xml = simplexml_load_string($calls[0]);
        $this->assertSame(['SKU-A' => '5', 'SKU-B' => '7'], [
            (string) $xml->Warehouse->Stock[0]->SellerSku => (string) $xml->Warehouse->Stock[0]->Quantity,
            (string) $xml->Warehouse->Stock[1]->SellerSku => (string) $xml->Warehouse->Stock[1]->Quantity,
        ]);
        $this->assertSame(2, $r['falabella']['pushed']);
        $this->assertSame([5, 7], [$la->fresh()->synced_stock, $lb->fresh()->synced_stock]);
        $feed = ChannelFeed::first();
        $this->assertSame('UpdateStock', $feed->action);
        $this->assertEqualsCanonicalizing([$la->id, $lb->id], $feed->listing_ids);
    }

    public function test_falabella_rate_limit_leaves_everything_pending_for_the_next_run(): void
    {
        $v = $this->variant(5);
        $l = $this->listing($v, 'falabella', 'SKU-A');
        DB::table('falabella_api_calls')->insert(array_map(fn () => ['action' => 'x', 'called_at' => now()], range(1, 50)));
        $this->fake();

        $r = app(StockPusher::class)->run();

        $this->assertSame([0, 1], [$r['falabella']['pushed'], $r['falabella']['waiting']]);
        $this->assertSame([], $this->falabellaCalls());
        $this->assertNull($l->fresh()->synced_stock);

        $this->travel(3)->minutes();
        $this->fake();
        $this->assertSame(1, app(StockPusher::class)->run()['falabella']['pushed']);
    }

    public function test_a_falabella_api_error_is_recorded_on_the_listings(): void
    {
        $v = $this->variant(5);
        $l = $this->listing($v, 'falabella', 'SKU-A');
        $this->fake(null, Http::response(['ErrorResponse' => ['Head' => ['ErrorCode' => '1000', 'ErrorMessage' => 'The limit of SellerSkus is 500']]], 400));

        $r = app(StockPusher::class)->run();

        $this->assertSame(1, $r['falabella']['failed']);
        $this->assertStringContainsString('limit of SellerSkus', $l->fresh()->stock_error);
        $this->assertNull($l->fresh()->synced_stock);
    }

    public function test_a_rejected_falabella_stock_feed_makes_the_listing_pending_again(): void
    {
        $v = $this->variant(5);
        $l = $this->listing($v, 'falabella', 'SKU-A');
        $this->fake();
        app(StockPusher::class)->run();
        $this->assertSame(5, $l->fresh()->synced_stock);

        // El feed termina con un rechazo: el tracker borra synced_stock y el stock se reenvía.
        Http::swap(new Factory());
        Http::fake(['sellercenter-api.falabella.com/*' => Http::response(['SuccessResponse' => ['Head' => [], 'Body' => ['FeedDetail' => [
            'Status' => 'Finished', 'TotalRecords' => 1, 'ProcessedRecords' => 1, 'FailedRecords' => 1,
            'FeedErrors' => ['Error' => ['Code' => '9', 'Message' => 'SKU inexistente']],
        ]]]])]);
        app(\App\Services\Channels\FalabellaFeedTracker::class)->refreshPending();

        $this->assertNull($l->fresh()->synced_stock);
        $this->assertSame('live', $l->fresh()->status);
        $this->assertSame(1, app(StockPusher::class)->pending()->count());
    }

    public function test_dry_run_and_limit(): void
    {
        foreach (['A', 'B', 'C'] as $i => $sku) {
            $this->listing($this->variant(5, 'S', 'C' . $i, null, 'P' . $i), 'mercadolibre', "MLC-{$sku}");
        }
        $this->fake();

        $dry = app(StockPusher::class)->run(null, true);
        $this->assertSame(3, $dry['pending']);
        $this->assertSame([], $this->mlCalls());

        $this->assertSame(2, app(StockPusher::class)->run(2)['mercadolibre']['pushed']);
        $this->assertSame(1, app(StockPusher::class)->pending()->count());
    }

    public function test_the_command_reports_and_is_scheduled_every_five_minutes(): void
    {
        $this->listing($this->variant(5), 'mercadolibre', 'MLC1');
        $this->fake();

        $this->artisan('stock:push', ['--dry-run' => true])->expectsOutputToContain('Pendientes de enviar: 1')->assertSuccessful();
        $this->artisan('stock:push')->expectsOutputToContain('Mercado Libre: 1 enviadas')->assertSuccessful();

        $event = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())->first(fn ($e) => str_contains($e->command, 'stock:push'));
        $this->assertNotNull($event);
        $this->assertSame('*/5 * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
    }

    // ---------------- Conciliación ----------------

    public function test_reconciler_compares_the_stock_mercado_libre_reports(): void
    {
        $v = $this->variant(5);
        $ok = $this->listing($v, 'mercadolibre', 'MLC-OK');
        $v2 = $this->variant(4, 'M', 'Rojo', null, 'Otro');
        $bad = $this->listing($v2, 'mercadolibre', 'MLC-MAL');
        $this->fake(Http::sequence()
            ->push(['status' => 'active', 'available_quantity' => 5, 'permalink' => 'u', 'price' => 1], 200)
            ->push(['status' => 'active', 'available_quantity' => 9, 'permalink' => 'u', 'price' => 1], 200));

        $rec = app(StockReconciler::class);
        $a = $rec->check($v)[0];
        $b = $rec->check($v2)[0];

        $this->assertSame([5, 5, true], [$a['system'], $a['reported'], $a['ok']]);
        $this->assertSame([4, 9, false], [$b['system'], $b['reported'], $b['ok']]);
        $this->assertSame(9, $bad->fresh()->reported_stock);
        $this->assertNotNull($ok->fresh()->reported_at);
    }

    public function test_reconciler_handles_missing_listings_failures_and_falabella(): void
    {
        $v = $this->variant(5);
        $this->listing($v, 'mercadolibre', 'MLC-FANTASMA');
        $this->listing($v, 'falabella', 'SKU-1');
        $this->fake(Http::response(['message' => 'not found'], 404));

        $rows = collect(app(StockReconciler::class)->check($v))->keyBy('platform');

        $this->assertStringContainsString('ya no existe', $rows['mercadolibre']['note']);
        $this->assertStringContainsString('Falabella no informa el stock', $rows['falabella']['note']);
        $this->assertNull($rows['falabella']['ok']);

        $this->fake(Http::response('boom', 500));
        $this->assertStringContainsString('No se pudo consultar', collect(app(StockReconciler::class)->check($v))->firstWhere('platform', 'mercadolibre')['note']);
    }
}
