<?php

namespace App\Jobs;

use App\Models\ListingDraft;
use App\Services\Publisher\DraftPublisher;
use App\Services\Publisher\PublisherException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class PublishDraft implements ShouldQueue
{
    use Queueable;

    // Sin reintentos automáticos: si el ítem se creó pero la respuesta se perdió, reintentar
    // duplicaría la publicación. El usuario reintenta a mano (es idempotente por variante).
    public int $tries = 1;
    public int $timeout = 900;

    public function __construct(public int $draftId, public string $platform)
    {
    }

    public function handle(DraftPublisher $publisher): void
    {
        $draft = ListingDraft::find($this->draftId);
        if (!$draft) {
            return;
        }

        $draft->setPublishState($this->platform, 'running');

        try {
            $r = $publisher->publish($draft, $this->platform);
        } catch (PublisherException $e) {
            $draft->setPublishState($this->platform, 'failed', $e->getMessage());
            return;
        } catch (Throwable $e) {
            report($e);
            $draft->setPublishState($this->platform, 'failed', 'Ocurrió un error inesperado al publicar. Revisa qué quedó publicado y reintenta: lo ya publicado no se repite.');
            return;
        }

        if ($r['failed'] > 0) {
            $draft->setPublishState($this->platform, 'failed',
                "Se publicaron {$r['published']} ítem(s) y {$r['failed']} fallaron:\n- " . implode("\n- ", $r['errors']));
            return;
        }

        if (!empty($r['summary'])) {
            $draft->setPublishState($this->platform, 'done', $r['summary']);
            return;
        }

        $draft->setPublishState($this->platform, 'done',
            $r['published'] . ' ítem(s) publicado(s)' . ($r['already'] ? " ({$r['already']} ya estaban publicados)" : '') . '.');
    }

    public function failed(Throwable $e): void
    {
        ListingDraft::find($this->draftId)?->setPublishState($this->platform, 'failed', 'La publicación se interrumpió. Reintenta: lo ya publicado no se repite.');
    }
}
