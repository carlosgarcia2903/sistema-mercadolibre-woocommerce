<?php

namespace App\Services\Channels;

use App\Models\ChannelFeed;
use App\Models\ChannelListing;
use App\Services\FalabellaApiException;
use App\Services\FalabellaRateLimitedException;
use App\Services\FalabellaService;

/**
 * Sigue los feeds de Falabella hasta que terminan y actualiza las publicaciones afectadas.
 *
 * Flujo de un producto nuevo: ProductCreate → (feed Finished sin fallos) → Image → (feed
 * Finished) → publicación `live`. Mientras tanto la publicación pasa por `queued` e `images`.
 * Falabella no indica en FeedStatus a qué SKU corresponde cada error, así que si un feed
 * falla se marcan con error todas sus publicaciones y se informa el detalle.
 */
class FalabellaFeedTracker
{
    const MAX_AGE_DAYS = 30; // Falabella borra los feeds a los 30 días.

    public function __construct(
        protected FalabellaService $api,
        protected FalabellaXmlBuilder $xml,
    ) {
    }

    /**
     * @param  int[]  $listingIds
     * @param  array|null  $next  paso pendiente, p. ej. ['images' => [sku => [urls]]]
     */
    public function track(string $feedId, string $action, array $listingIds, ?array $next = null): ChannelFeed
    {
        return ChannelFeed::create([
            'platform' => 'falabella',
            'feed_id' => $feedId,
            'action' => $action,
            'status' => 'Queued',
            'listing_ids' => $listingIds,
            'next' => $next,
        ]);
    }

    /** Revisa todos los feeds sin terminar. @return int cuántos se revisaron */
    public function refreshPending(): int
    {
        $feeds = ChannelFeed::where('platform', 'falabella')
            ->whereIn('status', ChannelFeed::PENDING_STATUSES)
            ->where('created_at', '>=', now()->subDays(self::MAX_AGE_DAYS))
            ->orderBy('id')
            ->get();

        foreach ($feeds as $feed) {
            $this->refresh($feed);
        }

        // Feeds ya terminados que quedaron con un paso pendiente (p. ej. fotos frenadas por el límite).
        ChannelFeed::where('platform', 'falabella')->where('status', 'Finished')->whereNotNull('next')
            ->get()->each(fn (ChannelFeed $f) => $this->followUp($f));

        return $feeds->count();
    }

    public function refresh(ChannelFeed $feed): ChannelFeed
    {
        try {
            $detail = data_get($this->api->feedStatus($feed->feed_id), 'SuccessResponse.Body.FeedDetail', []);
        } catch (FalabellaApiException $e) {
            // E012 (feed inexistente) no se arregla reintentando.
            if ($e->apiCode === '12') {
                $feed->update(['status' => 'Error', 'checked_at' => now(), 'finished_at' => now(),
                    'errors' => [['code' => '12', 'message' => 'Falabella no conoce este feed.']]]);
                $this->applyResult($feed);
            }

            return $feed;
        }

        $status = (string) ($detail['Status'] ?? $feed->status);
        $finished = in_array($status, ['Finished', 'Error', 'Canceled'], true);

        $feed->update([
            'status' => $status,
            'total_records' => (int) ($detail['TotalRecords'] ?? 0),
            'processed_records' => (int) ($detail['ProcessedRecords'] ?? 0),
            'failed_records' => (int) ($detail['FailedRecords'] ?? 0),
            'errors' => $this->errors($detail['FeedErrors'] ?? null) ?: null,
            'checked_at' => now(),
            'finished_at' => $finished ? ($feed->finished_at ?? now()) : null,
        ]);

        if ($finished) {
            $this->applyResult($feed);
            $this->followUp($feed);
        }

        return $feed;
    }

    protected function applyResult(ChannelFeed $feed): void
    {
        $listings = ChannelListing::whereIn('id', (array) $feed->listing_ids)->get();
        $failed = $feed->status !== 'Finished' || $feed->failed_records > 0;
        $message = $failed ? $this->failureMessage($feed) : null;

        foreach ($listings as $listing) {
            if ($failed) {
                // Un fallo al crear o subir fotos deja la publicación en error; un fallo de stock o precio
                // no la «despublica»: sigue viva y solo se anota el problema.
                $publishing = in_array($feed->action, ['ProductCreate', 'Image'], true);
                $listing->update($publishing
                    ? ['status' => 'error', 'last_error' => $message]
                    // synced_stock null: el control de stock lo vuelve a enviar en la pasada siguiente.
                    : ['last_error' => $message] + match ($feed->action) {
                        'UpdateStock' => ['synced_stock' => null],
                        'ProductUpdate' => ['synced_price' => null],
                        default => [],
                    });
                continue;
            }

            match ($feed->action) {
                // Producto creado: faltan las fotos (si aún hay un paso pendiente) o ya está listo.
                'ProductCreate' => $listing->update(['status' => $feed->next ? 'images' : 'live', 'last_error' => null, 'published_at' => $listing->published_at ?? now()]),
                'Image' => $listing->update(['status' => 'live', 'last_error' => null, 'published_at' => $listing->published_at ?? now()]),
                default => $listing->update(['last_error' => null]),
            };
        }
    }

    /** Envía el paso pendiente de un feed terminado sin fallos (hoy: las fotos tras crear el producto). */
    protected function followUp(ChannelFeed $feed): void
    {
        $images = $feed->next['images'] ?? null;
        if (!$images || $feed->status !== 'Finished' || $feed->failed_records > 0) {
            return;
        }

        try {
            $imageFeedId = $this->api->image($this->xml->images($images));
        } catch (FalabellaRateLimitedException) {
            return; // queda pendiente; la próxima pasada lo reintenta
        } catch (FalabellaApiException $e) {
            ChannelListing::whereIn('id', (array) $feed->listing_ids)
                ->update(['status' => 'error', 'last_error' => 'No se pudieron enviar las fotos: ' . $e->getMessage()]);
            $feed->update(['next' => null]);

            return;
        }

        $this->track($imageFeedId, 'Image', (array) $feed->listing_ids);
        $feed->update(['next' => null]);
    }

    protected function failureMessage(ChannelFeed $feed): string
    {
        $details = collect($feed->errors ?? [])->map(fn ($e) => trim(($e['message'] ?? '') . (isset($e['code']) && $e['code'] !== '' ? " (código {$e['code']})" : '')))->filter()->implode(' · ');
        $head = $feed->status === 'Finished'
            ? "Falabella rechazó {$feed->failed_records} de {$feed->total_records} registro(s) de «{$feed->action}»"
            : "El feed de «{$feed->action}» terminó en estado {$feed->status}";

        return $head . ($details !== '' ? ': ' . $details : '. Revisa el detalle en Seller Center → Cargas.');
    }

    /** @return array<int, array{code: string, message: string}> */
    protected function errors(mixed $raw): array
    {
        $errors = is_array($raw) ? ($raw['Error'] ?? $raw) : [];
        if ($errors !== [] && !array_is_list($errors)) {
            $errors = [$errors];
        }

        return collect($errors)
            ->filter(fn ($e) => is_array($e) && ($e['Message'] ?? '') !== '')
            ->map(fn ($e) => ['code' => (string) ($e['Code'] ?? ''), 'message' => (string) $e['Message']])
            ->values()
            ->all();
    }
}
