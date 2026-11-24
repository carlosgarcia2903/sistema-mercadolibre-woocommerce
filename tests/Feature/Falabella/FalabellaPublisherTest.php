<?php

namespace Tests\Feature\Falabella;

use App\Models\ChannelFeed;
use App\Services\Channels\FalabellaPublisher;
use App\Services\FalabellaRateLimitedException;
use Illuminate\Support\Facades\DB;

class FalabellaPublisherTest extends FalabellaTestCase
{
    protected function publisher(): FalabellaPublisher
    {
        return app(FalabellaPublisher::class);
    }

    protected function messages(array $payload): string
    {
        return implode(' | ', $this->publisher()->validate($payload)->messages());
    }

    public function test_a_complete_payload_validates(): void
    {
        $this->fakeFalabella();

        $result = $this->publisher()->validate($this->payload());

        $this->assertSame([], $result->errors, implode(' | ', $result->messages()));
        $this->assertTrue($result->ok);
    }

    public function test_the_catalog_helpers_delegate_to_falabella_data(): void
    {
        $this->fakeFalabella();

        $this->assertSame('2757', $this->publisher()->suggestCategories('lacteos congelados')[0]['id']);
        $this->assertContains('RegistroSanitario', array_column($this->publisher()->attributes('2757'), 'id'));

        $rules = $this->publisher()->categoryRules('2757');
        $this->assertSame('2757', $rules['id']);
        $this->assertSame(8, $rules['max_pictures']);
        $this->assertContains('Nuevo', $rules['conditions']);
        $this->assertFalse($rules['supports_variations']);
        $this->assertSame(25000, $rules['max_description_length']);

        $this->expectException(\InvalidArgumentException::class);
        $this->publisher()->categoryRules('999999');
    }

    public function test_category_must_exist_and_be_a_leaf(): void
    {
        $this->fakeFalabella();
        $root = $this->fixture('category_tree')['SuccessResponse']['Body']['Categories']['Category'][0]['CategoryId'];

        $this->assertStringContainsString('último nivel', $this->messages($this->payload([$this->product(['category_id' => '999999'])])));
        $this->assertStringContainsString('último nivel', $this->messages($this->payload([$this->product(['category_id' => (string) $root])])));
    }

    public function test_the_brand_must_exist_in_falabella(): void
    {
        $this->fakeFalabella();

        $msg = $this->messages($this->payload([$this->product(['brand' => 'GYC'])]));

        $this->assertStringContainsString('la marca «GYC» no existe en Falabella', $msg);
        $this->assertStringContainsString('GENERICO', $msg);
        $this->assertStringContainsString('falta la marca', $this->messages($this->payload([$this->product(['brand' => ''])])));
        $this->assertSame([], $this->publisher()->validate($this->payload([$this->product(['brand' => 'genérico'])]))->errors);
    }

    public function test_mandatory_category_attributes_and_allowed_values_are_checked(): void
    {
        $this->fakeFalabella();

        $missing = $this->product();
        unset($missing['attributes']['RegistroSanitario']);
        $this->assertStringContainsString('RegistroSanitario', $this->messages($this->payload([$missing])));

        $noVariation = $this->product(['variation_attributes' => []]);
        $noVariation['variation_attributes'] = [];
        $this->assertStringContainsString('Variation', $this->messages($this->payload([$noVariation])));

        $bad = $this->product(['attributes' => ['UnidadDeMedida' => 'Parsecs']]);
        $this->assertStringContainsString('«Parsecs» no es un valor permitido', $this->messages($this->payload([$bad])));

        $unknown = $this->product(['attributes' => ['INVENTADO' => 'x']]);
        $this->assertStringContainsString('«INVENTADO» no existe en la categoría', $this->messages($this->payload([$unknown])));

        $this->assertStringContainsString('la condición debe ser una de', $this->messages($this->payload([$this->product(['condition' => 'Usado raro'])])));
    }

    public function test_basic_product_data_is_required(): void
    {
        $this->fakeFalabella();

        $this->assertStringContainsString('descripción debe tener entre 6 y 25.000', $this->messages($this->payload([$this->product(['description' => 'hola'])])));
        $this->assertStringContainsString('falta el peso del paquete', $this->messages($this->payload([$this->product(['package' => ['weight' => 0]])])));
        $this->assertStringContainsString('falta el alto del paquete', $this->messages($this->payload([$this->product(['package' => ['height' => 0]])])));
        $this->assertStringContainsString('falta el precio', $this->messages($this->payload([$this->product(['price' => 0])])));
        $this->assertStringContainsString('falta el stock', $this->messages($this->payload([$this->product(['stock' => -1])])));
        $this->assertStringContainsString('entre 8 y 14 dígitos', $this->messages($this->payload([$this->product(['ean' => 'abc'])])));
        $this->assertStringContainsString('falta el nombre', $this->messages($this->payload([$this->product(['name' => '  '])])));
        $this->assertStringContainsString('falta el SKU', $this->messages($this->payload([$this->product(['seller_sku' => ''])], ['' => ['https://x.cl/a.jpg']])));
        $this->assertStringContainsString('No hay productos', $this->messages(['products' => []]));
    }

    public function test_skus_must_be_unique(): void
    {
        $this->fakeFalabella();

        $msg = $this->messages($this->payload([$this->product(), $this->product()]));

        $this->assertStringContainsString('el SKU está repetido', $msg);
    }

    public function test_photos_are_required_public_https_and_at_most_eight(): void
    {
        $this->fakeFalabella();
        $sku = 'GYC-1-1';
        $with = fn (array $urls) => $this->payload(null, [$sku => $urls]);

        $this->assertStringContainsString('necesita al menos una foto', $this->messages($with([])));
        $this->assertStringContainsString('hasta 8 fotos', $this->messages($with(array_fill(0, 9, 'https://sistema.gycconfecciones.cl/a.jpg'))));
        foreach (['http://sistema.gycconfecciones.cl/a.jpg', 'https://localhost/a.jpg', 'https://sistemagyc.test/a.jpg', 'https://127.0.0.1/a.jpg', 'ftp://x.cl/a.jpg'] as $url) {
            $this->assertStringContainsString('no es una dirección pública', $this->messages($with([$url])), $url);
        }
        $this->assertSame([], $this->publisher()->validate($with(array_fill(0, 8, 'https://sistema.gycconfecciones.cl/a.jpg')))->errors);
    }

    public function test_variations_are_rejected_in_categories_that_do_not_support_them(): void
    {
        $this->fakeFalabella();
        $a = $this->product(['seller_sku' => 'A', 'parent_sku' => 'P']);
        $b = $this->product(['seller_sku' => 'B', 'parent_sku' => 'P']);

        $this->assertStringContainsString('no admite variaciones', $this->messages($this->payload([$a, $b])));
        // Productos sueltos (cada uno su propio padre) sí pasan.
        $this->assertSame([], $this->publisher()->validate($this->payload([$this->product(['seller_sku' => 'A']), $this->product(['seller_sku' => 'B'])]))->errors);
    }

    public function test_publish_sends_product_create_and_tracks_the_feed(): void
    {
        $this->fakeFalabella(['ProductCreate' => $this->accepted('ProductCreate', 'feed-777')]);
        $listing = $this->listing('GYC-1-1');

        $result = $this->publisher()->publish($this->payload(null, null, [$listing->id]));

        $this->assertTrue($result->ok);
        $this->assertSame('feed-777', $result->externalId);
        $this->assertSame('queued', $result->status);

        $call = $this->callsTo('ProductCreate')[0];
        $this->assertSame('POST', $call['method']);
        $this->assertStringContainsString('<SellerSku>GYC-1-1</SellerSku>', $call['body']);
        $this->assertStringContainsString('<PrimaryCategory>2757</PrimaryCategory>', $call['body']);
        $this->assertStringContainsString('<Variation>Única</Variation>', $call['body']);

        $feed = ChannelFeed::first();
        $this->assertSame('feed-777', $feed->feed_id);
        $this->assertSame('ProductCreate', $feed->action);
        $this->assertSame('Queued', $feed->status);
        $this->assertSame([$listing->id], $feed->listing_ids);
        $this->assertSame(['GYC-1-1' => ['https://sistema.gycconfecciones.cl/storage/catalog/1/a.jpg']], $feed->next['images']);
        $this->assertSame(1, DB::table('falabella_api_calls')->count());
    }

    public function test_an_invalid_payload_never_reaches_falabella(): void
    {
        $this->fakeFalabella(['ProductCreate' => $this->accepted('ProductCreate', 'x')]);

        $result = $this->publisher()->publish($this->payload([$this->product(['brand' => 'GYC'])]));

        $this->assertFalse($result->ok);
        $this->assertCount(0, $this->callsTo('ProductCreate'));
        $this->assertSame(0, ChannelFeed::count());
    }

    public function test_an_api_error_is_returned_as_a_result_and_nothing_is_tracked(): void
    {
        $this->fakeFalabella(['ProductCreate' => [$this->errorResponse('1000', 'Product could not be saved'), 400]]);

        $result = $this->publisher()->publish($this->payload());

        $this->assertFalse($result->ok);
        $this->assertStringContainsString('Product could not be saved', $result->messages()[0]);
        $this->assertSame(0, ChannelFeed::count());
    }

    public function test_the_rate_limit_propagates_so_the_caller_can_retry_later(): void
    {
        $this->fakeFalabella(['ProductCreate' => $this->accepted('ProductCreate', 'x')]);
        DB::table('falabella_api_calls')->insert(array_map(fn () => ['action' => 'x', 'called_at' => now()], range(1, 50)));

        try {
            $this->publisher()->publish($this->payload());
            $this->fail('Debió lanzar FalabellaRateLimitedException');
        } catch (FalabellaRateLimitedException $e) {
            $this->assertGreaterThan(0, $e->waitSeconds);
        }

        $this->assertCount(0, $this->callsTo('ProductCreate'));
        $this->assertSame(0, ChannelFeed::count());
    }

    public function test_stock_and_price_updates_go_through_their_own_feeds(): void
    {
        $this->fakeFalabella([
            'UpdateStock' => $this->accepted('UpdateStock', 'feed-stock'),
            'ProductUpdate' => $this->accepted('ProductUpdate', 'feed-price'),
        ]);
        $listing = $this->listing('SKU-1', 'live');

        $stock = $this->publisher()->updateStock($listing, 7);
        $price = $this->publisher()->updatePrice($listing, 12990);

        $this->assertTrue($stock->ok && $price->ok);
        $this->assertStringContainsString('<SellerSku>SKU-1</SellerSku>', $this->callsTo('UpdateStock')[0]['body']);
        $this->assertStringContainsString('<Quantity>7</Quantity>', $this->callsTo('UpdateStock')[0]['body']);
        $this->assertStringContainsString('<Price>12990</Price>', $this->callsTo('ProductUpdate')[0]['body']);
        $this->assertStringNotContainsString('<Name>', $this->callsTo('ProductUpdate')[0]['body']);
        $this->assertSame(['UpdateStock', 'ProductUpdate'], ChannelFeed::orderBy('id')->pluck('action')->all());
        $this->assertSame([[$listing->id], [$listing->id]], ChannelFeed::orderBy('id')->pluck('listing_ids')->all());
    }

    public function test_stock_can_be_updated_in_one_batch_feed(): void
    {
        $this->fakeFalabella(['UpdateStock' => $this->accepted('UpdateStock', 'feed-batch')]);

        $result = $this->publisher()->updateStockBatch(['A' => 1, 'B' => 2, 'C' => 3], [1, 2, 3]);

        $this->assertTrue($result->ok);
        $this->assertCount(1, $this->callsTo('UpdateStock'));
        $this->assertSame(3, substr_count($this->callsTo('UpdateStock')[0]['body'], '<Stock>'));
        $this->assertSame(1, ChannelFeed::count());
    }

    public function test_updates_need_a_sku_and_report_api_errors(): void
    {
        $this->fakeFalabella(['UpdateStock' => [$this->errorResponse('1000', 'The limit of SellerSkus is 500'), 400]]);

        $failed = $this->publisher()->updateStock($this->listing('SKU-1'), 1);
        $this->assertFalse($failed->ok);
        $this->assertStringContainsString('limit of SellerSkus', $failed->messages()[0]);

        $listing = $this->listing('X');
        $listing->update(['external_id' => null]);
        $this->expectException(\InvalidArgumentException::class);
        $this->publisher()->updatePrice($listing, 1000);
    }

    public function test_status_shows_the_latest_feed_of_the_listing(): void
    {
        $this->fakeFalabella();
        $listing = $this->listing('SKU-1', 'images');
        ChannelFeed::create(['platform' => 'falabella', 'feed_id' => 'f-old', 'action' => 'ProductCreate', 'status' => 'Finished', 'listing_ids' => [$listing->id]]);
        ChannelFeed::create(['platform' => 'falabella', 'feed_id' => 'f-new', 'action' => 'Image', 'status' => 'Processing', 'listing_ids' => [$listing->id]]);
        ChannelFeed::create(['platform' => 'falabella', 'feed_id' => 'f-other', 'action' => 'Image', 'status' => 'Queued', 'listing_ids' => [999]]);

        $status = $this->publisher()->status($listing);

        $this->assertSame('images', $status['status']);
        $this->assertSame('f-new', $status['feed']['id']);
        $this->assertSame('Processing', $status['feed']['status']);
        $this->assertNull($this->publisher()->status($this->listing('SKU-2'))['feed']);
    }
}
