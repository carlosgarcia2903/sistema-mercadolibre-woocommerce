<?php

namespace Tests\Feature\Falabella;

use App\Models\ChannelFeed;
use App\Services\Channels\FalabellaFeedTracker;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;

class FalabellaFeedTrackerTest extends FalabellaTestCase
{
    protected function tracker(): FalabellaFeedTracker
    {
        return app(FalabellaFeedTracker::class);
    }

    /** FeedStatus que responde según el FeedID pedido. */
    protected function statusFor(array $byFeed): callable
    {
        return function (Request $r) use ($byFeed) {
            parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);

            return $byFeed[$q['FeedID']] ?? $this->errorResponse('12', 'Invalid Feed ID');
        };
    }

    protected function createFeed(string $feedId = 'feed-1', string $action = 'ProductCreate', array $listingIds = [], ?array $next = ['images' => ['SKU-1' => ['https://sistema.gycconfecciones.cl/a.jpg']]]): ChannelFeed
    {
        return $this->tracker()->track($feedId, $action, $listingIds, $next);
    }

    public function test_a_new_product_goes_through_creation_then_photos_then_live(): void
    {
        $listing = $this->listing('SKU-1', 'queued');
        $this->fakeFalabella([
            'FeedStatus' => $this->statusFor(['feed-1' => $this->feedStatus('Finished'), 'img-1' => $this->feedStatus('Finished')]),
            'Image' => $this->accepted('Image', 'img-1'),
        ]);
        $feed = $this->createFeed('feed-1', 'ProductCreate', [$listing->id]);

        // 1.ª pasada: el producto se creó; se envían las fotos.
        $this->assertSame(1, $this->tracker()->refreshPending());

        $this->assertSame('Finished', $feed->fresh()->status);
        $this->assertNull($feed->fresh()->next);
        $this->assertSame('images', $listing->fresh()->status);
        $image = ChannelFeed::where('feed_id', 'img-1')->first();
        $this->assertSame('Image', $image->action);
        $this->assertSame([$listing->id], $image->listing_ids);
        $this->assertStringContainsString('<SellerSku>SKU-1</SellerSku>', $this->callsTo('Image')[0]['body']);
        $this->assertStringContainsString('https://sistema.gycconfecciones.cl/a.jpg', $this->callsTo('Image')[0]['body']);

        // 2.ª pasada: terminaron las fotos; la publicación queda viva.
        $this->tracker()->refreshPending();
        $this->assertSame('live', $listing->fresh()->status);
        $this->assertNotNull($listing->fresh()->published_at);
        $this->assertNull($listing->fresh()->last_error);

        // 3.ª pasada: no queda nada pendiente.
        $this->assertSame(0, $this->tracker()->refreshPending());
        $this->assertCount(1, $this->callsTo('Image'));
    }

    public function test_a_feed_with_rejected_records_marks_the_listings_with_the_errors(): void
    {
        $listing = $this->listing('SKU-1', 'queued');
        $this->fakeFalabella(['FeedStatus' => $this->feedStatus('Finished', total: 1, failed: 1, errors: [['Code' => '1000', 'Message' => 'Falta el atributo Color']]), 'Image' => $this->accepted('Image', 'x')]);
        $this->createFeed('feed-1', 'ProductCreate', [$listing->id]);

        $this->tracker()->refreshPending();

        $listing->refresh();
        $this->assertSame('error', $listing->status);
        $this->assertStringContainsString('rechazó 1 de 1 registro(s)', $listing->last_error);
        $this->assertStringContainsString('Falta el atributo Color (código 1000)', $listing->last_error);
        $this->assertCount(0, $this->callsTo('Image'), 'Con fallos no se envían las fotos');
        $this->assertSame([['code' => '1000', 'message' => 'Falta el atributo Color']], ChannelFeed::first()->errors);
    }

    public function test_a_single_error_object_is_handled_like_a_list(): void
    {
        $listing = $this->listing('SKU-1', 'queued');
        $body = $this->feedStatus('Finished', failed: 1);
        $body['SuccessResponse']['Body']['FeedDetail']['FeedErrors'] = ['Error' => ['Code' => '5', 'Message' => 'Marca inválida']];
        $this->fakeFalabella(['FeedStatus' => $body]);
        $this->createFeed('feed-1', 'ProductCreate', [$listing->id], null);

        $this->tracker()->refreshPending();

        $this->assertStringContainsString('Marca inválida (código 5)', $listing->fresh()->last_error);
    }

    public function test_error_and_canceled_feeds_mark_the_listings_as_error(): void
    {
        $a = $this->listing('A', 'queued');
        $b = $this->listing('B', 'queued');
        $this->fakeFalabella(['FeedStatus' => $this->statusFor(['fa' => $this->feedStatus('Error'), 'fb' => $this->feedStatus('Canceled')])]);
        $this->createFeed('fa', 'ProductCreate', [$a->id], null);
        $this->createFeed('fb', 'ProductCreate', [$b->id], null);

        $this->tracker()->refreshPending();

        $this->assertSame(['error', 'error'], [$a->fresh()->status, $b->fresh()->status]);
        $this->assertStringContainsString('estado Error', $a->fresh()->last_error);
        $this->assertStringContainsString('estado Canceled', $b->fresh()->last_error);
    }

    public function test_a_feed_still_processing_changes_nothing_and_is_checked_again(): void
    {
        $listing = $this->listing('SKU-1', 'queued');
        $this->fakeFalabella(['FeedStatus' => [$this->feedStatus('Queued'), $this->feedStatus('Processing'), $this->feedStatus('Finished')], 'Image' => $this->accepted('Image', 'img')]);
        $feed = $this->createFeed('feed-1', 'ProductCreate', [$listing->id]);

        $this->tracker()->refreshPending();
        $this->assertSame('Queued', $feed->fresh()->status);
        $this->tracker()->refreshPending();
        $this->assertSame('Processing', $feed->fresh()->status);
        $this->assertSame('queued', $listing->fresh()->status);
        $this->assertCount(0, $this->callsTo('Image'));

        $this->tracker()->refreshPending();
        $this->assertSame('images', $listing->fresh()->status);
    }

    public function test_a_rate_limited_photo_step_stays_pending_and_is_retried_later(): void
    {
        $listing = $this->listing('SKU-1', 'queued');
        $this->fakeFalabella(['FeedStatus' => $this->feedStatus('Finished'), 'Image' => $this->accepted('Image', 'img-1')]);
        DB::table('falabella_api_calls')->insert(array_map(fn () => ['action' => 'x', 'called_at' => now()], range(1, 50)));
        $feed = $this->createFeed('feed-1', 'ProductCreate', [$listing->id]);

        $this->tracker()->refreshPending();

        $this->assertSame('images', $listing->fresh()->status);
        $this->assertNotNull($feed->fresh()->next, 'El paso de fotos queda pendiente');
        $this->assertCount(0, $this->callsTo('Image'));

        $this->travel(3)->minutes();
        $this->tracker()->refreshPending();

        $this->assertNull($feed->fresh()->next);
        $this->assertCount(1, $this->callsTo('Image'));
        $this->assertSame(1, ChannelFeed::where('action', 'Image')->count());
    }

    public function test_a_failed_photo_submission_marks_the_listing(): void
    {
        $listing = $this->listing('SKU-1', 'queued');
        $this->fakeFalabella(['FeedStatus' => $this->feedStatus('Finished'), 'Image' => [$this->errorResponse('1000', 'Image URL not reachable'), 400]]);
        $feed = $this->createFeed('feed-1', 'ProductCreate', [$listing->id]);

        $this->tracker()->refreshPending();

        $this->assertSame('error', $listing->fresh()->status);
        $this->assertStringContainsString('No se pudieron enviar las fotos: Image URL not reachable', $listing->fresh()->last_error);
        $this->assertNull($feed->fresh()->next);
    }

    public function test_photo_feed_failures_mark_the_listing_as_error(): void
    {
        $listing = $this->listing('SKU-1', 'images');
        $this->fakeFalabella(['FeedStatus' => $this->feedStatus('Finished', failed: 1, errors: [['Code' => '7', 'Message' => 'Imagen demasiado chica']])]);
        $this->createFeed('img-1', 'Image', [$listing->id], null);

        $this->tracker()->refreshPending();

        $this->assertSame('error', $listing->fresh()->status);
        $this->assertStringContainsString('Imagen demasiado chica', $listing->fresh()->last_error);
    }

    public function test_a_failed_stock_update_does_not_unpublish_a_live_listing(): void
    {
        $listing = $this->listing('SKU-1', 'live');
        $listing->update(['last_error' => null]);
        $this->fakeFalabella(['FeedStatus' => $this->feedStatus('Finished', failed: 1, errors: [['Code' => '9', 'Message' => 'SKU inexistente']])]);
        $this->createFeed('stock-1', 'UpdateStock', [$listing->id], null);

        $this->tracker()->refreshPending();

        $this->assertSame('live', $listing->fresh()->status);
        $this->assertStringContainsString('SKU inexistente', $listing->fresh()->last_error);

        // Un feed posterior que sale bien limpia el aviso.
        $this->fakeFalabella(['FeedStatus' => $this->feedStatus('Finished')]);
        $this->createFeed('stock-2', 'UpdateStock', [$listing->id], null);
        $this->tracker()->refreshPending();
        $this->assertNull($listing->fresh()->last_error);
        $this->assertSame('live', $listing->fresh()->status);
    }

    public function test_an_unknown_feed_is_closed_with_an_error(): void
    {
        $listing = $this->listing('SKU-1', 'queued');
        $this->fakeFalabella(['FeedStatus' => [$this->errorResponse('12', 'Invalid Feed ID'), 400]]);
        $feed = $this->createFeed('fantasma', 'ProductCreate', [$listing->id], null);

        $this->tracker()->refreshPending();

        $this->assertSame('Error', $feed->fresh()->status);
        $this->assertSame('error', $listing->fresh()->status);
        $this->assertSame(0, $this->tracker()->refreshPending());   // no se vuelve a consultar
    }

    public function test_other_api_errors_leave_the_feed_pending_for_the_next_round(): void
    {
        $listing = $this->listing('SKU-1', 'queued');
        $this->fakeFalabella(['FeedStatus' => [[], 503]]);
        $feed = $this->createFeed('feed-1', 'ProductCreate', [$listing->id], null);

        $this->tracker()->refreshPending();

        $this->assertSame('Queued', $feed->fresh()->status);
        $this->assertSame('queued', $listing->fresh()->status);
    }

    public function test_only_recent_unfinished_feeds_are_polled(): void
    {
        $this->fakeFalabella(['FeedStatus' => $this->feedStatus('Finished')]);
        $old = $this->createFeed('viejo', 'ProductCreate', [], null);
        $old->forceFill(['created_at' => now()->subDays(31)])->save();
        $done = $this->createFeed('terminado', 'ProductCreate', [], null);
        $done->update(['status' => 'Finished']);
        $this->createFeed('reciente', 'ProductCreate', [], null);

        $this->assertSame(1, $this->tracker()->refreshPending());
        $this->assertCount(1, $this->callsTo('FeedStatus'));
    }

    public function test_the_poll_command_reports_and_skips_when_falabella_is_not_configured(): void
    {
        $this->fakeFalabella(['FeedStatus' => $this->feedStatus('Processing')]);
        $this->createFeed('feed-1', 'ProductCreate', [], null);

        $this->artisan('falabella:poll-feeds')->expectsOutputToContain('Feeds revisados: 1')->assertSuccessful();

        config(['services.falabella.api_key' => '']);
        $this->artisan('falabella:poll-feeds')->expectsOutputToContain('no está configurado')->assertSuccessful();
    }

    public function test_the_command_is_scheduled_every_five_minutes(): void
    {
        $event = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())
            ->first(fn ($e) => str_contains($e->command, 'falabella:poll-feeds'));

        $this->assertNotNull($event);
        $this->assertSame('*/5 * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
    }
}
