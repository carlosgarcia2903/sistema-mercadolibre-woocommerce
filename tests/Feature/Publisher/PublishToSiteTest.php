<?php

namespace Tests\Feature\Publisher;

use App\Jobs\PublishDraft;
use App\Models\ChannelListing;
use App\Models\ListingDraft;
use App\Models\Product;
use App\Models\PublisherConversation;
use App\Models\User;
use App\Services\Channels\SitePublisher;
use App\Services\ImageService;
use App\Services\Publisher\DraftPublisher;
use App\Services\Publisher\PublishBlockedException;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;

class PublishToSiteTest extends PublisherTestCase
{
    const TOKEN = 'token-de-prueba-del-sitio';

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->actingAs(User::factory()->create(['name' => 'Carlos']));
        config([
            'site.api_token' => self::TOKEN,
            'site.public_url' => 'https://gycconfecciones.cl',
            'site.hide_out_of_stock' => true,
            'site.revalidate_url' => null,
            'app.url' => 'https://sistema.gycconfecciones.cl',
        ]);
    }

    protected function approvedDraft(int $photos = 1, int $stock = 5, ?array $payload = null, ?PublisherConversation $conversation = null, int $version = 1): ListingDraft
    {
        $c = $conversation ?? PublisherConversation::create(['title' => 'Body']);

        if (!$conversation) {
            $paths = [];
            for ($i = 0; $i < $photos; $i++) {
                $paths[] = app(ImageService::class)->storeChatImage($c, UploadedFile::fake()->image("f{$i}.jpg", 700, 700));
            }
            $c->messages()->create(['role' => 'user', 'content' => [$this->text('body')], 'images' => $paths ?: null]);
        }

        $payload ??= $this->validDraft();
        foreach ($payload['product']['variants'] as &$v) {
            $v['stock'] = $stock;
        }
        unset($v);

        return $c->drafts()->create([
            'version' => $version, 'source' => 'ai', 'payload' => $payload,
            'status' => 'approved', 'payload_hash' => ListingDraft::hashOf($payload),
        ]);
    }

    protected function publisher(): DraftPublisher
    {
        return app(DraftPublisher::class);
    }

    protected function api(string $path): \Illuminate\Testing\TestResponse
    {
        return $this->getJson("/api/v1/{$path}", ['Authorization' => 'Bearer ' . self::TOKEN]);
    }

    public function test_publishing_to_the_site_activates_the_product_and_the_api_serves_it(): void
    {
        $draft = $this->approvedDraft();

        $report = $this->publisher()->publish($draft, 'site');

        $this->assertSame(1, $report['published']);
        $this->assertStringContainsString('Publicado en el sitio: https://gycconfecciones.cl/producto/body-bebe-algodon-manga-larga', $report['summary']);

        $product = Product::catalog()->first();
        $this->assertSame('active', $product->status);

        $listing = ChannelListing::where('platform', 'site')->first();
        $this->assertNull($listing->variant_id);
        $this->assertSame('body-bebe-algodon-manga-larga', $listing->external_id);
        $this->assertSame('live', $listing->status);
        $this->assertSame($product->id, $listing->product_id);

        // De punta a punta: lo aprobado en el chat es lo que entrega la API del sitio.
        $d = $this->api('products/body-bebe-algodon-manga-larga')->assertOk()->json('data');
        $this->assertSame('Body Algodón Manga Larga', $d['name']);
        $this->assertSame('Body Bebé Algodón Manga Larga | GYC', $d['seo']['title']);
        $this->assertSame('<h2>Body para bebé</h2><p>Cómodo para el día a día.</p>', $d['description_html']);
        $this->assertSame(['Manga larga', 'Cierre cómodo', 'Varias tallas'], $d['bullets']);
        $this->assertSame('¿Qué tallas hay?', $d['faq'][0]['question']);
        $this->assertCount(2, $d['variants']);
        $this->assertCount(1, $d['images']);
        $this->assertCount(1, $this->api('products')->json('data'));
    }

    public function test_site_publishing_is_independent_from_mercado_libre(): void
    {
        $this->publisher()->publish($this->approvedDraft(), 'site');

        $this->assertSame(0, ChannelListing::where('platform', 'mercadolibre')->count());
        $this->assertSame(1, ChannelListing::where('platform', 'site')->count());
    }

    public function test_publishing_again_updates_the_sheet_without_changing_the_url_or_duplicating(): void
    {
        $first = $this->approvedDraft();
        $this->publisher()->publish($first, 'site');
        $slug = Product::catalog()->first()->slug;

        $payload = $first->payload;
        $payload['product']['name'] = 'Body Algodón Orgánico';
        $payload['channels']['site']['slug'] = 'otro-slug-no-debe-cambiar-la-url';
        $payload['channels']['site']['bullets'] = ['Solo uno'];
        $second = $this->approvedDraft(payload: $payload, conversation: $first->conversation, version: 2);
        $report = $this->publisher()->publish($second, 'site');

        $this->assertSame(0, $report['published']);
        $this->assertStringContainsString('Ficha del sitio actualizada', $report['summary']);
        $this->assertSame(1, Product::catalog()->count());
        $this->assertSame(1, ChannelListing::where('platform', 'site')->count());
        $this->assertSame($slug, Product::catalog()->first()->slug);   // no se rompe la URL ya publicada

        $d = $this->api("products/{$slug}")->json('data');
        $this->assertSame('Body Algodón Orgánico', $d['name']);
        $this->assertSame(['Solo uno'], $d['bullets']);
    }

    public function test_a_product_without_photos_cannot_be_published_on_the_site(): void
    {
        $draft = $this->approvedDraft(photos: 0);

        try {
            $this->publisher()->publish($draft, 'site');
            $this->fail('Debió bloquear');
        } catch (PublishBlockedException $e) {
            $this->assertStringContainsString('al menos una', $e->getMessage());
        }

        $this->assertSame('draft', Product::catalog()->first()->status);
        $this->assertSame(0, ChannelListing::count());
    }

    public function test_without_stock_it_is_active_but_not_visible_and_the_user_is_warned(): void
    {
        $draft = $this->approvedDraft(stock: 0);

        $report = $this->publisher()->publish($draft, 'site');

        $this->assertStringContainsString('no se verá en el sitio', $report['summary']);
        $this->assertSame('active', Product::catalog()->first()->status);
        $this->assertCount(0, $this->api('products')->json('data'));
        $this->api('products/body-bebe-algodon-manga-larga')->assertNotFound();
    }

    public function test_the_site_is_notified_when_a_webhook_is_configured(): void
    {
        config(['site.revalidate_url' => 'https://gycconfecciones.cl/api/revalidate', 'site.revalidate_secret' => 'secreto-123']);
        Http::fake(['gycconfecciones.cl/*' => Http::response(['ok' => true])]);

        $report = $this->publisher()->publish($this->approvedDraft(), 'site');

        Http::assertSent(fn (Request $r) => $r->url() === 'https://gycconfecciones.cl/api/revalidate'
            && $r->header('X-Revalidate-Secret')[0] === 'secreto-123'
            && $r['event'] === 'product.published'
            && $r['slug'] === 'body-bebe-algodon-manga-larga'
            && $r['path'] === '/producto/body-bebe-algodon-manga-larga');
        $this->assertStringNotContainsString('no se pudo avisar', $report['summary']);
    }

    public function test_a_failing_webhook_does_not_undo_the_publication(): void
    {
        config(['site.revalidate_url' => 'https://gycconfecciones.cl/api/revalidate']);
        Http::fake(['*' => Http::response('error', 500)]);

        $report = $this->publisher()->publish($this->approvedDraft(), 'site');

        $this->assertSame(1, $report['published']);
        $this->assertStringContainsString('no se pudo avisar al sitio', $report['summary']);
        $this->assertStringContainsString('HTTP 500', ChannelListing::where('platform', 'site')->first()->last_error);
        $this->assertSame('active', Product::catalog()->first()->status);
    }

    public function test_no_http_call_is_made_without_a_webhook(): void
    {
        Http::fake();

        $this->publisher()->publish($this->approvedDraft(), 'site');

        Http::assertNothingSent();
    }

    public function test_the_job_and_endpoint_report_the_site_publication(): void
    {
        $draft = $this->approvedDraft();

        $json = $this->postJson("/publicador/drafts/{$draft->id}/publish", ['channel' => 'site'])->assertOk()->json('draft');

        $this->assertSame('done', $json['publish']['site']['state']);
        $this->assertStringContainsString('Publicado en el sitio', $json['publish']['site']['message']);
        $this->assertCount(1, $json['listings']);
        $this->assertSame('site', $json['listings'][0]['platform']);
        $this->assertArrayNotHasKey('mercadolibre', (array) $json['publish']);

        // Unas ediciones después de aprobar exigen aprobar de nuevo antes de volver a publicar.
        $draft->update(['status' => 'draft']);
        PublishDraft::dispatchSync($draft->id, 'site');
        $this->assertSame('failed', $draft->fresh()->publishState('site')['state']);
    }

    public function test_the_site_publisher_has_no_stock_or_price_to_push_and_reports_status(): void
    {
        $this->publisher()->publish($this->approvedDraft(), 'site');
        $listing = ChannelListing::where('platform', 'site')->first();
        $site = app(SitePublisher::class);

        $this->assertTrue($site->updateStock($listing, 3)->ok);
        $this->assertTrue($site->updatePrice($listing, 1000)->ok);
        $status = $site->status($listing);
        $this->assertSame('active', $status['status']);
        $this->assertSame(10, (int) $status['stock']);
        $this->assertSame('https://gycconfecciones.cl/producto/body-bebe-algodon-manga-larga', $status['url']);
    }

    public function test_the_agent_tools_degrade_gracefully_for_the_site_channel(): void
    {
        // El sitio no tiene categorías externas: la herramienta devuelve un error útil, no una excepción.
        $this->fakeClaude([
            $this->claude([$this->toolUse('a', 'suggest_category', ['channel' => 'site', 'query' => 'body'])], 'tool_use'),
            $this->claude([$this->text('ok')]),
        ]);
        $c = PublisherConversation::create();
        app(\App\Services\Publisher\PublisherAgent::class)->addUserMessage($c, 'hola');

        app(\App\Services\Publisher\PublisherAgent::class)->run($c);

        $result = $this->sentBody(1)['messages'][2]['content'][0];
        $this->assertTrue($result['is_error']);
        $this->assertStringContainsString('no hay datos de categorías', $result['content']);
    }

    public function test_the_site_api_serves_the_site_price_not_the_mercado_libre_one(): void
    {
        $payload = $this->validDraft();
        foreach ($payload['product']['variants'] as &$v) {
            $v['price'] = 9990;
            $v['channel_prices'] = ['mercadolibre' => 14990];
        }
        unset($v);

        $this->publisher()->publish($this->approvedDraft(payload: $payload), 'site');

        $item = $this->api('products')->json('data.0');
        $this->assertSame([9990, 9990], [$item['price_from'], $item['price_to']]);
        $this->assertStringNotContainsString('14990', $this->api('products/body-bebe-algodon-manga-larga')->getContent());
    }
}
