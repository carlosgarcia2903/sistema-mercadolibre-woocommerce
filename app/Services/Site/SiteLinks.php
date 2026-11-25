<?php

namespace App\Services\Site;

use App\Models\Category;
use App\Models\SitePage;
use Illuminate\Validation\ValidationException;

/**
 * Destinos de enlace que el administrador puede elegir (menús, botones del home, tarjetas):
 * el sistema los traduce a un `href` y el sitio solo lo pinta. Un `href` es siempre una
 * ruta relativa o una URL http(s): nunca javascript:, data: ni nada parecido.
 */
class SiteLinks
{
    const TYPES = [
        'home' => 'Inicio',
        'category' => 'Categoría',
        'gender' => 'Género',
        'age' => 'Edad',
        'catalog' => 'Catálogo completo',
        'promos' => 'Promos',
        'page' => 'Página de contenido',
        'link' => 'Enlace libre',
    ];

    /** Rutas relativas (que no empiecen con //) o URL http(s) sin espacios ni caracteres de control. */
    public static function isSafeHref(?string $href): bool
    {
        $href = (string) $href;
        if ($href === '' || strlen($href) > 500 || preg_match('/[\s\x00-\x1F\x7F]/u', $href)) {
            return false;
        }
        if (preg_match('#^/(?!/)#', $href)) {
            return true;
        }

        return (bool) preg_match('#^https?://[^/\s]+#i', $href) && filter_var($href, FILTER_VALIDATE_URL) !== false;
    }

    /**
     * Revisa un enlace guardado por el administrador y lo deja como {type, value}.
     *
     * @throws ValidationException con el error en `$path.value` / `$path.type`
     */
    public static function normalize(array $link, string $path): array
    {
        $type = (string) ($link['type'] ?? '');
        $value = trim((string) ($link['value'] ?? ''));

        $fail = fn (string $msg) => throw ValidationException::withMessages(["{$path}.value" => $msg]);

        if (!isset(self::TYPES[$type])) {
            throw ValidationException::withMessages(["{$path}.type" => 'Elige un tipo de destino válido.']);
        }

        switch ($type) {
            case 'category':
                if (!Category::where('slug', $value)->exists()) {
                    $fail('Elige una categoría que exista.');
                }
                break;
            case 'page':
                if (!SitePage::where('slug', $value)->exists()) {
                    $fail('Elige una página de contenido que exista.');
                }
                break;
            case 'gender':
                if (!isset(config('catalog.genders')[$value])) {
                    $fail('Elige un género válido.');
                }
                break;
            case 'age':
                if (!isset(config('catalog.age_groups')[$value])) {
                    $fail('Elige una edad válida.');
                }
                break;
            case 'link':
                if (!self::isSafeHref($value)) {
                    $fail('El enlace debe empezar con / (ruta del sitio) o con http:// o https://.');
                }
                break;
            default:
                $value = '';
        }

        return ['type' => $type, 'value' => $value];
    }

    /** @param array<string, true> $categories slugs de categorías activas @param array<string, true> $pages slugs de páginas activas */
    public static function href(array $link, array $categories, array $pages): ?string
    {
        $value = (string) ($link['value'] ?? '');

        $href = match ($link['type'] ?? null) {
            'home' => '/',
            'catalog' => '/catalogo',
            'promos' => '/promos',
            'category' => isset($categories[$value]) ? str_replace('{slug}', $value, config('site.category_path')) : null,
            'page' => isset($pages[$value]) ? str_replace('{slug}', $value, config('site.page_path')) : null,
            'gender' => isset(config('catalog.genders')[$value]) ? '/catalogo?gender=' . $value : null,
            'age' => isset(config('catalog.age_groups')[$value]) ? '/catalogo?age_group=' . $value : null,
            'link' => $value,
            default => null,
        };

        // Última barrera: aunque algo malo se hubiera guardado, nunca sale un href inseguro.
        return $href !== null && self::isSafeHref($href) ? $href : null;
    }
}
