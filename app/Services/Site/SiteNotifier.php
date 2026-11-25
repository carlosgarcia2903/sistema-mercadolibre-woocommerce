<?php

namespace App\Services\Site;

use Illuminate\Support\Facades\Http;

/** Avisa al sitio (si hay webhook configurado) para que renueve su caché. Nunca deshace un guardado. */
class SiteNotifier
{
    /** @return string|null advertencia en español si el aviso falló */
    public function notify(string $event, string $path = '/'): ?string
    {
        $url = config('site.revalidate_url');
        if (!$url) {
            return null;
        }

        try {
            $response = Http::timeout(5)
                ->withHeaders(['X-Revalidate-Secret' => (string) config('site.revalidate_secret')])
                ->post($url, ['event' => $event, 'path' => $path]);

            if ($response->successful()) {
                return null;
            }
            $reason = "HTTP {$response->status()}";
        } catch (\Throwable $e) {
            $reason = 'sin conexión';
        }

        return "Se guardó, pero no se pudo avisar al sitio para renovar su caché ({$reason}). Se verá cuando el sitio actualice por su cuenta.";
    }
}
