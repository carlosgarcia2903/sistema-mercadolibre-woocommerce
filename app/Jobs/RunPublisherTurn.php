<?php

namespace App\Jobs;

use App\Models\PublisherConversation;
use App\Services\Publisher\ApiErrorMapper;
use App\Services\Publisher\PublisherAgent;
use App\Services\Publisher\PublisherException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class RunPublisherTurn implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;
    public int $timeout = 900;

    public function __construct(public int $conversationId)
    {
    }

    public function backoff(): array
    {
        return [30, 120];
    }

    public function handle(PublisherAgent $agent): void
    {
        $conversation = PublisherConversation::find($this->conversationId);
        if (!$conversation) {
            return;
        }

        $conversation->update(['state' => 'running', 'error' => null]);

        try {
            $agent->run($conversation);
            $conversation->update(['state' => 'idle']);
        } catch (PublisherException $e) {
            // Falla esperable (tope de gasto, sin clave, vueltas de más…): no se reintenta.
            $conversation->update(['state' => 'error', 'error' => $e->getMessage()]);
        } catch (Throwable $e) {
            $mapped = ApiErrorMapper::map($e);

            if ($mapped['transient'] && $this->attempts() < $this->tries) {
                throw $e;
            }

            report($e);
            $conversation->update(['state' => 'error', 'error' => $mapped['message']]);
        }
    }

    /** Último intento agotado con un error transitorio. */
    public function failed(Throwable $e): void
    {
        PublisherConversation::whereKey($this->conversationId)->update([
            'state' => 'error',
            'error' => ApiErrorMapper::map($e)['message'],
        ]);
    }
}
