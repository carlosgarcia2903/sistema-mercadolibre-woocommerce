<?php

namespace App\Services\Catalog;

use App\Models\Category;
use App\Models\Product;
use App\Services\ImageService;
use App\Services\WooCommerceService;
use App\Support\HtmlSanitizer;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Pasa los productos de WooCommerce (solo lectura) al catálogo maestro, que es lo que
 * alimenta la API del sitio nuevo. Idempotente: cada producto se reconoce por
 * `attributes.woocommerce.id`, así que se puede correr varias veces sin duplicar.
 *
 * WooCommerce de G&C no lleva cantidades de stock (solo «hay / no hay»), por eso todo entra
 * con stock 0: el stock real se carga después en /stock.
 */
class WooCommerceImporter
{
    public function __construct(protected WooCommerceService $wc, protected ImageService $images)
    {
    }

    /**
     * @param array{dry_run?: bool, only?: ?int, limit?: ?int, images?: bool, activate?: bool, update?: bool} $opts
     * @param callable|null $progress fn(string $line)
     */
    public function run(array $opts = [], ?callable $progress = null): array
    {
        $opts += ['dry_run' => false, 'only' => null, 'limit' => null, 'images' => true, 'activate' => false, 'update' => false];
        $say = $progress ?? fn () => null;

        $report = ['found' => 0, 'created' => 0, 'updated' => 0, 'skipped' => 0, 'variants' => 0, 'images' => 0, 'image_failures' => [], 'warnings' => []];

        $products = $this->fetchProducts($opts['only']);
        if ($opts['limit']) {
            $products = array_slice($products, 0, (int) $opts['limit']);
        }
        $report['found'] = count($products);

        foreach ($products as $wcProduct) {
            $label = "#{$wcProduct['id']} " . $this->text($wcProduct['name'] ?? '');
            $existing = $this->existing((int) $wcProduct['id']);

            // Un producto unido por colores (o absorbido por otro) ya no se parece al de WooCommerce: no se toca.
            $merged = $existing && (isset($existing->attributes['merged_into']) || isset($existing->attributes['previous_slugs']));

            if ($existing && (!$opts['update'] || $merged)) {
                $report['skipped']++;
                $say("= {$label} (ya importado)");
                continue;
            }

            $variations = ($wcProduct['type'] ?? 'simple') === 'variable' ? $this->fetchVariations((int) $wcProduct['id']) : [];
            $mapped = $this->map($wcProduct, $variations, $opts['activate']);
            foreach ($mapped['warnings'] as $w) {
                $report['warnings'][] = "{$label}: {$w}";
            }

            $say(($existing ? '~ ' : '+ ') . "{$label} · " . count($mapped['variants']) . ' variantes · ' . count($mapped['images']) . ' fotos');

            if ($opts['dry_run']) {
                $existing ? $report['updated']++ : $report['created']++;
                $report['variants'] += count($mapped['variants']);
                continue;
            }

            $product = $this->save($mapped, $existing, $opts['activate']);
            $existing ? $report['updated']++ : $report['created']++;
            $report['variants'] += count($mapped['variants']);

            if ($opts['images'] && $product->images()->count() === 0) {
                $stored = $this->downloadImages($product, $mapped['images'], $report, $label);
                $report['images'] += $stored;
            }
        }

        return $report;
    }

    /** Convierte un producto de WooCommerce (+ sus variaciones) a los campos del catálogo. Sin tocar la BD. */
    public function map(array $p, array $variations, bool $activate = false): array
    {
        $warnings = [];
        $meta = collect($p['meta_data'] ?? [])->mapWithKeys(fn ($m) => [$m['key'] => $m['value']]);
        $yoast = (array) ($p['yoast_head_json'] ?? []);

        $html = trim((string) ($p['description'] ?? ''));
        $descHtml = $html !== '' ? HtmlSanitizer::clean($html) : null;

        $seoTitle = $this->firstClean([$yoast['title'] ?? null, $meta['_yoast_wpseo_title'] ?? null]);
        $seoDesc = $this->firstClean([$yoast['description'] ?? null, $meta['_yoast_wpseo_metadesc'] ?? null]);

        $sizeOrder = $this->optionOrder($p);
        $variants = $this->variants($p, $variations, $sizeOrder, $warnings);

        if (($p['type'] ?? 'simple') === 'variable' && !$variants) {
            $warnings[] = 'es variable pero no quedó ninguna variación usable (sin talla o desactivadas)';
        }

        $prices = array_column($variants, 'sale_price');
        $status = $activate && ($p['status'] ?? '') === 'publish' ? 'active' : 'draft';

        $images = collect($p['images'] ?? [])
            ->filter(fn ($i) => !empty($i['src']))
            ->unique('src')
            ->take((int) config('catalog.images.max_per_product'))
            ->map(fn ($i) => ['src' => $i['src'], 'alt' => trim((string) ($i['alt'] ?? '')) ?: null])
            ->values()->all();

        if (!$images) {
            $warnings[] = 'no tiene fotos';
        }

        return [
            'wc_id' => (int) $p['id'],
            'fields' => [
                'name' => $this->text($p['name'] ?? ''),
                'slug' => (string) ($p['slug'] ?? ''),
                'brand' => $this->text($p['brands'][0]['name'] ?? '') ?: null,
                'description' => $this->plain($html) ?: null,
                'seo_title' => $seoTitle ? Str::limit($seoTitle, 255, '') : null,
                'seo_description' => $seoDesc ? Str::limit($seoDesc, 320, '') : null,
                'status' => $status,
                'price' => $prices ? min($prices) : (int) round((float) ($p['price'] ?: 0)),
            ],
            'attributes' => [
                'site' => array_filter([
                    'description_html' => $descHtml,
                    'focus_keyword' => $this->firstClean([$meta['_yoast_wpseo_focuskw'] ?? null]),
                ], fn ($v) => $v !== null && $v !== ''),
                'woocommerce' => [
                    'id' => (int) $p['id'],
                    'permalink' => $p['permalink'] ?? null,
                    'slug' => $p['slug'] ?? null,
                    'type' => $p['type'] ?? null,
                    'status' => $p['status'] ?? null,
                    'stock_status' => $p['stock_status'] ?? null,
                    'tags' => collect($p['tags'] ?? [])->pluck('name')->map(fn ($t) => $this->text($t))->all(),
                    'imported_at' => now()->toIso8601String(),
                ],
            ],
            'categories' => collect($p['categories'] ?? [])->map(fn ($c) => ['slug' => $c['slug'], 'name' => $this->text($c['name'])])->values()->all(),
            'variants' => $variants,
            'images' => $images,
            'warnings' => $warnings,
        ];
    }

    protected function variants(array $p, array $variations, array $sizeOrder, array &$warnings): array
    {
        if (($p['type'] ?? 'simple') !== 'variable') {
            return [[
                'size' => null, 'color' => '', 'sku' => $this->sku($p['sku'] ?? null),
                'sale_price' => (int) round((float) ($p['price'] ?: 0)), 'variant_source_id' => null, 'sort_order' => 0,
            ]];
        }

        $out = [];
        foreach ($variations as $v) {
            if (($v['status'] ?? 'publish') !== 'publish') {
                continue;
            }

            $size = null;
            $color = '';
            foreach ($v['attributes'] ?? [] as $a) {
                $name = Str::lower($a['name'] ?? '');
                $option = $this->text($a['option'] ?? '');
                if ($option === '') {
                    continue;
                }
                if (Str::contains($name, ['talla', 'size'])) {
                    $size = $option;
                } elseif (Str::contains($name, 'color')) {
                    $color = $option;
                } else {
                    $warnings[] = "atributo «{$a['name']}» sin equivalente en el catálogo (se ignoró)";
                }
            }

            if ($size === null && $color === '') {
                continue;
            }

            $key = $size . '|' . $color;
            if (isset($out[$key])) {
                $warnings[] = "variación repetida «{$key}» (se dejó la primera)";
                continue;
            }

            $price = $v['price'] !== '' && $v['price'] !== null ? $v['price'] : ($v['regular_price'] ?: $p['price']);
            $out[$key] = [
                'size' => $size, 'color' => $color, 'sku' => $this->sku($v['sku'] ?? null),
                'sale_price' => (int) round((float) $price), 'variant_source_id' => (string) $v['id'],
                'sort_order' => $sizeOrder[$size] ?? 1000 + count($out),
            ];
        }

        $rows = array_values($out);
        usort($rows, fn ($a, $b) => $a['sort_order'] <=> $b['sort_order']);

        return $rows;
    }

    protected function save(array $m, ?Product $existing, bool $activate = false): Product
    {
        return DB::transaction(function () use ($m, $existing, $activate) {
            $fields = $m['fields'];

            if ($existing) {
                // Re-importar refresca el contenido, nunca precio, stock, costo ni slug; el estado solo con --activate.
                $attributes = array_replace_recursive((array) $existing->attributes, $m['attributes']);
                $keep = ['status', 'price', 'slug'];
                // Con --activate solo se pasa de borrador a activo lo que está publicado en WooCommerce; nunca al revés.
                if ($activate && $existing->status === 'draft' && $fields['status'] === 'active') {
                    $keep = ['price', 'slug'];
                }
                $existing->update(array_diff_key($fields, array_flip($keep)) + ['attributes' => $attributes]);
                $product = $existing;
            } else {
                $fields['slug'] = $this->uniqueSlug($fields['slug'] ?: $fields['name']);
                $product = Product::create($fields + ['source' => Product::SOURCE_CATALOG, 'attributes' => $m['attributes']]);
            }

            foreach ($m['variants'] as $v) {
                $variant = $product->variants()->where('size', $v['size'])->where('color', $v['color'])->first();
                if ($variant) {
                    $variant->update(array_filter(['sku' => $variant->sku ?: $v['sku'], 'variant_source_id' => $variant->variant_source_id ?: $v['variant_source_id']]));
                    continue;
                }
                $product->variants()->create($v + ['stock' => 0]);
            }

            // Las categorías son una tabla propia: se crean si faltan y nunca se pisa una ya editada.
            $ids = collect($m['categories'])->map(fn ($c) => Category::resolve($c['name'], $c['slug'])->id)->all();
            $existing ? $product->categories()->syncWithoutDetaching($ids) : $product->categories()->sync($ids);

            return $product;
        });
    }

    protected function downloadImages(Product $product, array $images, array &$report, string $label): int
    {
        $stored = 0;

        foreach ($images as $img) {
            $tmp = tempnam(sys_get_temp_dir(), 'wcimg');
            try {
                $res = Http::timeout(30)->retry(2, 500, throw: false)->get($img['src']);
                if (!$res->successful()) {
                    throw new \RuntimeException('HTTP ' . $res->status());
                }
                file_put_contents($tmp, $res->body());

                $file = new UploadedFile($tmp, basename(parse_url($img['src'], PHP_URL_PATH) ?: 'foto.jpg'), null, null, true);
                $row = $this->images->store($product, $file);
                if ($img['alt']) {
                    $row->update(['alt_text' => $img['alt']]);
                }
                $stored++;
            } catch (\Throwable $e) {
                $reason = $e instanceof \Illuminate\Validation\ValidationException ? collect($e->errors())->flatten()->first() : $e->getMessage();
                $report['image_failures'][] = ['product' => $label, 'url' => $img['src'], 'reason' => $reason];
            } finally {
                @unlink($tmp);
            }
        }

        return $stored;
    }

    protected function existing(int $wcId): ?Product
    {
        return Product::catalog()->where('attributes->woocommerce->id', $wcId)->first();
    }

    protected function fetchProducts(?int $only): array
    {
        if ($only) {
            return array_values(array_filter($this->all(fn ($page) => $this->wc->fetchProducts($page, 100)), fn ($p) => (int) $p['id'] === $only));
        }

        return $this->all(fn ($page) => $this->wc->fetchProducts($page, 100));
    }

    protected function fetchVariations(int $productId): array
    {
        return $this->all(fn ($page) => $this->wc->fetchProductVariations($productId, $page, 100));
    }

    protected function all(callable $fetchPage): array
    {
        $all = [];
        for ($page = 1; $page <= 50; $page++) {
            $rows = $fetchPage($page);
            $all = array_merge($all, $rows);
            if (count($rows) < 100) {
                break;
            }
        }

        return $all;
    }

    /** Posición de cada talla en la lista de opciones del producto (para conservar el orden de la tienda). */
    protected function optionOrder(array $p): array
    {
        foreach ($p['attributes'] ?? [] as $a) {
            if (Str::contains(Str::lower($a['name'] ?? ''), ['talla', 'size'])) {
                return array_flip(array_map(fn ($o) => $this->text($o), $a['options'] ?? []));
            }
        }

        return [];
    }

    protected function uniqueSlug(string $base): string
    {
        $base = Str::slug($base) ?: 'producto';
        $slug = $base;
        for ($i = 2; Product::where('slug', $slug)->exists(); $i++) {
            $slug = "{$base}-{$i}";
        }

        return $slug;
    }

    protected function text(?string $s): string
    {
        return trim(html_entity_decode(strip_tags((string) $s), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    /** HTML → texto plano con saltos de línea entre párrafos y viñetas. */
    protected function plain(string $html): string
    {
        $t = preg_replace('~<\s*br\s*/?>~i', "\n", $html);
        $t = preg_replace('~</\s*(p|div|h[1-6]|ul|ol)\s*>~i', "\n\n", $t);
        $t = preg_replace('~<\s*li[^>]*>~i', '- ', preg_replace('~</\s*li\s*>~i', "\n", $t));

        return trim(preg_replace("~\n{3,}~", "\n\n", html_entity_decode(strip_tags($t), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    }

    /** Primer valor útil: sin variables sin resolver de Yoast (%%title%%…). */
    protected function firstClean(array $candidates): ?string
    {
        foreach ($candidates as $c) {
            $c = $this->text(is_string($c) ? $c : '');
            if ($c !== '' && !str_contains($c, '%%')) {
                return $c;
            }
        }

        return null;
    }

    protected function sku(?string $sku): ?string
    {
        $sku = trim((string) $sku);

        return $sku === '' ? null : $sku;
    }
}
