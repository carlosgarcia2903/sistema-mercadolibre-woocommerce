<?php

namespace Tests\Feature\Falabella;

use App\Services\FalabellaApiException;
use App\Services\FalabellaRateLimitedException;
use App\Services\FalabellaRateLimiter;
use App\Services\FalabellaService;
use Illuminate\Support\Facades\DB;

class FalabellaServiceTest extends FalabellaTestCase
{
    protected function api(): FalabellaService
    {
        return app(FalabellaService::class);
    }

    public function test_post_sends_signed_query_and_raw_xml_body(): void
    {
        $this->fakeFalabella(['ProductCreate' => $this->accepted('ProductCreate', 'feed-123')]);
        $xml = '<?xml version="1.0"?><Request><Product><SellerSku>A&amp;B</SellerSku></Product></Request>';

        $feed = $this->api()->productCreate($xml);

        $this->assertSame('feed-123', $feed);
        $call = $this->callsTo('ProductCreate')[0];
        $this->assertSame('POST', $call['method']);
        $this->assertSame($xml, $call['body']);                                   // body crudo, sin envolver
        $this->assertStringStartsWith('application/x-www-form-urlencoded', $call['headers']['Content-Type'][0]);
        $this->assertSame('SistemaGYC/PHP/1.0', $call['headers']['User-Agent'][0]);
        foreach (['Action', 'Format', 'Timestamp', 'UserID', 'Version', 'Signature'] as $key) {
            $this->assertArrayHasKey($key, $call['query']);
        }
        $this->assertSame('vendedor@gyc.cl', $call['query']['UserID']);
        $this->assertSame('JSON', $call['query']['Format']);
        $this->assertSame('1.0', $call['query']['Version']);
    }

    public function test_the_signature_is_hmac_sha256_of_the_sorted_query_without_the_body(): void
    {
        $this->fakeFalabella(['ProductCreate' => $this->accepted('ProductCreate', 'f')]);

        $this->api()->productCreate('<Request>un body cualquiera</Request>');

        $query = $this->callsTo('ProductCreate')[0]['query'];
        $signature = $query['Signature'];
        unset($query['Signature']);
        ksort($query);
        $expected = hash_hmac('sha256', http_build_query($query, '', '&', PHP_QUERY_RFC3986), 'clave-secreta-de-prueba');

        $this->assertSame($expected, $signature);
    }

    public function test_the_post_content_type_can_be_changed_by_configuration(): void
    {
        config(['services.falabella.post_content_type' => 'text/xml']);
        $this->fakeFalabella(['ProductCreate' => $this->accepted('ProductCreate', 'f')]);

        $this->api()->productCreate('<Request/>');

        $this->assertStringStartsWith('text/xml', $this->callsTo('ProductCreate')[0]['headers']['Content-Type'][0]);
    }

    public function test_an_error_response_becomes_an_exception_with_falabellas_message(): void
    {
        $this->fakeFalabella(['ProductCreate' => [$this->errorResponse('1000', 'The limit of SellerSkus is 500'), 400]]);

        try {
            $this->api()->productCreate('<Request/>');
            $this->fail('Debió lanzar FalabellaApiException');
        } catch (FalabellaApiException $e) {
            $this->assertSame('The limit of SellerSkus is 500', $e->getMessage());
            $this->assertSame('1000', $e->apiCode);
            $this->assertSame(400, $e->httpStatus);
        }
        // Una llamada que falló no cuenta para el límite.
        $this->assertSame(0, DB::table('falabella_api_calls')->count());
    }

    public function test_an_http_error_without_body_still_raises_a_clear_exception(): void
    {
        $this->fakeFalabella(['FeedStatus' => [[], 503]]);

        $this->expectException(FalabellaApiException::class);
        $this->expectExceptionMessage('HTTP 503');
        $this->api()->feedStatus('x');
    }

    public function test_the_feed_id_is_found_in_either_documented_place(): void
    {
        $this->fakeFalabella([
            'UpdateStock' => ['SuccessResponse' => ['Head' => ['RequestId' => ''], 'Body' => ['Feed' => 'feed-stock-9']]],
            'ProductUpdate' => ['SuccessResponse' => ['Head' => [], 'Body' => []]],
        ]);

        $this->assertSame('feed-stock-9', $this->api()->updateStock('<Request/>'));

        $this->expectException(FalabellaApiException::class);
        $this->expectExceptionMessage('no devolvió el ID del feed');
        $this->api()->productUpdate('<Request/>');
    }

    public function test_get_calls_pass_their_parameters(): void
    {
        $this->fakeFalabella(['FeedStatus' => $this->feedStatus('Finished')]);

        $this->api()->feedStatus('abc-123');
        $this->api()->getCategoryAttributes('2757');

        $this->assertSame('abc-123', $this->callsTo('FeedStatus')[0]['query']['FeedID']);
        $this->assertSame('GET', $this->callsTo('FeedStatus')[0]['method']);
        $this->assertSame('2757', $this->callsTo('GetCategoryAttributes')[0]['query']['PrimaryCategory']);
    }

    public function test_each_async_call_is_recorded_and_the_limiter_blocks_when_required(): void
    {
        $this->fakeFalabella(['Image' => $this->accepted('Image', 'f')]);
        DB::table('falabella_api_calls')->insert(array_map(fn ($i) => ['action' => 'ProductCreate', 'called_at' => now()->subMinutes(10)], range(1, 50)));

        $this->api()->image('<Request/>');              // pasaron más de 2 minutos desde la última: OK
        $this->assertSame(51, DB::table('falabella_api_calls')->count());

        try {
            $this->api()->image('<Request/>');           // inmediatamente después: hay que esperar
            $this->fail('Debió frenar por el límite');
        } catch (FalabellaRateLimitedException $e) {
            $this->assertGreaterThan(100, $e->waitSeconds);
            $this->assertStringContainsString('espera', $e->getMessage());
        }
        $this->assertCount(1, $this->callsTo('Image'));  // la segunda ni salió hacia Falabella
    }

    public function test_the_limiter_rules(): void
    {
        $limiter = app(FalabellaRateLimiter::class);
        $insert = fn (int $n, $at) => DB::table('falabella_api_calls')->insert(array_map(fn () => ['action' => 'x', 'called_at' => $at], range(1, $n)));

        $this->assertSame(0, $limiter->waitSeconds());

        $insert(49, now());                                 // bajo las 50 libres: sin espera aunque sean seguidas
        $this->assertSame(0, $limiter->waitSeconds());

        $insert(1, now());                                  // 50: ahora exige 2 min entre llamadas
        $this->assertEqualsWithDelta(120, $limiter->waitSeconds(), 2);
        $this->travel(61)->seconds();
        $this->assertEqualsWithDelta(59, $limiter->waitSeconds(), 2);
        $this->travel(61)->seconds();
        $this->assertSame(0, $limiter->waitSeconds());

        DB::table('falabella_api_calls')->delete();
        $insert(770, now()->subHours(23));                  // tope diario: espera a que la más vieja salga de las 24 h
        $this->assertEqualsWithDelta(3600, $limiter->waitSeconds(), 5);

        DB::table('falabella_api_calls')->delete();
        $insert(800, now()->subHours(25));                  // fuera de la ventana: no cuenta
        $this->assertSame(0, $limiter->waitSeconds());
    }
}
