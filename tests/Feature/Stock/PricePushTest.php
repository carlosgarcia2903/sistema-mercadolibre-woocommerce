<?php

namespace Tests\Feature\Stock;

use App\Models\ChannelFeed;
use App\Models\ChannelListing;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\Stock\PricePusher;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;

class PricePushTest extends StockTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.mercadolibre.token' => 't', 'services.mercadolibre.url' => 'https://api.mercadolibre.com',
            'services.falabella.url' => 'https://sellercenter-api.falabella.com', 'services.falabella.user_id' => 'u@gyc.cl', 'services.falabella.api_key' => 'k',
            'price.max_change_pct' => 50, 'price.auto_push' => true,
        ]);
    }

    protected function listing(ProductVariant $v, string $platform, string $id, array $extra = []): ChannelListing
    {
        return ChannelListing::create($extra + [
            'product_id' => $v->product_id, 'variant_id' => $v->id, 'platform' => $platform,
            'external_id' => $id, 'status' => 'live', 'last_payload' => ['category_id' => 'MLC10209'],
        ]);
    }

    protected function fake(mixed $ml = null, mixed $falabella = null, bool $rules = true): void
    {
        Http::swap(new Factory());
        Http::preventStrayRequests();
        Http::fake([
            'api.mercadolibre.com/categories/MLC10209' => Http::response($rules ? json_decode(file_get_contents(base_path('tests/Fixtures/ml/category_MLC10209.json')), true) : [], $rules ? 200 : 500),
            'api.mercadolibre.com/*' => $ml ?? Http::response(['id' => 'x', 'status' => 'active'], 200),
            'sellercenter-api.falabella.com/*' => $falabella ?? Http::response(['SuccessResponse' => ['Head' => ['RequestId' => 'feed-price-1'], 'Body' => []]]),
        ]);
    }

    protected function mlPrices(): array
    {
        return Http::recorded(fn (Request $r) => $r->method() === 'PUT' && str_contains($r->url(), 'mercadolibre.com/items'))
            ->map(fn ($p) => [basename($p[0]->url()) => $p[0]->data()['price']])->collapse()->all();
    }

    public function test_a_listing_without_its_own_price_follows_the_site_price_and_one_with_its_own_keeps_it(): void
    {
        $v = $this->variant(5);
        $v->update(['sale_price' => 9990]);
        $follows = $this->listing($v, 'mercadolibre', 'MLC-SIGUE', ['synced_price' => 9990]);
        $v2 = $this->variant(5, 'M', 'Rojo', null, 'Otro');
        $v2->update(['sale_price' => 9990]);
        $own = $this->listing($v2, 'mercadolibre', 'MLC-PROPIO', ['price' => 12990, 'synced_price' => 12990]);
        $pusher = app(PricePusher::class);

        $this->assertSame([9990, 12990], [$pusher->desired($follows->load('variant')), $pusher->desired($own->load('variant'))]);
        $this->assertSame(0, $pusher->pending()->count());

        $v->update(['sale_price' => 10990]);       // sube el precio del sitio: la que lo sigue cambia, la propia no
        $v2->update(['sale_price' => 10990]);
        $this->assertSame(['MLC-SIGUE'], $pusher->pending()->pluck('external_id')->all());
    }

    public function test_each_platform_gets_its_own_price(): void
    {
        $v = $this->variant(5);
        $v->update(['sale_price' => 9990]);
        $this->listing($v, 'mercadolibre', 'MLC1', ['price' => 12990]);
        $this->listing($v, 'falabella', 'SKU-1', ['price' => null, 'last_payload' => null]);
        $this->fake();

        $r = app(PricePusher::class)->run();

        $this->assertSame(['MLC1' => 12990], $this->mlPrices());                                   // Mercado Libre: su precio
        $this->assertStringContainsString('<Price>9990</Price>', Http::recorded(fn (Request $r) => str_contains($r->url(), 'falabella'))->first()[0]->body());   // Falabella: igual al sitio
        $this->assertSame([1, 1], [$r['mercadolibre']['pushed'], $r['falabella']['pushed']]);
        $this->assertSame([12990, 9990], [ChannelListing::where('platform', 'mercadolibre')->value('synced_price'), ChannelListing::where('platform', 'falabella')->value('synced_price')]);
    }

    public function test_only_what_changed_is_sent_and_a_failure_is_retried(): void
    {
        $v = $this->variant(5);
        $v->update(['sale_price' => 10000]);
        $l = $this->listing($v, 'mercadolibre', 'MLC1', ['synced_price' => 9000]);
        $this->fake(Http::response(['message' => 'boom'], 500));

        $r = app(PricePusher::class)->run();

        $this->assertSame(1, $r['mercadolibre']['failed']);
        $this->assertSame(9000, $l->fresh()->synced_price);
        $this->assertNotEmpty($l->fresh()->price_error);

        $this->fake();
        $this->assertSame(1, app(PricePusher::class)->run()['mercadolibre']['pushed']);
        $this->assertSame([10000, null, false], [$l->fresh()->synced_price, $l->fresh()->price_error, $l->fresh()->price_held]);

        $this->fake();
        $this->assertSame(0, app(PricePusher::class)->run()['pending']);                           // sin cambios: nada que enviar
        $this->assertSame([], $this->mlPrices());
    }

    public function test_a_big_change_is_held_until_someone_confirms_it(): void
    {
        $v = $this->variant(5);
        $v->update(['sale_price' => 99900]);                       // un cero de más: de 9.990 a 99.900
        $l = $this->listing($v, 'mercadolibre', 'MLC1', ['synced_price' => 9990]);
        $this->fake();

        $r = app(PricePusher::class)->run();

        $this->assertSame([0, 1], [$r['mercadolibre']['pushed'], $r['mercadolibre']['held']]);
        $this->assertSame([], $this->mlPrices());                                                  // no salió nada hacia Mercado Libre
        $l->refresh();
        $this->assertTrue($l->price_held);
        $this->assertStringContainsString('Cambio de $9.990 a $99.900', $l->price_error);
        $this->assertSame(9990, $l->synced_price);

        $this->fake();
        app(PricePusher::class)->run();                                                            // sigue retenido en las pasadas siguientes
        $this->assertSame([], $this->mlPrices());

        $l->update(['price_confirmed' => true, 'price_held' => false]);
        $this->fake();
        $this->assertSame(1, app(PricePusher::class)->run()['mercadolibre']['pushed']);
        $this->assertSame(['MLC1' => 99900], $this->mlPrices());
        $this->assertSame([99900, false, false], [$l->fresh()->synced_price, $l->fresh()->price_held, $l->fresh()->price_confirmed]);
    }

    public function test_a_price_drop_of_more_than_the_limit_is_also_held(): void
    {
        $v = $this->variant(5);
        $v->update(['sale_price' => 999]);                         // un cero de menos
        $l = $this->listing($v, 'mercadolibre', 'MLC1', ['synced_price' => 9990, 'last_payload' => null]);
        $this->fake();

        $this->assertSame(1, app(PricePusher::class)->run()['mercadolibre']['held']);
        $this->assertTrue($l->fresh()->price_held);
    }

    public function test_small_changes_and_unknown_baselines_go_through(): void
    {
        $v = $this->variant(5);
        $v->update(['sale_price' => 11000]);
        $this->listing($v, 'mercadolibre', 'MLC1', ['synced_price' => 10000]);                       // +10 %
        $v2 = $this->variant(5, 'M', 'Rojo', null, 'Otro');
        $v2->update(['sale_price' => 55555]);
        $this->listing($v2, 'mercadolibre', 'MLC2', ['synced_price' => null]);                       // sin precio de referencia
        $this->fake();

        $this->assertSame(2, app(PricePusher::class)->run()['mercadolibre']['pushed']);
        $this->assertEqualsCanonicalizing(['MLC1' => 11000, 'MLC2' => 55555], $this->mlPrices());
    }

    public function test_mercado_libre_never_gets_a_price_under_the_category_minimum_or_zero(): void
    {
        $v = $this->variant(5);
        $v->update(['sale_price' => 1000]);                        // el mínimo de la categoría es 1.100
        $l = $this->listing($v, 'mercadolibre', 'MLC1', ['synced_price' => 1200]);
        $this->fake();

        $r = app(PricePusher::class)->run();

        $this->assertSame(1, $r['mercadolibre']['failed']);
        $this->assertStringContainsString('menor que el mínimo de la categoría ($1.100)', $l->fresh()->price_error);
        $this->assertSame([], $this->mlPrices());

        $v->update(['sale_price' => 0]);
        $this->fake();
        app(PricePusher::class)->run();
        $this->assertStringContainsString('mayor que 0', $l->fresh()->price_error);
    }

    public function test_if_the_category_cannot_be_checked_the_push_still_happens(): void
    {
        $v = $this->variant(5);
        $v->update(['sale_price' => 10500]);
        $this->listing($v, 'mercadolibre', 'MLC1', ['synced_price' => 10000]);
        $this->fake(null, null, rules: false);

        $this->assertSame(1, app(PricePusher::class)->run()['mercadolibre']['pushed']);
    }

    public function test_falabella_prices_go_in_one_batch_and_a_rejected_feed_makes_them_pending_again(): void
    {
        $a = $this->variant(5, 'S', 'Rojo', null, 'Body');
        $a->update(['sale_price' => 5000]);
        $b = $this->variant(5, 'M', 'Rojo', null, 'Polera');
        $b->update(['sale_price' => 6000]);
        $la = $this->listing($a, 'falabella', 'SKU-A', ['synced_price' => 4500, 'last_payload' => null]);
        $lb = $this->listing($b, 'falabella', 'SKU-B', ['synced_price' => 5500, 'last_payload' => null]);
        $this->fake();

        $r = app(PricePusher::class)->run();

        $falabella = Http::recorded(fn (Request $r) => str_contains($r->url(), 'falabella'));
        $this->assertCount(1, $falabella);                                                          // un solo feed, no uno por SKU
        $xml = simplexml_load_string($falabella->first()[0]->body());
        $this->assertSame(['5000', '6000'], [(string) $xml->Product[0]->BusinessUnits->BusinessUnit->Price, (string) $xml->Product[1]->BusinessUnits->BusinessUnit->Price]);
        $this->assertSame(2, $r['falabella']['pushed']);
        $this->assertSame('ProductUpdate', ChannelFeed::first()->action);

        // El feed termina con rechazo: el tracker borra synced_price y el precio se reenvía.
        Http::swap(new Factory());
        Http::fake(['sellercenter-api.falabella.com/*' => Http::response(['SuccessResponse' => ['Head' => [], 'Body' => ['FeedDetail' => [
            'Status' => 'Finished', 'TotalRecords' => 2, 'ProcessedRecords' => 2, 'FailedRecords' => 1,
            'FeedErrors' => ['Error' => ['Code' => '9', 'Message' => 'Precio inválido']],
        ]]]])]);
        app(\App\Services\Channels\FalabellaFeedTracker::class)->refreshPending();

        $this->assertNull($la->fresh()->synced_price);
        $this->assertSame('live', $la->fresh()->status);
        $this->assertSame(2, app(PricePusher::class)->pending()->count());
    }

    public function test_falabella_rate_limit_leaves_prices_pending(): void
    {
        $v = $this->variant(5);
        $v->update(['sale_price' => 5000]);
        $l = $this->listing($v, 'falabella', 'SKU-A', ['synced_price' => 4800, 'last_payload' => null]);
        DB::table('falabella_api_calls')->insert(array_map(fn () => ['action' => 'x', 'called_at' => now()], range(1, 50)));
        $this->fake();

        $r = app(PricePusher::class)->run();

        $this->assertSame([0, 1], [$r['falabella']['pushed'], $r['falabella']['waiting']]);
        $this->assertSame(4800, $l->fresh()->synced_price);
    }

    public function test_the_command_respects_the_auto_push_switch(): void
    {
        $v = $this->variant(5);
        $v->update(['sale_price' => 11000]);
        $l = $this->listing($v, 'mercadolibre', 'MLC1', ['synced_price' => 10000]);
        $this->fake();

        config(['price.auto_push' => false]);
        $this->artisan('price:push')->expectsOutputToContain('desactivado')->assertSuccessful();
        $this->artisan('price:push', ['--dry-run' => true])->expectsOutputToContain('Precios pendientes de enviar: 1')->assertSuccessful();
        $this->assertSame(10000, $l->fresh()->synced_price);

        $this->artisan('price:push', ['--force' => true])->expectsOutputToContain('Mercado Libre: 1 enviados')->assertSuccessful();
        $this->assertSame(11000, $l->fresh()->synced_price);

        $event = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())->first(fn ($e) => str_contains($e->command, 'price:push'));
        $this->assertNotNull($event);
        $this->assertSame('*/5 * * * *', $event->expression);
    }

    // ---------------- Pantalla y endpoints ----------------

    protected function asUser(): void
    {
        $this->withoutVite();
        $this->actingAs(User::factory()->create());
    }

    public function test_the_stock_page_lists_prices_cost_and_the_state_per_platform(): void
    {
        $this->asUser();
        $v = $this->variant(5);
        $v->update(['sale_price' => 9990, 'cost_price' => 4000]);
        $this->listing($v, 'mercadolibre', 'MLC1', ['price' => 12990, 'synced_price' => 11000]);

        $this->get('/stock')->assertInertia(fn (Assert $p) => $p
            ->where('variants.data.0.sale_price', 9990)
            ->where('variants.data.0.cost_price', 4000)
            ->where('variants.data.0.listings.0.price', 12990)
            ->where('variants.data.0.listings.0.desired_price', 12990)
            ->where('variants.data.0.listings.0.synced_price', 11000)
            ->where('summary.pending_prices', 1)
            ->where('summary.held_prices', 0)
            ->etc());
    }

    public function test_saving_prices_updates_the_site_price_and_each_platform_price(): void
    {
        $this->asUser();
        $v = $this->variant(5);
        $ml = $this->listing($v, 'mercadolibre', 'MLC1', ['synced_price' => 9990, 'price_error' => 'viejo', 'price_held' => true]);
        $fal = $this->listing($v, 'falabella', 'SKU-1', ['price' => 8000, 'last_payload' => null]);

        $this->patch("/stock/variants/{$v->id}/prices", ['site' => 10990, 'channels' => ['mercadolibre' => 13990, 'falabella' => null]])
            ->assertSessionHasNoErrors()->assertSessionHas('success');

        $this->assertSame(10990, (int) $v->fresh()->sale_price);
        $this->assertSame([13990, null], [$ml->fresh()->price, $fal->fresh()->price]);             // vacío = igual al sitio
        $this->assertSame([null, false], [$ml->fresh()->price_error, $ml->fresh()->price_held]);   // un cambio nuevo reinicia lo retenido
    }

    public function test_price_input_is_validated(): void
    {
        $this->asUser();
        $v = $this->variant(5);

        foreach ([['site' => 0], ['site' => -5], ['site' => 'abc'], ['channels' => ['mercadolibre' => 0]], ['channels' => 'x']] as $bad) {
            $this->patch("/stock/variants/{$v->id}/prices", $bad)->assertSessionHasErrors();
        }
        $pos = \App\Models\Product::create(['name' => 'POS', 'source' => 'presencial', 'price' => 0])->variants()->create(['size' => 'M', 'sale_price' => 1]);
        $this->patch("/stock/variants/{$pos->id}/prices", ['site' => 5000])->assertNotFound();
    }

    public function test_confirming_a_held_price_sends_exactly_that_listing(): void
    {
        $this->asUser();
        $v = $this->variant(5);
        $v->update(['sale_price' => 99900]);
        $held = $this->listing($v, 'mercadolibre', 'MLC-RETENIDO', ['synced_price' => 9990]);
        $other = $this->variant(5, 'M', 'Rojo', null, 'Otro');
        $other->update(['sale_price' => 5000]);
        $this->listing($other, 'mercadolibre', 'MLC-OTRO', ['synced_price' => 4000]);              // otro cambio pendiente que NO se debe tocar
        $this->fake();
        app(PricePusher::class)->run();
        $this->assertTrue($held->fresh()->price_held);
        $this->fake();

        $this->post("/stock/listings/{$held->id}/price/confirm")->assertSessionHas('success', 'Precio confirmado y enviado.');

        $this->assertSame(99900, $held->fresh()->synced_price);
        $this->assertSame(['MLC-RETENIDO' => 99900], $this->mlPrices());
        $this->post("/stock/listings/{$held->id}/price/confirm")->assertStatus(422);                // ya no está retenido
    }

    public function test_push_now_sends_pending_prices(): void
    {
        $this->asUser();
        $v = $this->variant(5);
        $v->update(['sale_price' => 11000]);
        $l = $this->listing($v, 'mercadolibre', 'MLC1', ['synced_price' => 10000]);
        $this->fake();

        $this->post('/stock/prices/push')->assertSessionHas('success', fn ($m) => str_contains($m, 'Mercado Libre 1'));

        $this->assertSame(11000, $l->fresh()->synced_price);
    }
}
