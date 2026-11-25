<?php

namespace App\Console\Commands;

use App\Services\Stock\PricePusher;
use Illuminate\Console\Command;

class PricePush extends Command
{
    protected $signature = 'price:push {--dry-run : Solo cuenta lo pendiente, sin enviar nada} {--limit= : Máximo de publicaciones por pasada} {--force : Envía aunque PRICE_AUTO_PUSH esté en false}';
    protected $description = 'Envía a Mercado Libre y Falabella los cambios de precio pendientes (cada plataforma a su precio)';

    public function handle(PricePusher $pusher): int
    {
        if (!config('price.auto_push') && !$this->option('force') && !$this->option('dry-run')) {
            $this->warn('El envío automático de precios está desactivado (PRICE_AUTO_PUSH=false). Usa Stock → Precios o --force.');

            return self::SUCCESS;
        }

        $r = $pusher->run($this->option('limit') ? (int) $this->option('limit') : null, (bool) $this->option('dry-run'));

        if ($this->option('dry-run')) {
            $this->info("Precios pendientes de enviar: {$r['pending']}");

            return self::SUCCESS;
        }

        $this->info(sprintf(
            'Mercado Libre: %d enviados, %d con error, %d retenidos · Falabella: %d enviados, %d con error, %d retenidos, %d esperando el límite',
            $r['mercadolibre']['pushed'], $r['mercadolibre']['failed'], $r['mercadolibre']['held'],
            $r['falabella']['pushed'], $r['falabella']['failed'], $r['falabella']['held'], $r['falabella']['waiting']
        ));

        return self::SUCCESS;
    }
}
