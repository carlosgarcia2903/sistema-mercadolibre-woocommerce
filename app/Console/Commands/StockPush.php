<?php

namespace App\Console\Commands;

use App\Services\Stock\StockPusher;
use Illuminate\Console\Command;

class StockPush extends Command
{
    protected $signature = 'stock:push {--dry-run : Solo cuenta lo pendiente, sin enviar nada} {--limit= : Máximo de publicaciones por pasada}';
    protected $description = 'Empuja el stock del catálogo maestro a Mercado Libre y Falabella (solo lo que cambió)';

    public function handle(StockPusher $pusher): int
    {
        $r = $pusher->run($this->option('limit') ? (int) $this->option('limit') : null, (bool) $this->option('dry-run'));

        if ($this->option('dry-run')) {
            $this->info("Pendientes de enviar: {$r['pending']}");

            return self::SUCCESS;
        }

        $this->info(sprintf(
            'Mercado Libre: %d enviadas, %d con error · Falabella: %d enviadas, %d con error, %d esperando el límite',
            $r['mercadolibre']['pushed'], $r['mercadolibre']['failed'], $r['falabella']['pushed'], $r['falabella']['failed'], $r['falabella']['waiting']
        ));

        return self::SUCCESS;
    }
}
