<?php

namespace App\Console\Commands;

use App\Models\ShippingMethod;
use App\Models\SiteSetting;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Carga el contenido inicial del sitio (menús, home y envíos) guardado en database/data.
 * Solo completa lo que falta: lo ya editado en el panel no se pisa, salvo con --force.
 */
class SiteDefaults extends Command
{
    protected $signature = 'site:defaults {--force : Reemplaza lo que ya exista} {--dry-run : Muestra qué haría sin guardar}';

    protected $description = 'Carga los menús, el home y los envíos por defecto del sitio';

    public function handle(): int
    {
        $data = json_decode(file_get_contents(database_path('data/site-defaults.json')), true, 512, JSON_THROW_ON_ERROR);
        $dry = (bool) $this->option('dry-run');
        $force = (bool) $this->option('force');

        foreach (glob(database_path('data/site/*.jpg')) as $file) {
            $path = 'site/' . basename($file);
            if (!$dry && !Storage::disk('public')->exists($path)) {
                Storage::disk('public')->put($path, file_get_contents($file));
            }
        }

        foreach ($data['settings'] as $key => $value) {
            $exists = SiteSetting::read($key) !== null;
            if ($exists && !$force) {
                $this->line("{$key}: ya estaba configurado, no se toca");
                continue;
            }
            if (!$dry) {
                SiteSetting::write($key, $value);
            }
            $this->info("{$key}: " . ($exists ? 'reemplazado' : 'cargado'));
        }

        foreach ($data['shipping_methods'] as $method) {
            $current = ShippingMethod::where('name', $method['name'])->first();
            if ($current && !$force) {
                $this->line("Envío «{$method['name']}»: ya existe, no se toca");
                continue;
            }
            if (!$dry) {
                $current ? $current->update($method) : ShippingMethod::create($method);
            }
            $this->info("Envío «{$method['name']}»: " . ($current ? 'reemplazado' : 'cargado'));
        }

        if ($dry) {
            $this->warn('Simulación: no se guardó nada.');
        }

        return self::SUCCESS;
    }
}
