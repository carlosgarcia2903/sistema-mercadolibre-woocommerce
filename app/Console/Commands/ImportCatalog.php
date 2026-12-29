<?php

namespace App\Console\Commands;

use App\Services\Catalog\CatalogTransfer;
use Illuminate\Console\Command;

class ImportCatalog extends Command
{
    protected $signature = 'catalog:import {file : Zip creado con catalog:export} {--dry-run : Muestra qué cambiaría sin guardar}';

    protected $description = 'Importa un catálogo empaquetado; conserva el stock y el costo que ya existan';

    public function handle(CatalogTransfer $transfer): int
    {
        $report = $transfer->import($this->argument('file'), (bool) $this->option('dry-run'));

        $labels = ['created' => 'Nuevos', 'updated' => 'Actualizados', 'archived' => 'Archivados por unión', 'extra' => 'Solo existen aquí (no se tocan)'];
        foreach ($labels as $key => $label) {
            $this->line("{$label}: " . count($report[$key]));
            if ($key === 'archived' || $key === 'extra' || $this->output->isVerbose()) {
                foreach ($report[$key] as $slug) {
                    $this->line("  - {$slug}");
                }
            }
        }
        foreach ($report['warnings'] as $warning) {
            $this->warn($warning);
        }
        $this->info($this->option('dry-run') ? 'Simulación: no se guardó nada.' : 'Catálogo importado.');

        return self::SUCCESS;
    }
}
