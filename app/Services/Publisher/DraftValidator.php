<?php

namespace App\Services\Publisher;

use App\Services\Channels\ChannelManager;

/**
 * Segunda línea de defensa del borrador: revisa en PHP lo que el esquema JSON no
 * puede (valores reales de Mercado Libre, largos, atributos obligatorios). Los
 * `errors` impiden guardar y vuelven a Claude para que los corrija; los `warnings`
 * se guardan junto al borrador.
 */
class DraftValidator
{
    // Atributos que salen de las variantes, no del listado de atributos.
    const VARIANT_ATTRIBUTES = ['COLOR', 'SIZE'];

    public function __construct(protected ChannelManager $channels)
    {
    }

    /**
     * @return array{errors: string[], warnings: string[]}
     */
    public function validate(array $draft, array $activeChannels): array
    {
        $errors = [];
        $warnings = [];

        foreach ($this->validateGrouped($draft, $activeChannels) as $section) {
            $errors = array_merge($errors, $section['errors']);
            $warnings = array_merge($warnings, $section['warnings']);
        }

        return ['errors' => $errors, 'warnings' => $warnings];
    }

    /**
     * Lo mismo que validate() pero separado por sección (product, site, mercadolibre…)
     * para mostrar los avisos en la vista previa que corresponde.
     *
     * @return array<string, array{errors: string[], warnings: string[]}>
     */
    public function validateGrouped(array $draft, array $activeChannels): array
    {
        $out = ['product' => ['errors' => [], 'warnings' => []]];

        $this->product($draft['product'] ?? null, $out['product']['errors'], $out['product']['warnings']);

        if (!is_array($draft['open_questions'] ?? null)) {
            $out['product']['errors'][] = 'open_questions debe ser una lista (vacía si no falta nada).';
        }

        foreach ($activeChannels as $channel) {
            $out[$channel] = ['errors' => [], 'warnings' => []];
            $data = $draft['channels'][$channel] ?? null;

            if (!is_array($data)) {
                $out[$channel]['errors'][] = "Falta el contenido del canal «{$channel}».";
                continue;
            }

            match ($channel) {
                'site' => $this->site($data, $out[$channel]['errors'], $out[$channel]['warnings']),
                'mercadolibre' => $this->mercadoLibre($data, $draft['product']['variants'] ?? [], $out[$channel]['errors'], $out[$channel]['warnings']),
                default => null,
            };
        }

        return $out;
    }

    protected function product(mixed $p, array &$errors, array &$warnings): void
    {
        if (!is_array($p)) {
            $errors[] = 'Falta el bloque product.';
            return;
        }

        if (trim((string) ($p['name'] ?? '')) === '') {
            $errors[] = 'El producto necesita un nombre.';
        }

        if (!empty($p['gender']) && !array_key_exists($p['gender'], config('catalog.genders'))) {
            $errors[] = 'Género inválido: usa niña, niño o unisex (o null).';
        }
        if (!empty($p['age_group']) && !array_key_exists($p['age_group'], config('catalog.age_groups'))) {
            $errors[] = 'Edad inválida: usa recien_nacido, bebe o ninos (o null).';
        }

        $variants = $p['variants'] ?? [];
        if (!is_array($variants) || count($variants) === 0) {
            $errors[] = 'Debe haber al menos una variante (talla/color con precio). Si no sabes el precio, pregúntaselo al usuario en lugar de guardar el borrador.';
            return;
        }

        $seen = [];
        foreach ($variants as $i => $v) {
            $n = $i + 1;
            if (!isset($v['price']) || !is_int($v['price']) || $v['price'] <= 0) {
                $errors[] = "La variante {$n} necesita un precio entero mayor que 0 (CLP).";
            }
            foreach ((array) ($v['channel_prices'] ?? []) as $channel => $own) {
                if ($own !== null && (!is_int($own) || $own <= 0)) {
                    $errors[] = "La variante {$n} tiene un precio inválido en «{$channel}»: debe ser un entero mayor que 0 (déjalo vacío para usar el del sitio).";
                }
            }
            $key = mb_strtolower(trim((string) ($v['size'] ?? '')) . '|' . trim((string) ($v['color'] ?? '')));
            if (isset($seen[$key])) {
                $errors[] = "La variante {$n} repite talla y color de otra.";
            }
            $seen[$key] = true;
        }
    }

    protected function site(array $s, array &$errors, array &$warnings): void
    {
        $title = (string) ($s['seo_title'] ?? '');
        if ($title === '') {
            $errors[] = 'Sitio: falta seo_title.';
        } elseif (mb_strlen($title) > 70) {
            $errors[] = 'Sitio: seo_title mide ' . mb_strlen($title) . ' caracteres; el máximo es 60 (Google lo corta).';
        } elseif (mb_strlen($title) > 60) {
            $warnings[] = 'Sitio: seo_title mide ' . mb_strlen($title) . ' caracteres; lo ideal es hasta 60.';
        }

        $meta = (string) ($s['meta_description'] ?? '');
        if ($meta === '') {
            $errors[] = 'Sitio: falta meta_description.';
        } elseif (mb_strlen($meta) > 200) {
            $errors[] = 'Sitio: meta_description mide ' . mb_strlen($meta) . ' caracteres; el máximo es 160.';
        } elseif (mb_strlen($meta) > 160 || mb_strlen($meta) < 70) {
            $warnings[] = 'Sitio: meta_description mide ' . mb_strlen($meta) . ' caracteres; lo ideal es entre 120 y 160.';
        }

        if (!preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', (string) ($s['slug'] ?? ''))) {
            $errors[] = 'Sitio: el slug debe ir en minúsculas, sin tildes ni espacios, con guiones (ej. body-bebe-algodon).';
        }

        $html = (string) ($s['description_html'] ?? '');
        if (trim(strip_tags($html)) === '') {
            $errors[] = 'Sitio: falta description_html.';
        }
        if (preg_match('/<\s*(script|style|iframe)|\son\w+\s*=|javascript:/i', $html)) {
            $errors[] = 'Sitio: description_html no puede incluir scripts, estilos, iframes ni eventos (onclick…).';
        }

        if (count((array) ($s['bullets'] ?? [])) < 3) {
            $warnings[] = 'Sitio: conviene incluir al menos 3 puntos destacados.';
        }
    }

    protected function mercadoLibre(array $m, array $variants, array &$errors, array &$warnings): void
    {
        $ml = $this->channels->for('mercadolibre');
        $categoryId = trim((string) ($m['category_id'] ?? ''));
        $familyName = trim((string) ($m['family_name'] ?? ''));

        if ($familyName === '') {
            $errors[] = 'Mercado Libre: falta family_name (el título).';
        }
        if ($categoryId === '') {
            $errors[] = 'Mercado Libre: falta category_id (usa suggest_category).';
            return;
        }

        try {
            $rules = $ml->categoryRules($categoryId);
            $attributes = collect($ml->attributes($categoryId))->keyBy('id');
        } catch (\Throwable $e) {
            $errors[] = "Mercado Libre: la categoría {$categoryId} no existe o no se pudo consultar. Usa un category_id que devuelva suggest_category.";
            return;
        }

        if (!$rules['listing_allowed']) {
            $errors[] = "Mercado Libre: la categoría {$categoryId} no permite publicar.";
        }

        $max = (int) $rules['max_title_length'];
        if ($familyName !== '' && mb_strlen($familyName) > $max) {
            $errors[] = 'Mercado Libre: family_name mide ' . mb_strlen($familyName) . " caracteres; el máximo de la categoría es {$max}.";
        }

        if ($rules['min_price']) {
            foreach ($variants as $i => $v) {
                if (\App\Support\ChannelPrices::price($v, 'mercadolibre') < $rules['min_price']) {
                    $errors[] = 'Mercado Libre: el precio de la variante ' . ($i + 1) . " en Mercado Libre es menor que el mínimo de la categoría ($" . number_format($rules['min_price'], 0, ',', '.') . ').';
                }
            }
        }

        if (mb_strlen((string) ($m['description'] ?? '')) < 20) {
            $warnings[] = 'Mercado Libre: la descripción es muy corta.';
        }
        if (preg_match('/<[a-z][\s\S]*>/i', (string) ($m['description'] ?? ''))) {
            $warnings[] = 'Mercado Libre: la descripción debe ser texto plano; se verán las etiquetas HTML.';
        }

        $given = [];
        foreach ((array) ($m['attributes'] ?? []) as $a) {
            $id = (string) ($a['id'] ?? '');
            $valueId = $a['value_id'] ?? null;
            $valueName = $a['value_name'] ?? null;

            if (in_array($id, self::VARIANT_ATTRIBUTES, true)) {
                $warnings[] = "Mercado Libre: {$id} se toma de las variantes; se ignora aquí.";
                continue;
            }
            if (isset($given[$id])) {
                $errors[] = "Mercado Libre: el atributo {$id} está repetido.";
                continue;
            }
            $given[$id] = true;

            $def = $attributes->get($id);
            if (!$def) {
                $errors[] = "Mercado Libre: el atributo {$id} no existe en la categoría {$categoryId}.";
                continue;
            }
            if (!$def['editable']) {
                $errors[] = "Mercado Libre: el atributo {$id} ({$def['name']}) no se puede enviar (lo fija Mercado Libre).";
                continue;
            }
            if ($valueId === null && ($valueName === null || trim((string) $valueName) === '')) {
                $errors[] = "Mercado Libre: el atributo {$id} ({$def['name']}) no trae valor.";
                continue;
            }

            $allowed = array_column($def['values'], 'id');
            if ($def['type'] === 'list' && $valueId === null) {
                $errors[] = "Mercado Libre: {$id} ({$def['name']}) es una lista: usa value_id con uno de los valores de get_required_attributes.";
            } elseif ($valueId !== null && $allowed && !in_array((string) $valueId, $allowed, true)) {
                $errors[] = "Mercado Libre: value_id «{$valueId}» no es válido para {$id} ({$def['name']}).";
            }
            if ($valueName !== null && $def['max_length'] && mb_strlen((string) $valueName) > $def['max_length']) {
                $errors[] = "Mercado Libre: el valor de {$id} supera {$def['max_length']} caracteres.";
            }
        }

        foreach ($attributes as $id => $def) {
            if (isset($given[$id]) || in_array($id, self::VARIANT_ATTRIBUTES, true)) {
                continue;
            }
            // Fijo con un único valor posible (ej. GENDER = Bebés): se completa solo al publicar.
            if ($def['required'] && !($def['fixed'] && count($def['values']) === 1)) {
                $errors[] = "Mercado Libre: falta el atributo obligatorio {$id} ({$def['name']}).";
            }
        }

        if ($attributes->has('GTIN') && !isset($given['GTIN']) && !isset($given['EMPTY_GTIN_REASON'])) {
            // El motivo "sin código" es lo habitual en confección propia; se pide declararlo explícitamente.
            $errors[] = 'Mercado Libre: falta GTIN o el motivo EMPTY_GTIN_REASON (si no hay código de barras, usa el valor «El producto no tiene código registrado»).';
        }

        foreach (self::VARIANT_ATTRIBUTES as $needed) {
            $def = $attributes->get($needed);
            if (!$def || !$def['required']) {
                continue;
            }
            $key = $needed === 'COLOR' ? 'color' : 'size';
            foreach ($variants as $i => $v) {
                if (trim((string) ($v[$key] ?? '')) === '') {
                    $errors[] = 'Mercado Libre: la variante ' . ($i + 1) . " no tiene {$key} y {$needed} es obligatorio en esta categoría.";
                }
            }
        }
    }
}
