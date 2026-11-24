<?php

namespace Tests\Feature\Channels;

use App\Models\ChannelListing;
use App\Services\Channels\ChannelManager;
use App\Services\Channels\ChannelNotImplementedException;
use App\Services\Channels\MercadoLibrePublisher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * Las fixtures de tests/Fixtures/ml son respuestas REALES de la API de ML Chile
 * capturadas con `publisher:probe` el 23-nov-2026.
 *
 * Ningún caso responde 401: el cliente reaccionaría renovando el token y
 * escribiéndolo en el .env real.
 */
class MercadoLibrePublisherTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.mercadolibre.token' => 'fake-token',
            'services.mercadolibre.refresh_token' => 'fake-refresh',
            'services.mercadolibre.url' => 'https://api.mercadolibre.com',
        ]);
        Http::preventStrayRequests();
    }

    protected function fixture(string $name): array
    {
        return json_decode(file_get_contents(base_path("tests/Fixtures/ml/{$name}.json")), true);
    }

    protected function publisher(): MercadoLibrePublisher
    {
        return app(MercadoLibrePublisher::class);
    }

    protected function listing(?string $externalId = 'MLC123'): ChannelListing
    {
        return new ChannelListing(['platform' => 'mercadolibre', 'external_id' => $externalId]);
    }

    public function test_suggest_categories_normalizes_domain_discovery(): void
    {
        Http::fake(['*/domain_discovery/search*' => Http::response($this->fixture('domain_discovery'))]);

        $cats = $this->publisher()->suggestCategories('body bebe algodon');

        $this->assertSame('MLC10209', $cats[0]['id']);
        $this->assertSame('Bodys y Enteritos', $cats[0]['name']);
        $this->assertCount(4, $cats);
    }

    public function test_attributes_are_normalized_and_flag_required_fixed_and_hidden(): void
    {
        Http::fake(['*/categories/MLC10209/attributes' => Http::response($this->fixture('category_attributes_MLC10209'))]);

        $attrs = collect($this->publisher()->attributes('MLC10209'))->keyBy('id');

        $this->assertTrue($attrs['BRAND']['required']);
        $this->assertTrue($attrs['SIZE']['required']);
        $this->assertTrue($attrs['COLOR']['allow_variations']);
        $this->assertGreaterThan(10, count($attrs['COLOR']['values']));

        $this->assertTrue($attrs['GENDER']['fixed']);
        $this->assertSame([['id' => '371795', 'name' => 'Bebés']], $attrs['GENDER']['values']);

        $this->assertTrue($attrs['GTIN']['conditional_required']);
        $this->assertFalse($attrs['GTIN']['required']);

        // read_only = lo fija ML; hidden solo significa «no se muestra por defecto» y sí se envía.
        $this->assertFalse($attrs['PACKAGE_HEIGHT']['editable']);
        $this->assertFalse($attrs['AGE_GROUP']['editable']);
        $this->assertTrue($attrs['EMPTY_GTIN_REASON']['editable']);
        $this->assertTrue($attrs['EMPTY_GTIN_REASON']['hidden']);
        $this->assertTrue($attrs['BRAND']['editable']);
        $this->assertFalse($attrs['BRAND']['hidden']);
    }

    public function test_attributes_are_cached_between_calls(): void
    {
        Http::fake(['*/categories/MLC10209/attributes' => Http::response($this->fixture('category_attributes_MLC10209'))]);

        $this->publisher()->attributes('MLC10209');
        $this->publisher()->attributes('MLC10209');

        Http::assertSentCount(1);
    }

    public function test_stale_cache_is_served_when_ml_fails(): void
    {
        Http::fake(['*/categories/MLC10209/attributes' => Http::sequence()
            ->push($this->fixture('category_attributes_MLC10209'))
            ->push(['message' => 'boom'], 500)]);

        $first = $this->publisher()->attributes('MLC10209');
        $this->travel(2)->days();
        $second = $this->publisher()->attributes('MLC10209');

        $this->assertSame($first, $second);
        Http::assertSentCount(2);
    }

    public function test_category_rules_expose_title_and_price_limits(): void
    {
        Http::fake(['*/categories/MLC10209' => Http::response($this->fixture('category_MLC10209'))]);

        $rules = $this->publisher()->categoryRules('MLC10209');

        $this->assertSame(60, $rules['max_title_length']);
        $this->assertSame(1100, $rules['min_price']);
        $this->assertSame(12, $rules['max_pictures']);
        $this->assertSame('Bebés > Vestuario para Bebés > Bodys y Enteritos', $rules['path']);
    }

    public function test_validate_translates_real_family_name_errors(): void
    {
        Http::fake(['*/items/validate' => Http::response($this->fixture('validate_family_name_required'), 400)]);

        $result = $this->publisher()->validate(['title' => 'x']);

        $this->assertFalse($result->ok);
        $text = implode(' | ', $result->messages());
        $this->assertStringContainsString('family_name', $text);
        $this->assertStringContainsString('un ítem por cada talla/color', $text);
    }

    public function test_validate_translates_real_attribute_errors_and_warnings(): void
    {
        Http::fake(['*/items/validate' => Http::response($this->fixture('validate_invalid_attributes'), 400)]);

        $result = $this->publisher()->validate(['family_name' => 'x']);

        $this->assertFalse($result->ok);
        $fields = array_column($result->errors, 'field');
        $this->assertContains('GENDER', $fields);
        $this->assertContains('EMPTY_GTIN_REASON', $fields);
        $this->assertStringContainsString('valores permitidos', $result->errors[0]['message']);

        $this->assertCount(1, $result->warnings);
        $this->assertStringContainsString('lo fija la categoría', $result->warnings[0]['message']);
    }

    public function test_validate_ok_when_ml_accepts(): void
    {
        Http::fake(['*/items/validate' => Http::response('', 204)]);

        $result = $this->publisher()->validate(['family_name' => 'Body', 'description' => 'no viaja']);

        $this->assertTrue($result->ok);
        Http::assertSent(fn (Request $r) => !array_key_exists('description', $r->data()));
    }

    public function test_publish_creates_item_and_sets_description_separately(): void
    {
        Http::fake([
            '*/items/MLC999/description' => Http::response(['plain_text' => 'ok'], 201),
            '*/items' => Http::response(['id' => 'MLC999', 'permalink' => 'https://articulo.mercadolibre.cl/MLC-999', 'status' => 'active'], 201),
        ]);

        $result = $this->publisher()->publish(['family_name' => 'Body', 'price' => 9990, 'description' => 'Suave y cómodo']);

        $this->assertTrue($result->ok);
        $this->assertSame('MLC999', $result->externalId);
        $this->assertSame('https://articulo.mercadolibre.cl/MLC-999', $result->url);
        $this->assertSame('active', $result->status);

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/items')
            && !array_key_exists('description', $r->data()));
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/items/MLC999/description')
            && $r->data() === ['plain_text' => 'Suave y cómodo']);
    }

    public function test_publish_succeeds_with_warning_when_description_fails(): void
    {
        Http::fake([
            '*/items/MLC999/description' => Http::response(['message' => 'x', 'status' => 400], 400),
            '*/items' => Http::response(['id' => 'MLC999', 'permalink' => 'u', 'status' => 'active'], 201),
        ]);

        $result = $this->publisher()->publish(['family_name' => 'Body', 'description' => 'Texto']);

        $this->assertTrue($result->ok);
        $this->assertSame('MLC999', $result->externalId);
        $this->assertSame('description_failed', $result->warnings[0]['code']);
    }

    public function test_publish_failure_returns_errors_and_skips_description(): void
    {
        Http::fake(['*/items' => Http::response($this->fixture('validate_family_name_required'), 400)]);

        $result = $this->publisher()->publish(['title' => 'x', 'description' => 'Texto']);

        $this->assertFalse($result->ok);
        $this->assertNull($result->externalId);
        Http::assertSentCount(1);
    }

    public function test_http_error_without_detail_still_reports_something(): void
    {
        Http::fake(['*/items' => Http::response('', 503)]);

        $result = $this->publisher()->publish(['family_name' => 'x']);

        $this->assertFalse($result->ok);
        $this->assertSame('http_503', $result->errors[0]['code']);
    }

    public function test_update_stock_and_price_send_expected_bodies(): void
    {
        Http::fake(['*/items/MLC123' => Http::response(['id' => 'MLC123', 'status' => 'active'], 200)]);

        $this->assertTrue($this->publisher()->updateStock($this->listing(), 7)->ok);
        $this->assertTrue($this->publisher()->updateStock($this->listing(), -3)->ok);
        $this->assertTrue($this->publisher()->updatePrice($this->listing(), 9990.4)->ok);

        $bodies = Http::recorded()->map(fn ($pair) => $pair[0]->data())->all();
        $this->assertSame([['available_quantity' => 7], ['available_quantity' => 0], ['price' => 9990]], $bodies);
        Http::assertSent(fn (Request $r) => $r->method() === 'PUT');
    }

    public function test_status_maps_item_and_handles_missing_items(): void
    {
        Http::fake([
            '*/items/MLC123' => Http::response(['status' => 'paused', 'sub_status' => ['out_of_stock'], 'permalink' => 'u', 'available_quantity' => 0, 'price' => 9990]),
            '*/items/MLC404' => Http::response(['message' => 'not found'], 404),
        ]);

        $status = $this->publisher()->status($this->listing());
        $this->assertSame('paused', $status['status']);
        $this->assertSame(['out_of_stock'], $status['sub_status']);

        $this->assertSame('not_found', $this->publisher()->status($this->listing('MLC404'))['status']);
    }

    public function test_updates_require_an_external_id(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->publisher()->updateStock($this->listing(null), 5);
    }

    public function test_manager_resolves_active_channels_and_rejects_others(): void
    {
        $manager = app(ChannelManager::class);

        $this->assertInstanceOf(MercadoLibrePublisher::class, $manager->for('mercadolibre'));
        $this->assertSame(['mercadolibre', 'falabella', 'site'], $manager->platforms());
        $this->assertInstanceOf(\App\Services\Channels\FalabellaPublisher::class, $manager->for('falabella'));

        $this->expectException(InvalidArgumentException::class);
        $manager->for('paris');
    }

    public function test_unbuilt_channels_fail_loudly(): void
    {
        // Hoy todos los canales activos tienen adaptador; la base `UnimplementedPublisher` sigue
        // fallando fuerte para cualquier canal futuro que se registre sin terminar.
        $future = new class extends \App\Services\Channels\UnimplementedPublisher {
            public function platform(): string
            {
                return 'futuro';
            }
        };
        $this->assertSame('futuro', $future->platform());

        $this->expectException(ChannelNotImplementedException::class);
        $future->validate([]);
    }
}
