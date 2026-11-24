<?php

namespace App\Console\Commands;

use App\Services\Channels\FalabellaFeedTracker;
use Illuminate\Console\Command;

class FalabellaPollFeeds extends Command
{
    protected $signature = 'falabella:poll-feeds';
    protected $description = 'Revisa los feeds pendientes de Falabella (ProductCreate, Image, UpdateStock…) y actualiza las publicaciones';

    public function handle(FalabellaFeedTracker $tracker): int
    {
        if (!config('services.falabella.user_id') || !config('services.falabella.api_key')) {
            $this->warn('Falabella no está configurado: no hay nada que revisar.');

            return self::SUCCESS;
        }

        $this->info('Feeds revisados: ' . $tracker->refreshPending());

        return self::SUCCESS;
    }
}
