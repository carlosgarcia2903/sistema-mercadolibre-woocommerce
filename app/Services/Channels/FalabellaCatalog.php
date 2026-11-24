<?php

namespace App\Services\Channels;

use App\Services\FalabellaService;
use Illuminate\Support\Str;

/**
 * Lo que Falabella publica como catálogo (árbol de categorías, atributos por categoría y
 * marcas), normalizado y guardado en caché para no repetir llamadas pesadas: el árbol trae
 * ~2.600 categorías y las marcas pasan de 40.000.
 */
class FalabellaCatalog
{
    // Campos que el publicador completa desde otros datos del producto: no son «atributos» para redactar.
    const BUILDER_FIELDS = [
        'Name', 'Brand', 'Description', 'PrimaryCategory', 'SellerSku', 'ParentSku', 'ProductId',
        'ConditionType', 'PackageHeight', 'PackageWidth', 'PackageLength', 'PackageWeight',
    ];

    public function __construct(
        protected FalabellaService $api,
        protected CatalogCache $cache,
    ) {
    }

    /** @return array<int, array{id: string, attribute_set_id: ?string, name: string, path: string}> hojas (donde sí se puede publicar) */
    public function leaves(): array
    {
        return $this->cache->remember('falabella', 'category', 'leaves', CatalogCache::TTL_CATEGORY_MINUTES, function () {
            $tree = $this->api->getCategoryTree();

            return $this->flatten(data_get($tree, 'SuccessResponse.Body.Categories', []));
        });
    }

    public function leaf(string $categoryId): ?array
    {
        return collect($this->leaves())->firstWhere('id', $categoryId);
    }

    /** Búsqueda por palabras sobre la ruta completa, sin tildes ni mayúsculas. */
    public function search(string $query, int $limit = 5): array
    {
        $words = collect(preg_split('/\s+/', Str::lower(Str::ascii($query))))->filter(fn ($w) => strlen($w) >= 3)->values();
        if ($words->isEmpty()) {
            return [];
        }

        return collect($this->leaves())
            ->map(function ($leaf) use ($words) {
                $haystack = Str::lower(Str::ascii($leaf['path']));
                $leaf['score'] = $words->filter(fn ($w) => str_contains($haystack, $w))->count();

                return $leaf;
            })
            ->filter(fn ($l) => $l['score'] > 0)
            ->sortBy([['score', 'desc'], fn ($a, $b) => strlen($a['path']) <=> strlen($b['path'])])
            ->take($limit)
            ->map(fn ($l) => ['id' => $l['id'], 'name' => $l['name'], 'path' => $l['path']])
            ->values()
            ->all();
    }

    /** Atributos de la categoría en el formato común de los canales. */
    public function attributes(string $categoryId): array
    {
        $raw = $this->cache->remember('falabella', 'attributes', $categoryId, CatalogCache::TTL_ATTRIBUTES_MINUTES, function () use ($categoryId) {
            return $this->asList(data_get($this->api->getCategoryAttributes($categoryId), 'SuccessResponse.Body.Attribute', []));
        });

        return collect($raw)->map(fn ($a) => $this->normalize($a))->values()->all();
    }

    /** Mapa «nombre sin tildes en minúsculas» → marca, para comprobar que una marca existe. */
    public function brandIndex(): array
    {
        return $this->cache->remember('falabella', 'brands', 'index', CatalogCache::TTL_CATEGORY_MINUTES, function () {
            $index = [];
            foreach ($this->asList(data_get($this->api->getBrands(), 'SuccessResponse.Body.Brands', [])) as $row) {
                $brand = $row['Brand'] ?? $row;
                if (!empty($brand['Name'])) {
                    $index[Str::lower(Str::ascii($brand['Name']))] = ['id' => (string) ($brand['BrandId'] ?? ''), 'name' => $brand['Name']];
                }
            }

            return $index;
        });
    }

    public function brand(string $name): ?array
    {
        return $this->brandIndex()[Str::lower(Str::ascii(trim($name)))] ?? null;
    }

    /**
     * Según la documentación: si la categoría tiene un atributo `Variation`, NO admite
     * multivariación (cada talla/color se publica como un producto aparte).
     */
    public function supportsVariations(string $categoryId): bool
    {
        return !collect($this->attributes($categoryId))->contains(fn ($a) => $a['id'] === 'Variation');
    }

    protected function normalize(array $a): array
    {
        $feedName = (string) ($a['FeedName'] ?? $a['Name'] ?? '');
        $input = (string) ($a['InputType'] ?? '');
        $variation = ($a['GroupName'] ?? '') === 'Variation'
            && (string) ($a['IsGlobalAttribute'] ?? '1') === '0'
            && !in_array($feedName, ['SellerSku', 'ParentSku', 'ProductId'], true);

        return [
            'id' => $feedName,
            'name' => (string) ($a['Label'] ?? $feedName),
            'type' => match (true) {
                in_array($input, ['dropdown', 'multiselect'], true) => 'list',
                $input === 'numberfield' => 'number',
                default => 'string',
            },
            'required' => (string) ($a['isMandatory'] ?? '0') === '1',
            'conditional_required' => false,
            'fixed' => false,
            'editable' => !in_array($feedName, self::BUILDER_FIELDS, true),
            'hidden' => in_array($feedName, self::BUILDER_FIELDS, true),
            'allow_variations' => $variation,
            'max_length' => ($a['MaxLength'] ?? '') !== '' ? (int) $a['MaxLength'] : null,
            'values' => collect($this->asList($a['Options']['Option'] ?? $a['Options'] ?? []))
                ->filter(fn ($o) => is_array($o) && !empty($o['Name']))
                ->map(fn ($o) => ['id' => (string) ($o['id'] ?? $o['GlobalIdentifier'] ?? $o['Name']), 'name' => (string) $o['Name']])
                ->values()->all(),
            'hint' => ($hint = trim(Str::before((string) ($a['Description'] ?? ''), '//'))) !== '' ? $hint : null,
        ];
    }

    /** Recorre el árbol (anidado en Children) y devuelve las hojas con su ruta completa. */
    protected function flatten(mixed $node, array $path = []): array
    {
        $out = [];

        foreach ($this->asList($node) as $cat) {
            if (!is_array($cat)) {
                continue;
            }
            if (isset($cat['Category']) && !isset($cat['Name'])) {
                $out = array_merge($out, $this->flatten($cat['Category'], $path));
                continue;
            }

            $here = array_merge($path, [(string) ($cat['Name'] ?? '')]);

            if (!empty($cat['Children'])) {
                $out = array_merge($out, $this->flatten($cat['Children'], $here));
            } else {
                $out[] = [
                    'id' => (string) ($cat['CategoryId'] ?? ''),
                    'attribute_set_id' => isset($cat['AttributeSetId']) ? (string) $cat['AttributeSetId'] : null,
                    'name' => (string) ($cat['Name'] ?? ''),
                    'path' => implode(' > ', $here),
                ];
            }
        }

        return $out;
    }

    /** El JSON de Falabella (convertido desde XML) trae un objeto suelto cuando hay uno solo y lista cuando hay varios. */
    protected function asList(mixed $value): array
    {
        if (!is_array($value) || $value === []) {
            return [];
        }
        if (array_key_exists('Category', $value) && !isset($value['Name'])) {
            $value = $value['Category'];
        }

        return array_is_list($value) ? $value : [$value];
    }
}
