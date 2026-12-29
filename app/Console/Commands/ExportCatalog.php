<?php

namespace App\Console\Commands;

use App\Services\Catalog\CatalogTransfer;
use Illuminate\Console\Command;

class ExportCatalog extends Command
{
    protected $signature = 'catalog:export {file? : Ruta del zip a crear}';

    protected $description = 'Empaqueta el catálogo maestro (productos, variantes, categorías y fotos) en un zip';

    public function handle(CatalogTransfer $transfer): int
    {
        $file = $this->argument('file') ?: storage_path('app/private/catalogo-' . now()->format('Ymd-His') . '.zip');
        @mkdir(dirname($file), 0755, true);
        $result = $transfer->export($file);

        $this->info("{$result['products']} productos y {$result['photos']} fotos → {$file}");
        foreach ($result['missing'] as $path) {
            $this->warn("No se encontró la foto {$path}");
        }

        return self::SUCCESS;
    }
}
