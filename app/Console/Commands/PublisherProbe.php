<?php

namespace App\Console\Commands;

use App\Services\FalabellaService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

class PublisherProbe extends Command
{
    protected $signature = 'publisher:probe
        {channel : ml | falabella}
        {--q=body bebe algodon : Texto del producto para sugerir categoría}
        {--category= : ID de categoría (ML: MLCxxxx · Falabella: PrimaryCategory/CategoryId)}
        {--validate-file= : (solo ml) JSON de un ítem a validar con POST /items/validate, sin publicar}';

    protected $description = 'Explora las APIs de publicación (solo lectura / validación) y guarda las respuestas crudas en storage/app/private/probes';

    public function handle(): int
    {
        return match ($this->argument('channel')) {
            'ml' => $this->probeMl(),
            'falabella' => $this->probeFalabella(),
            default => $this->fail('Canal inválido. Usa: ml | falabella'),
        };
    }

    protected function save(string $name, mixed $data): void
    {
        $path = 'probes/' . $name . '-' . now()->format('Ymd-His') . '.json';
        Storage::disk('local')->put($path, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $this->line("  guardado: storage/app/private/{$path}");
    }

    // ---------- Mercado Libre ----------

    /**
     * No usa MercadoLibreService a propósito: ese servicio refresca el token y lo
     * persiste en .env, y el refresh token de ML es de un solo uso. Una exploración
     * no debe invalidar el token que usa el sync. Si el token venció, se avisa.
     */
    protected function probeMl(): int
    {
        $token = config('services.mercadolibre.token');
        $base = rtrim(config('services.mercadolibre.url'), '/');

        if (!$token) {
            $this->error('MERCADOLIBRE_TOKEN no está configurado.');
            return self::FAILURE;
        }

        $get = fn (string $path, array $q = []) => Http::withToken($token)->acceptJson()->timeout(30)->get($base . $path, $q);

        $me = $get('/users/me');
        if ($me->status() === 401) {
            $this->error('Token de ML vencido (401). Corre `php artisan ml:refresh-token` en el entorno principal y reintenta.');
            return self::FAILURE;
        }
        $this->info('Cuenta ML: ' . ($me->json('nickname') ?? '?') . ' (id ' . ($me->json('id') ?? '?') . ')');
        $this->save('ml-users-me', ['id' => $me->json('id'), 'nickname' => $me->json('nickname'), 'site_id' => $me->json('site_id')]);

        $q = (string) $this->option('q');
        $this->info("domain_discovery: \"{$q}\"");
        $disc = $get('/sites/MLC/domain_discovery/search', ['q' => $q, 'limit' => 5]);
        $this->save('ml-domain-discovery', ['status' => $disc->status(), 'body' => $disc->json()]);
        $rows = collect($disc->json() ?? [])->map(fn ($r) => [
            $r['category_id'] ?? '', $r['category_name'] ?? '', $r['domain_name'] ?? '',
        ])->all();
        $this->table(['category_id', 'categoría', 'dominio'], $rows);

        $category = $this->option('category') ?: ($rows[0][0] ?? null);
        if (!$category) {
            $this->warn('Sin categoría para consultar atributos.');
            return self::SUCCESS;
        }

        $this->info("Atributos de {$category}");
        $attrs = $get("/categories/{$category}/attributes");
        $this->save("ml-category-attributes-{$category}", ['status' => $attrs->status(), 'body' => $attrs->json()]);
        $required = collect($attrs->json() ?? [])->filter(function ($a) {
            $tags = array_keys(array_filter((array) ($a['tags'] ?? [])));
            return array_intersect($tags, ['required', 'catalog_required', 'conditional_required']);
        })->map(fn ($a) => [
            $a['id'] ?? '', $a['name'] ?? '', $a['value_type'] ?? '',
            implode(',', array_keys(array_filter((array) ($a['tags'] ?? [])))),
            count($a['values'] ?? []),
        ])->values()->all();
        $this->table(['id', 'nombre', 'tipo', 'tags', '#valores'], $required);

        $cat = $get("/categories/{$category}");
        $this->save("ml-category-{$category}", ['status' => $cat->status(), 'body' => $cat->json()]);
        $this->line('  settings relevantes: ' . json_encode(array_intersect_key(
            (array) $cat->json('settings'),
            array_flip(['listing_allowed', 'buying_modes', 'item_conditions', 'max_title_length', 'minimum_price', 'maximum_pictures_per_item'])
        ), JSON_UNESCAPED_UNICODE));

        if ($file = $this->option('validate-file')) {
            if (!is_file($file)) {
                $this->error("No existe {$file}");
                return self::FAILURE;
            }
            $payload = json_decode((string) file_get_contents($file), true);
            $this->info('POST /items/validate (no publica)');
            $val = Http::withToken($token)->acceptJson()->timeout(30)->post($base . '/items/validate', $payload);
            $this->line('  HTTP ' . $val->status());
            $this->save('ml-items-validate', ['status' => $val->status(), 'body' => $val->json() ?? $val->body()]);
        }

        return self::SUCCESS;
    }

    // ---------- Falabella ----------

    protected function probeFalabella(): int
    {
        if (!config('services.falabella.user_id') || !config('services.falabella.api_key')) {
            $this->error('FALABELLA_USER_ID / FALABELLA_API_KEY no están configurados.');
            return self::FAILURE;
        }

        $fb = app(FalabellaService::class);

        $this->info('GetCategoryTree');
        $tree = $fb->call('GetCategoryTree');
        $this->save('fb-category-tree', $tree);
        $words = array_filter(explode(' ', mb_strtolower((string) $this->option('q'))));
        $leaves = $this->findLeaves(data_get($tree, 'SuccessResponse.Body.Categories', []), $words);
        usort($leaves, fn ($a, $b) => $b[3] <=> $a[3]);
        $leaves = array_map(fn ($r) => array_slice($r, 0, 3), $leaves);
        $this->table(['CategoryId', 'AttributeSetId', 'ruta'], array_slice($leaves, 0, 15));

        $category = $this->option('category') ?: ($leaves[0][0] ?? null);

        $this->info('GetBrands');
        $brands = $fb->call('GetBrands');
        $this->save('fb-brands', $brands);

        if ($category) {
            $this->info("GetCategoryAttributes (PrimaryCategory={$category})");
            $attrs = $fb->call('GetCategoryAttributes', ['PrimaryCategory' => $category]);
            $this->save("fb-category-attributes-{$category}", $attrs);
        }

        $this->info('FeedList');
        $feeds = $fb->call('FeedList');
        $this->save('fb-feed-list', $feeds);

        return self::SUCCESS;
    }

    /** Recorre el árbol (anidado en Children) y devuelve hojas cuya ruta contiene las palabras. */
    protected function findLeaves(mixed $node, array $words, string $path = ''): array
    {
        $out = [];
        if (!is_array($node)) {
            return $out;
        }
        if (isset($node['Category'])) {
            $node = $node['Category'];
        }
        $list = array_is_list($node) ? $node : [$node];

        foreach ($list as $cat) {
            if (!is_array($cat)) {
                continue;
            }
            if (isset($cat['Category']) && !isset($cat['Name'])) {
                $out = array_merge($out, $this->findLeaves($cat['Category'], $words, $path));
                continue;
            }
            $here = trim($path . ' > ' . ($cat['Name'] ?? ''), ' >');
            $children = $cat['Children'] ?? null;
            if (!empty($children)) {
                $out = array_merge($out, $this->findLeaves($children, $words, $here));
            } else {
                $haystack = mb_strtolower($here);
                $score = count(array_filter($words, fn ($w) => str_contains($haystack, $w)));
                if ($score > 0) {
                    $out[] = [$cat['CategoryId'] ?? '', $cat['AttributeSetId'] ?? '', $here, $score];
                }
            }
        }

        return $out;
    }
}
