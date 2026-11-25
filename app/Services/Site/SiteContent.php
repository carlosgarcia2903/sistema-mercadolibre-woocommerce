<?php

namespace App\Services\Site;

use App\Models\Category;
use App\Models\SitePage;
use App\Models\SiteSetting;
use App\Support\HtmlSanitizer;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Menús, home, ajustes y páginas de contenido del sitio. Es el único punto por donde sale
 * (API) y por donde entra (admin) este contenido: lo que se guarda se valida y limpia
 * aquí, y lo que se entrega se resuelve (href, imágenes absolutas) y filtra aquí.
 */
class SiteContent
{
    const SECTION_SOURCES = ['latest', 'category', 'gender', 'age_group'];
    const MAX_SECTION_LIMIT = 24;

    public function __construct(protected SiteCatalog $catalog)
    {
    }

    // ------------------------------------------------------------------ lectura (API)

    /** null = nunca se configuró: el sitio usa su menú por defecto (404). */
    public function menu(): ?array
    {
        $header = SiteSetting::read('menu_header');
        $footer = SiteSetting::read('menu_footer');
        if ($header === null && $footer === null) {
            return null;
        }

        [$cats, $pages] = $this->lookups();
        $resolve = fn (array $link) => SiteLinks::href($link, $cats, $pages);

        $links = fn (array $list) => collect($list)->map(fn ($l) => $this->menuLink($l, $resolve))->filter()->values()->all();

        return [
            'header' => collect($header ?? [])->filter(fn ($i) => !empty($i['visible']))
                ->map(function ($i) use ($resolve, $links) {
                    $base = $this->menuLink($i, $resolve);

                    return $base ? $base + ['children' => $links($i['children'] ?? [])] : null;
                })->filter()->values()->all(),
            'footer' => collect($footer ?? [])->filter(fn ($c) => !empty($c['visible']) && trim((string) ($c['label'] ?? '')) !== '')
                ->map(fn ($c) => ['label' => $c['label'], 'children' => $links($c['links'] ?? [])])
                ->filter(fn ($c) => $c['children'])->values()->all(),
        ];
    }

    /** Solo se incluyen los bloques que se configuraron; el sitio completa el resto con sus valores por defecto. */
    public function home(): array
    {
        [$cats, $pages] = $this->lookups();
        $categoryRows = Category::active()->get()->keyBy('slug');
        $href = fn (?array $link) => $link ? SiteLinks::href($link, $cats, $pages) : null;
        $cta = function (?array $c) use ($href) {
            $label = trim((string) ($c['label'] ?? ''));
            $to = $label !== '' ? $href($c) : null;

            return $to ? ['label' => $label, 'href' => $to] : null;
        };

        $out = [];

        if (($site = SiteSetting::read('site')) !== null) {
            $out['site'] = array_filter(
                array_intersect_key($site, array_flip(['announcement', 'footer_about', 'whatsapp', 'whatsapp_label', 'footer_note'])),
                fn ($v) => trim((string) $v) !== ''
            );
        }

        $home = SiteSetting::read('home') ?? [];

        if (isset($home['hero'])) {
            $h = $home['hero'];
            $out['hero'] = array_filter([
                'eyebrow' => $h['eyebrow'] ?? null,
                'title' => $h['title'] ?? null,
                'title_accent' => $h['title_accent'] ?? null,
                'text' => $h['text'] ?? null,
                'image' => $this->catalog->assetUrl($h['image'] ?? null),
                'primary_cta' => $cta($h['primary_cta'] ?? null),
                'secondary_cta' => $cta($h['secondary_cta'] ?? null),
            ], fn ($v) => $v !== null && $v !== '');
        }

        if (isset($home['categories'])) {
            $c = $home['categories'];
            $out['categories'] = [
                'eyebrow' => $c['eyebrow'] ?? null,
                'title' => $c['title'] ?? null,
                'items' => collect($c['items'] ?? [])->map(function ($i) use ($categoryRows) {
                    $cat = $categoryRows->get($i['category'] ?? '');
                    if (!$cat) {
                        return null;
                    }

                    return array_filter([
                        'label' => trim((string) ($i['label'] ?? '')) ?: $cat->name,
                        'tagline' => $i['tagline'] ?? null,
                        'image' => $this->catalog->assetUrl($i['image'] ?? null) ?: $this->catalog->assetUrl($cat->banner_path),
                        'href' => str_replace('{slug}', $cat->slug, config('site.category_path')),
                    ], fn ($v) => $v !== null && $v !== '');
                })->filter()->values()->all(),
            ];
        }

        if (isset($home['sections'])) {
            $out['sections'] = collect($home['sections'])->map(function ($s) use ($cta) {
                $section = [
                    'eyebrow' => $s['eyebrow'] ?? null,
                    'title' => $s['title'] ?? '',
                    'limit' => max(1, min(self::MAX_SECTION_LIMIT, (int) ($s['limit'] ?? 8))),
                    'source' => ($s['source']['type'] ?? 'latest') === 'latest'
                        ? ['type' => 'latest']
                        : ['type' => $s['source']['type'], 'value' => $s['source']['value'] ?? ''],
                ];
                if ($button = $cta($s['cta'] ?? null)) {
                    $section['cta'] = $button;
                }

                return $section;
            })->values()->all();
        }

        if (isset($home['benefits'])) {
            $out['benefits'] = collect($home['benefits'])
                ->map(fn ($b) => ['icon' => $b['icon'] ?? null, 'title' => $b['title'] ?? '', 'text' => $b['text'] ?? null])
                ->values()->all();
        }

        return $out;
    }

    public function page(SitePage $p): array
    {
        $path = str_replace('{slug}', $p->slug, config('site.page_path'));
        $base = config('site.public_url');
        $html = HtmlSanitizer::clean($p->body_html);

        return [
            'slug' => $p->slug,
            'title' => $p->title,
            'body_html' => $html,
            'seo' => [
                'title' => $p->seo_title ?: $p->title,
                'description' => $p->seo_description ?: (Str::limit(trim(strip_tags($html)), 160) ?: null),
                'canonical_path' => $path,
                'canonical_url' => $base ? $base . $path : null,
            ],
            'updated_at' => $p->updated_at?->toIso8601String(),
        ];
    }

    // ------------------------------------------------------------------ escritura (admin)

    public function saveMenu(array $header, array $footer): void
    {
        $link = fn (array $l, string $path) => [
            'label' => $this->text($l['label'] ?? '', 60, "{$path}.label", false),
            'visible' => (bool) ($l['visible'] ?? true),
        ] + SiteLinks::normalize($l, $path);

        $this->limit($header, 12, 'header');
        $this->limit($footer, 6, 'footer');

        $h = [];
        foreach (array_values($header) as $i => $item) {
            $children = (array) ($item['children'] ?? []);
            $this->limit($children, 12, "header.{$i}.children");
            $h[] = $link($item, "header.{$i}") + ['children' => array_map(
                fn ($c, $j) => $link($c, "header.{$i}.children.{$j}"), array_values($children), array_keys(array_values($children))
            )];
        }

        $f = [];
        foreach (array_values($footer) as $i => $col) {
            $links = (array) ($col['links'] ?? []);
            $this->limit($links, 12, "footer.{$i}.links");
            $f[] = [
                'label' => $this->text($col['label'] ?? '', 60, "footer.{$i}.label", true),
                'visible' => (bool) ($col['visible'] ?? true),
                'links' => array_map(fn ($l, $j) => $link($l, "footer.{$i}.links.{$j}"), array_values($links), array_keys(array_values($links))),
            ];
        }

        SiteSetting::write('menu_header', $h);
        SiteSetting::write('menu_footer', $f);
    }

    public function saveHome(array $in): void
    {
        $cta = function ($c, string $path) {
            $label = $this->text($c['label'] ?? '', 60, "{$path}.label", false);

            // Sin etiqueta no hay botón: no se guarda el destino.
            return $label === '' ? ['label' => '', 'type' => 'link', 'value' => ''] : ['label' => $label] + SiteLinks::normalize((array) $c, $path);
        };

        $hero = (array) ($in['hero'] ?? []);
        $catBlock = (array) ($in['categories'] ?? []);
        $items = (array) ($catBlock['items'] ?? []);
        $sections = (array) ($in['sections'] ?? []);
        $benefits = (array) ($in['benefits'] ?? []);
        $this->limit($items, 12, 'categories.items');
        $this->limit($sections, 12, 'sections');
        $this->limit($benefits, 8, 'benefits');

        $doc = [
            'hero' => [
                'eyebrow' => $this->text($hero['eyebrow'] ?? '', 120, 'hero.eyebrow', false),
                'title' => $this->text($hero['title'] ?? '', 160, 'hero.title', false),
                'title_accent' => $this->text($hero['title_accent'] ?? '', 160, 'hero.title_accent', false),
                'text' => $this->text($hero['text'] ?? '', 600, 'hero.text', false),
                'image' => $this->mediaPath($hero['image'] ?? null, 'hero.image'),
                'primary_cta' => $cta($hero['primary_cta'] ?? [], 'hero.primary_cta'),
                'secondary_cta' => $cta($hero['secondary_cta'] ?? [], 'hero.secondary_cta'),
            ],
            'categories' => [
                'eyebrow' => $this->text($catBlock['eyebrow'] ?? '', 120, 'categories.eyebrow', false),
                'title' => $this->text($catBlock['title'] ?? '', 160, 'categories.title', false),
                'items' => array_map(function ($it, $i) {
                    $slug = (string) ($it['category'] ?? '');
                    if (!Category::where('slug', $slug)->exists()) {
                        throw ValidationException::withMessages(["categories.items.{$i}.category" => 'Elige una categoría que exista.']);
                    }

                    return [
                        'category' => $slug,
                        'label' => $this->text($it['label'] ?? '', 60, "categories.items.{$i}.label", false),
                        'tagline' => $this->text($it['tagline'] ?? '', 160, "categories.items.{$i}.tagline", false),
                        'image' => $this->mediaPath($it['image'] ?? null, "categories.items.{$i}.image"),
                    ];
                }, array_values($items), array_keys(array_values($items))),
            ],
            'sections' => array_map(function ($s, $i) use ($cta) {
                $type = (string) ($s['source']['type'] ?? 'latest');
                $value = trim((string) ($s['source']['value'] ?? ''));
                if (!in_array($type, self::SECTION_SOURCES, true)) {
                    throw ValidationException::withMessages(["sections.{$i}.source.type" => 'Elige de dónde salen los productos.']);
                }
                $ok = match ($type) {
                    'latest' => true,
                    'category' => Category::where('slug', $value)->exists(),
                    'gender' => isset(config('catalog.genders')[$value]),
                    'age_group' => isset(config('catalog.age_groups')[$value]),
                };
                if (!$ok) {
                    throw ValidationException::withMessages(["sections.{$i}.source.value" => 'Elige un valor válido para el origen.']);
                }
                $limit = (int) ($s['limit'] ?? 8);
                if ($limit < 1 || $limit > self::MAX_SECTION_LIMIT) {
                    throw ValidationException::withMessages(["sections.{$i}.limit" => 'La cantidad va de 1 a ' . self::MAX_SECTION_LIMIT . '.']);
                }

                return [
                    'eyebrow' => $this->text($s['eyebrow'] ?? '', 120, "sections.{$i}.eyebrow", false),
                    'title' => $this->text($s['title'] ?? '', 120, "sections.{$i}.title", true),
                    'limit' => $limit,
                    'source' => $type === 'latest' ? ['type' => 'latest'] : ['type' => $type, 'value' => $value],
                    'cta' => $cta($s['cta'] ?? [], "sections.{$i}.cta"),
                ];
            }, array_values($sections), array_keys(array_values($sections))),
            'benefits' => array_map(fn ($b, $i) => [
                'icon' => $this->text($b['icon'] ?? '', 16, "benefits.{$i}.icon", false),
                'title' => $this->text($b['title'] ?? '', 80, "benefits.{$i}.title", true),
                'text' => $this->text($b['text'] ?? '', 200, "benefits.{$i}.text", false),
            ], array_values($benefits), array_keys(array_values($benefits))),
        ];

        // Un bloque en null no se personaliza: no se guarda y el sitio usa su valor por defecto.
        foreach (['hero', 'categories', 'sections', 'benefits'] as $block) {
            if (($in[$block] ?? null) === null) {
                unset($doc[$block]);
            }
        }

        SiteSetting::write('home', $doc);
    }

    public function saveSettings(array $in): void
    {
        SiteSetting::write('site', [
            'announcement' => $this->text($in['announcement'] ?? '', 200, 'announcement', false),
            'footer_about' => $this->text($in['footer_about'] ?? '', 300, 'footer_about', false),
            'whatsapp' => $this->whatsapp($in['whatsapp'] ?? ''),
            'whatsapp_label' => $this->text($in['whatsapp_label'] ?? '', 40, 'whatsapp_label', false),
            'footer_note' => $this->text($in['footer_note'] ?? '', 200, 'footer_note', false),
        ]);
    }

    // ------------------------------------------------------------------ editor: datos para el admin

    /** El contenido tal como se guardó (para rellenar los formularios). */
    public function editable(): array
    {
        $home = SiteSetting::read('home') ?? [];

        return [
            'menu' => ['header' => SiteSetting::read('menu_header') ?? [], 'footer' => SiteSetting::read('menu_footer') ?? []],
            'home' => [
                'hero' => $home['hero'] ?? null,
                'categories' => $home['categories'] ?? null,
                'sections' => $home['sections'] ?? null,
                'benefits' => $home['benefits'] ?? null,
            ],
            'settings' => SiteSetting::read('site'),
        ];
    }

    // ------------------------------------------------------------------ utilidades

    /** @return array{0: array<string, true>, 1: array<string, true>} */
    protected function lookups(): array
    {
        return [
            Category::active()->pluck('slug')->flip()->map(fn () => true)->all(),
            SitePage::active()->pluck('slug')->flip()->map(fn () => true)->all(),
        ];
    }

    protected function menuLink(array $l, callable $resolve): ?array
    {
        $href = $resolve($l);
        if (empty($l['visible']) || $href === null) {
            return null;
        }
        $label = trim((string) ($l['label'] ?? ''));
        if ($label === '' && ($l['type'] ?? '') === 'category') {
            $label = (string) Category::where('slug', $l['value'])->value('name');
        }
        if ($label === '' && ($l['type'] ?? '') === 'page') {
            $label = (string) SitePage::where('slug', $l['value'])->value('title');
        }

        return $label === '' ? null : ['label' => $label, 'href' => $href];
    }

    /** Texto plano: sin etiquetas, sin espacios sobrantes y con largo máximo. */
    protected function text(mixed $value, int $max, string $path, bool $required): string
    {
        $t = trim(preg_replace('/\s+/u', ' ', strip_tags((string) $value)));
        if ($required && $t === '') {
            throw ValidationException::withMessages([$path => 'Este campo es obligatorio.']);
        }
        if (mb_strlen($t) > $max) {
            throw ValidationException::withMessages([$path => "Máximo {$max} caracteres."]);
        }

        return $t;
    }

    protected function whatsapp(mixed $raw): string
    {
        $digits = preg_replace('/\D+/', '', (string) $raw);
        if ($digits !== '' && (strlen($digits) < 8 || strlen($digits) > 15)) {
            throw ValidationException::withMessages(['whatsapp' => 'El número debe tener entre 8 y 15 dígitos con código de país, ej. 56912345678.']);
        }

        return $digits;
    }

    protected function limit(array $list, int $max, string $path): void
    {
        if (count($list) > $max) {
            throw ValidationException::withMessages([$path => "Máximo {$max} elementos."]);
        }
    }

    /** Solo se aceptan imágenes subidas por la pantalla (`site/…jpg`), nunca rutas arbitrarias. */
    public static function mediaPath(?string $path, string $field): ?string
    {
        $path = trim((string) $path);
        if ($path === '') {
            return null;
        }
        if (!preg_match('#^site/[A-Za-z0-9-]+\.jpg$#', $path)) {
            throw ValidationException::withMessages([$field => 'Imagen no válida: súbela de nuevo.']);
        }

        return $path;
    }
}
