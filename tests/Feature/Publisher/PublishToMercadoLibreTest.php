<?php

namespace Tests\Feature\Publisher;

use App\Jobs\PublishDraft;
use App\Models\ChannelListing;
use App\Models\ListingDraft;
use App\Models\Product;
use App\Models\PublisherConversation;
use App\Models\User;
use App\Services\ImageService;
use App\Services\Publisher\DraftPublisher;
use App\Services\Publisher\PublishBlockedException;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

class PublishToMercadoLibreTest extends PublisherTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->actingAs(User::factory()->create(['name' => 'Carlos']));
        config(['app.url' => 'http://sistemagyc.test', 'publisher.ml_picture_mode' => 'auto']);
    }

    protected function itemResponse(string $id, string $status = 'active'): array
    {
        return ['id' => $id, 'permalink' => "https://articulo.mercadolibre.cl/{$id}", 'status' => $status];
    }

    /** Mercado Libre simulado: categorías reales + validate/subida/creación configurables. */
    protected function fakeMl(?array $creates = null, $validate = null): void
    {
        // Un Http nuevo cada vez: los stubs de Laravel no se pisan (gana el primero registrado).
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::preventStrayRequests();

        // $creates: lista de [cuerpo, status] para las llamadas POST /items, en orden.
        $creates ??= [[$this->itemResponse('MLC1'), 201], [$this->itemResponse('MLC2'), 201]];
        $sequence = Http::sequence();
        foreach ($creates as [$body, $status]) {
            $sequence->push($body, $status);
        }

        Http::fake([
            '*/items/validate' => $validate ?? Http::response('', 204),
            '*/pictures/items/upload' => Http::response(['id' => '612345-MLC999_112026'], 201),
            '*/items/*/description' => Http::response(['plain_text' => 'ok'], 201),
            '*/items' => $sequence,
            '*/domain_discovery/search*' => Http::response($this->fixture('domain_discovery')),
            '*/categories/MLC10209/attributes' => Http::response($this->fixture('category_attributes_MLC10209')),
            '*/categories/MLC10209' => Http::response($this->fixture('category_MLC10209')),
        ]);
    }

    protected function approvedDraft(array $variantOverrides = [], int $photoSide = 700, int $photos = 2): ListingDraft
    {
        $c = PublisherConversation::create(['title' => 'Body']);
        $paths = [];
        for ($i = 0; $i < $photos; $i++) {
            $paths[] = app(ImageService::class)->storeChatImage($c, UploadedFile::fake()->image("f{$i}.jpg", $photoSide, $photoSide));
        }
        $c->messages()->create(['role' => 'user', 'content' => [$this->text('body')], 'images' => $paths]);

        $payload = $this->validDraft();
        foreach ($payload['product']['variants'] as $i => &$v) {
            $v['stock'] = 5;
            $v = array_replace($v, $variantOverrides[$i] ?? []);
        }
        unset($v);

        return $c->drafts()->create([
            'version' => 1, 'source' => 'ai', 'payload' => $payload,
            'status' => 'approved', 'payload_hash' => ListingDraft::hashOf($payload),
        ]);
    }

    protected function publisher(): DraftPublisher
    {
        return app(DraftPublisher::class);
    }

    protected function createdBodies(): array
    {
        return Http::recorded(fn (Request $r) => $r->method() === 'POST' && str_ends_with($r->url(), '/items'))
            ->map(fn ($pair) => $pair[0]->data())->values()->all();
    }

    // ---- Catálogo maestro ----

    public function test_the_draft_is_materialized_into_the_master_catalog(): void
    {
        $this->fakeMl();
        $draft = $this->approvedDraft();

        $this->publisher()->publish($draft, 'mercadolibre');

        $product = Product::catalog()->first();
        $this->assertSame('Body Algodón Manga Larga', $product->name);
        $this->assertSame('draft', $product->status);
        $this->assertSame('body-bebe-algodon-manga-larga', $product->slug);
        $this->assertSame('Body Bebé Algodón Manga Larga | GYC', $product->seo_title);
        $this->assertSame(['0-3 meses', '3-6 meses'], $product->variants()->orderBy('sort_order')->pluck('size')->all());
        $this->assertSame(5, $product->variants()->first()->stock);
        $this->assertSame(2, $product->images()->count());
        Storage::disk('public')->assertExists($product->images()->first()->path);
        $this->assertSame($product->id, $draft->fresh()->conversation->product_id);
    }

    public function test_materializing_twice_reuses_the_product_and_does_not_duplicate_anything(): void
    {
        $this->fakeMl();
        $draft = $this->approvedDraft();

        $this->publisher()->publish($draft, 'mercadolibre');
        $this->publisher()->publish($draft->fresh(), 'mercadolibre');

        $this->assertSame(1, Product::catalog()->count());
        $this->assertSame(2, Product::catalog()->first()->variants()->count());
        $this->assertSame(2, Product::catalog()->first()->images()->count());
    }

    public function test_small_photos_block_the_publication_and_leave_no_product_behind(): void
    {
        $this->fakeMl();
        $draft = $this->approvedDraft(photoSide: 300);

        try {
            $this->publisher()->publish($draft, 'mercadolibre');
            $this->fail('Debió bloquear por fotos chicas');
        } catch (PublishBlockedException $e) {
            $this->assertStringContainsString('500x500', $e->getMessage());
        }

        $this->assertSame(0, Product::catalog()->count());
        $this->assertSame(0, ChannelListing::count());
    }

    // ---- Cuerpos de ítem ----

    public function test_one_item_per_variant_with_attributes_from_draft_and_variant(): void
    {
        $this->fakeMl();
        $draft = $this->approvedDraft([0 => ['sku' => 'BODY-RN'], 1 => ['sku' => null]]);

        $this->publisher()->publish($draft, 'mercadolibre');

        [$first, $second] = $this->createdBodies();
        $this->assertSame('Body Bebé Algodón Manga Larga', $first['family_name']);
        $this->assertSame($first['family_name'], $second['family_name']);
        $this->assertSame('MLC10209', $first['category_id']);
        $this->assertSame(9990, $first['price']);
        $this->assertSame('CLP', $first['currency_id']);
        $this->assertSame(5, $first['available_quantity']);
        $this->assertSame('new', $first['condition']);
        $this->assertSame('buy_it_now', $first['buying_mode']);
        $this->assertSame('gold_special', $first['listing_type_id']);
        $this->assertArrayNotHasKey('variations', $first);
        $this->assertArrayNotHasKey('title', $first);

        $attrs = collect($first['attributes'])->keyBy('id');
        $this->assertSame('GYC', $attrs['BRAND']['value_name']);
        $this->assertSame('0-3 meses', $attrs['SIZE']['value_name']);
        $this->assertSame('Blanco', $attrs['COLOR']['value_name']);
        $this->assertSame('371795', $attrs['GENDER']['value_id']);          // fijo, se completa solo
        $this->assertSame('17055160', $attrs['EMPTY_GTIN_REASON']['value_id']);
        $this->assertSame('BODY-RN', $attrs['SELLER_SKU']['value_name']);
        $this->assertSame('3-6 meses', collect($second['attributes'])->firstWhere('id', 'SIZE')['value_name']);
    }

    public function test_a_variant_ean_replaces_the_empty_gtin_reason(): void
    {
        $this->fakeMl();
        $draft = $this->approvedDraft();
        $product = app(\App\Services\Publisher\CatalogMaterializer::class)->fromDraft($draft);
        $product->variants()->first()->update(['ean' => '7801234567890']);

        $this->publisher()->publish($draft->fresh(), 'mercadolibre');

        $attrs = collect($this->createdBodies()[0]['attributes'])->keyBy('id');
        $this->assertSame('7801234567890', $attrs['GTIN']['value_name']);
        $this->assertArrayNotHasKey('EMPTY_GTIN_REASON', $attrs->all());
    }

    public function test_photos_are_uploaded_once_to_ml_when_there_is_no_public_url(): void
    {
        config(['app.url' => 'http://localhost']);
        $this->fakeMl();

        $this->publisher()->publish($this->approvedDraft(), 'mercadolibre');

        $uploads = Http::recorded(fn (Request $r) => str_ends_with($r->url(), '/pictures/items/upload'));
        $this->assertCount(2, $uploads);                              // 2 fotos, no 2 fotos x 2 variantes
        $this->assertSame([['id' => '612345-MLC999_112026'], ['id' => '612345-MLC999_112026']], $this->createdBodies()[0]['pictures']);
    }

    public function test_photos_go_by_public_url_in_production(): void
    {
        config(['app.url' => 'https://sistema.gycconfecciones.cl']);
        $this->fakeMl();

        $this->publisher()->publish($this->approvedDraft(), 'mercadolibre');

        $pictures = $this->createdBodies()[0]['pictures'];
        $this->assertCount(2, $pictures);
        $this->assertArrayHasKey('source', $pictures[0]);
        $this->assertStringContainsString('/catalog/', $pictures[0]['source']);
        $this->assertCount(0, Http::recorded(fn (Request $r) => str_ends_with($r->url(), '/pictures/items/upload')));
    }

    public function test_a_variant_without_stock_blocks_everything(): void
    {
        $this->fakeMl();
        $draft = $this->approvedDraft([1 => ['stock' => 0]]);

        try {
            $this->publisher()->publish($draft, 'mercadolibre');
            $this->fail('Debió bloquear');
        } catch (PublishBlockedException $e) {
            $this->assertStringContainsString('3-6 meses', $e->getMessage());
            $this->assertStringContainsString('no tiene stock', $e->getMessage());
        }

        $this->assertCount(0, $this->createdBodies());
    }

    // ---- Publicación ----

    public function test_successful_publication_records_a_live_listing_per_variant(): void
    {
        $this->fakeMl();
        $draft = $this->approvedDraft();

        $report = $this->publisher()->publish($draft, 'mercadolibre');

        $this->assertSame(2, $report['published']);
        $this->assertSame(0, $report['failed']);

        $listings = ChannelListing::where('platform', 'mercadolibre')->orderBy('id')->get();
        $this->assertSame(['MLC1', 'MLC2'], $listings->pluck('external_id')->all());
        $this->assertSame(['live', 'live'], $listings->pluck('status')->all());
        $this->assertSame('https://articulo.mercadolibre.cl/MLC1', $listings[0]->external_url);
        $this->assertNotNull($listings[0]->published_at);
        $this->assertSame('Body Bebé Algodón Manga Larga', $listings[0]->last_payload['family_name']);
        $this->assertSame($listings[0]->variant_id, Product::catalog()->first()->variants()->orderBy('sort_order')->first()->id);

        // Todo se validó ANTES de crear el primer ítem.
        $order = Http::recorded()->map(fn ($p) => $p[0]->method() . ' ' . parse_url($p[0]->url(), PHP_URL_PATH))->values();
        $firstCreate = $order->search('POST /items');
        $this->assertSame(2, $order->take($firstCreate)->filter(fn ($x) => $x === 'POST /items/validate')->count());
    }

    public function test_one_rejected_variant_stops_the_whole_publication_before_creating_anything(): void
    {
        $this->fakeMl(validate: Http::sequence()
            ->push('', 204)
            ->push($this->fixture('validate_invalid_attributes'), 400));

        try {
            $this->publisher()->publish($this->approvedDraft(), 'mercadolibre');
            $this->fail('Debió bloquear');
        } catch (PublishBlockedException $e) {
            $this->assertStringContainsString('no se publicó nada', $e->getMessage());
            $this->assertStringContainsString('3-6 meses', $e->getMessage());
            $this->assertStringContainsString('GENDER', $e->getMessage());
        }

        $this->assertCount(0, $this->createdBodies());
        $this->assertSame('error', ChannelListing::orderBy('id')->get()[1]->status);
        $this->assertNotNull(ChannelListing::orderBy('id')->get()[1]->last_error);
    }

    public function test_a_partial_failure_can_be_retried_without_duplicating_what_is_live(): void
    {
        $this->fakeMl([
            [$this->itemResponse('MLC1'), 201],
            [['message' => 'Validation error', 'error' => 'validation_error', 'status' => 400, 'cause' => [
                ['type' => 'error', 'code' => 'item.price.invalid', 'message' => 'Price is invalid', 'references' => ['price']],
            ]], 400],
        ]);
        $draft = $this->approvedDraft();

        $first = $this->publisher()->publish($draft, 'mercadolibre');
        $this->assertSame(1, $first['published']);
        $this->assertSame(1, $first['failed']);
        $this->assertStringContainsString('3-6 meses', $first['errors'][0]);
        $this->assertSame(['live', 'error'], ChannelListing::orderBy('id')->pluck('status')->all());

        // Reintento: ahora ML acepta; solo se crea la variante que faltaba.
        $this->fakeMl([[$this->itemResponse('MLC2'), 201]]);
        $retry = $this->publisher()->publish($draft->fresh(), 'mercadolibre');

        $this->assertSame(1, $retry['published']);
        $this->assertSame(1, $retry['already']);
        $this->assertCount(1, $this->createdBodies());
        $this->assertSame(['MLC1', 'MLC2'], ChannelListing::orderBy('id')->pluck('external_id')->all());
        $this->assertNull(ChannelListing::orderBy('id')->get()[1]->last_error);
    }

    public function test_publishing_again_after_success_creates_nothing(): void
    {
        $this->fakeMl();
        $draft = $this->approvedDraft();
        $this->publisher()->publish($draft, 'mercadolibre');

        $this->fakeMl([]);
        $again = $this->publisher()->publish($draft->fresh(), 'mercadolibre');

        $this->assertSame(0, $again['published']);
        $this->assertSame(2, $again['already']);
        $this->assertCount(0, $this->createdBodies());
        $this->assertSame(2, ChannelListing::count());
    }

    public function test_only_approved_unchanged_drafts_can_be_published(): void
    {
        $this->fakeMl();

        $draft = $this->approvedDraft();
        $draft->update(['status' => 'draft']);
        $this->assertBlocked($draft, 'no está aprobado');

        $draft = $this->approvedDraft();
        $payload = $draft->payload;
        $payload['channels']['site']['seo_title'] = 'Cambiado después de aprobar';
        $draft->update(['payload' => $payload]); // el hash ya no coincide
        $this->assertBlocked($draft, 'cambió después de aprobarse');

        $this->assertBlocked($this->approvedDraft(), 'todavía no se puede publicar', 'falabella');
        $this->assertCount(0, $this->createdBodies());
        $this->assertSame(0, Product::catalog()->count());
    }

    protected function assertBlocked(ListingDraft $draft, string $needle, string $platform = 'mercadolibre'): void
    {
        try {
            $this->publisher()->publish($draft, $platform);
            $this->fail('Debió bloquear: ' . $needle);
        } catch (PublishBlockedException $e) {
            $this->assertStringContainsString($needle, $e->getMessage());
        }
    }

    // ---- Job ----

    public function test_the_job_records_done_failed_and_unexpected_states(): void
    {
        $this->fakeMl();
        $draft = $this->approvedDraft();

        PublishDraft::dispatchSync($draft->id, 'mercadolibre');
        $state = $draft->fresh()->publishState('mercadolibre');
        $this->assertSame('done', $state['state']);
        $this->assertStringContainsString('2 ítem(s) publicado(s)', $state['message']);

        $blocked = $this->approvedDraft();
        $blocked->update(['status' => 'draft']);
        PublishDraft::dispatchSync($blocked->id, 'mercadolibre');
        $this->assertSame('failed', $blocked->fresh()->publishState('mercadolibre')['state']);
        $this->assertStringContainsString('no está aprobado', $blocked->fresh()->publishState('mercadolibre')['message']);

        Http::fake(['*' => Http::response('boom', 500)]);
        $boom = $this->approvedDraft();
        PublishDraft::dispatchSync($boom->id, 'mercadolibre');
        $this->assertSame('failed', $boom->fresh()->publishState('mercadolibre')['state']);
    }

    // ---- Endpoint ----

    public function test_the_publish_endpoint_requires_an_approved_unchanged_draft(): void
    {
        $this->fakeMl();
        $draft = $this->approvedDraft();

        $draft->update(['status' => 'draft']);
        $this->postJson("/publicador/drafts/{$draft->id}/publish", ['channel' => 'mercadolibre'])->assertStatus(422);

        $draft->update(['status' => 'approved', 'payload_hash' => 'otro']);
        $this->postJson("/publicador/drafts/{$draft->id}/publish", ['channel' => 'mercadolibre'])->assertStatus(422);

        $this->postJson("/publicador/drafts/{$draft->id}/publish", ['channel' => 'falabella'])->assertStatus(422);
        $this->postJson("/publicador/drafts/{$draft->id}/publish", [])->assertStatus(422);
        $this->assertCount(0, $this->createdBodies());
    }

    public function test_the_publish_endpoint_runs_the_job_and_exposes_the_listings(): void
    {
        $this->fakeMl();
        $draft = $this->approvedDraft();

        $json = $this->postJson("/publicador/drafts/{$draft->id}/publish", ['channel' => 'mercadolibre'])->assertOk()->json('draft');

        $this->assertSame('done', $json['publish']['mercadolibre']['state']);
        $this->assertCount(2, $json['listings']);
        $this->assertSame('MLC1', $json['listings'][0]['external_id']);
        $this->assertSame('0-3 meses / Blanco', $json['listings'][0]['variant']);
        $this->assertTrue($json['can_publish']);
    }

    public function test_the_publish_endpoint_rejects_a_second_click_while_publishing(): void
    {
        $this->fakeMl();
        $draft = $this->approvedDraft();
        $draft->setPublishState('mercadolibre', 'running');

        $this->postJson("/publicador/drafts/{$draft->id}/publish", ['channel' => 'mercadolibre'])->assertStatus(409);
        $this->assertCount(0, $this->createdBodies());

        // Un estado "running" viejo (job caído) no bloquea para siempre.
        $this->travel(40)->minutes();
        $this->postJson("/publicador/drafts/{$draft->id}/publish", ['channel' => 'mercadolibre'])->assertOk();
    }

    public function test_the_draft_key_changes_when_a_publication_advances_so_polling_resends_it(): void
    {
        $this->fakeMl();
        $draft = $this->approvedDraft();
        $c = $draft->conversation;

        $before = $this->getJson("/publicador/conversations/{$c->id}")->json('draft_key');
        $this->postJson("/publicador/drafts/{$draft->id}/publish", ['channel' => 'mercadolibre']);
        $after = $this->getJson("/publicador/conversations/{$c->id}?draft={$before}")->json();

        $this->assertNotSame($before, $after['draft_key']);
        $this->assertNotNull($after['draft']);
    }

    public function test_editing_an_approved_draft_after_publishing_does_not_republish_automatically(): void
    {
        $this->fakeMl();
        $draft = $this->approvedDraft();
        $this->postJson("/publicador/drafts/{$draft->id}/publish", ['channel' => 'mercadolibre'])->assertOk();

        $edited = $draft->payload;
        $edited['channels']['site']['seo_title'] = 'Nuevo título';
        $this->patchJson("/publicador/drafts/{$draft->id}", ['payload' => $edited])->assertOk();

        $v2 = $draft->conversation->drafts()->where('version', 2)->first();
        $this->assertSame('draft', $v2->status);
        $this->postJson("/publicador/drafts/{$v2->id}/publish", ['channel' => 'mercadolibre'])->assertStatus(422);
        $this->assertSame(2, ChannelListing::count());
    }

    public function test_republishing_never_overwrites_the_stock_the_system_already_tracks(): void
    {
        $this->fakeMl();
        $draft = $this->approvedDraft();
        $this->publisher()->publish($draft, 'mercadolibre');

        // Dos ventas bajaron el stock maestro; el borrador aprobado sigue diciendo 5.
        $variant = Product::catalog()->first()->variants()->orderBy('sort_order')->first();
        app(\App\Services\Stock\StockService::class)->adjust($variant, -3, 'sale', 'order:1');

        $this->fakeMl([]);
        $this->publisher()->publish($draft->fresh(), 'mercadolibre');
        app(\App\Services\Publisher\CatalogMaterializer::class)->fromDraft($draft->fresh());

        $this->assertSame(2, $variant->fresh()->stock);
    }

    public function test_a_published_variant_that_sold_out_does_not_block_completing_the_others(): void
    {
        $this->fakeMl([
            [$this->itemResponse('MLC1'), 201],
            [['message' => 'Validation error', 'error' => 'validation_error', 'status' => 400, 'cause' => [
                ['type' => 'error', 'code' => 'item.price.invalid', 'message' => 'Price is invalid', 'references' => ['price']],
            ]], 400],
        ]);
        $draft = $this->approvedDraft();
        $this->publisher()->publish($draft, 'mercadolibre');                          // la 1.ª queda viva, la 2.ª falla

        $first = Product::catalog()->first()->variants()->orderBy('sort_order')->first();
        $first->update(['stock' => 0]);                                              // la ya publicada se agotó

        $this->fakeMl([[$this->itemResponse('MLC2'), 201]]);
        $report = $this->publisher()->publish($draft->fresh(), 'mercadolibre');

        $this->assertSame([1, 1, 0], [$report['published'], $report['already'], $report['failed']]);
        $this->assertSame(['MLC1', 'MLC2'], ChannelListing::orderBy('id')->pluck('external_id')->all());
    }

    public function test_publishing_state_of_two_channels_is_not_lost_when_updated_from_stale_copies(): void
    {
        $draft = $this->approvedDraft();
        $copyA = ListingDraft::find($draft->id);
        $copyB = ListingDraft::find($draft->id);

        $copyA->setPublishState('mercadolibre', 'running');
        $copyB->setPublishState('site', 'running');          // copia vieja: no debe borrar lo de Mercado Libre

        $state = $draft->fresh()->publish_state;
        $this->assertSame(['running', 'running'], [$state['mercadolibre']['state'], $state['site']['state']]);
    }

    protected function draftWithMlPrices(array $mlPrices, int $sitePrice = 9990): ListingDraft
    {
        $draft = $this->approvedDraft();
        $payload = $draft->payload;
        foreach ($payload['product']['variants'] as $i => &$v) {
            $v['price'] = $sitePrice;
            $v['channel_prices'] = ['mercadolibre' => $mlPrices[$i] ?? null];
        }
        unset($v);
        $draft->update(['payload' => $payload, 'payload_hash' => ListingDraft::hashOf($payload)]);

        return $draft->fresh();
    }

    public function test_each_item_is_published_at_its_mercado_libre_price_while_the_site_keeps_its_own(): void
    {
        $this->fakeMl();
        $draft = $this->draftWithMlPrices([12990, null]);        // la 1.ª con precio propio; la 2.ª igual al sitio

        $this->publisher()->publish($draft, 'mercadolibre');

        $this->assertSame([12990, 9990], array_column($this->createdBodies(), 'price'));
        // El catálogo maestro (y por lo tanto el sitio y su API) conserva el precio del sitio.
        $this->assertSame([9990.0, 9990.0], Product::catalog()->first()->variants()->orderBy('sort_order')->pluck('sale_price')->map(fn ($p) => (float) $p)->all());
        $this->assertSame(12990, ChannelListing::orderBy('id')->first()->last_payload['price']);
    }

    public function test_a_mercado_libre_price_below_the_category_minimum_blocks_the_publication(): void
    {
        $this->fakeMl();
        $draft = $this->draftWithMlPrices([500, null]);

        try {
            $this->publisher()->publish($draft, 'mercadolibre');
            $this->fail('Debió bloquear');
        } catch (PublishBlockedException $e) {
            $this->assertStringContainsString('el precio en Mercado Libre está bajo el mínimo', $e->getMessage());
        }

        $this->assertCount(0, $this->createdBodies());
    }

    public function test_claude_cannot_wipe_the_prices_the_owner_set(): void
    {
        $this->fakeMl();
        $draft = $this->draftWithMlPrices([12990, 13990]);
        $conversation = $draft->conversation;
        $draft->update(['source' => 'manual']);
        $newVersion = $this->validDraft();                      // una versión de Claude que no conoce los precios por plataforma

        $result = app(\App\Services\Publisher\Tools\SaveDraftTool::class)->run($newVersion, $conversation);

        $saved = $conversation->drafts()->where('version', $result['version'])->first()->payload;
        $this->assertSame([12990, 13990], array_map(fn ($v) => $v['channel_prices']['mercadolibre'], $saved['product']['variants']));
    }
}
