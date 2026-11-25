<?php

namespace App\Console\Commands;

use App\Services\Catalog\WooCommerceImporter;
use Illuminate\Console\Command;

class ImportWooCommerceCatalog extends Command
{
    protected $signature = 'catalog:import-woocommerce
        {--dry-run : Muestra qué se importaría sin guardar ni descargar nada}
        {--only= : Importar solo el producto con este ID de WooCommerce}
        {--limit= : Importar solo los primeros N productos}
        {--no-images : No descargar fotos}
        {--activate : Dejar «activos» los publicados en WooCommerce (por defecto entran como borrador); con --update pasa a activo los que sigan en borrador}
        {--update : Refrescar contenido de los ya importados (nunca precio, stock, costo ni slug)}';

    protected $description = 'Importa los productos de WooCommerce (solo lectura) al catálogo maestro que alimenta la API del sitio nuevo';

    public function handle(WooCommerceImporter $importer): int
    {
        if (!config('services.woocommerce.url') || !config('services.woocommerce.key')) {
            $this->error('Faltan WOOCOMMERCE_URL / WOOCOMMERCE_KEY en el .env.');

            return self::FAILURE;
        }

        $dry = (bool) $this->option('dry-run');
        $this->info($dry ? 'Simulación: no se guardará nada.' : 'Importando desde WooCommerce…');

        $r = $importer->run([
            'dry_run' => $dry,
            'only' => $this->option('only') ? (int) $this->option('only') : null,
            'limit' => $this->option('limit') ? (int) $this->option('limit') : null,
            'images' => !$this->option('no-images'),
            'activate' => (bool) $this->option('activate'),
            'update' => (bool) $this->option('update'),
        ], fn (string $line) => $this->line($line));

        $this->newLine();
        $this->info("Encontrados: {$r['found']} · nuevos: {$r['created']} · actualizados: {$r['updated']} · ya existentes: {$r['skipped']}");
        $this->info("Variantes: {$r['variants']} · fotos guardadas: {$r['images']}");

        foreach ($r['warnings'] as $w) {
            $this->warn("Aviso — {$w}");
        }
        foreach ($r['image_failures'] as $f) {
            $this->warn("Foto no importada — {$f['product']}: {$f['reason']} ({$f['url']})");
        }

        if (!$dry) {
            $this->line('Todo entra con stock 0 (WooCommerce no guarda cantidades): cárgalo en /stock.');
        }

        return self::SUCCESS;
    }
}
