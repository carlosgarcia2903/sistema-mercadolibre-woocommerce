<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\ProductVariant;
use App\Models\SitePage;
use App\Services\Site\SiteCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class SiteCatalogController extends Controller
{
    public function __construct(protected SiteCatalog $catalog)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $max = (int) config('site.max_per_page');

        $f = $request->validate([
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', "max:{$max}"],
            'q' => ['nullable', 'string', 'max:100'],
            'gender' => ['nullable', Rule::in(array_keys(config('catalog.genders')))],
            'age_group' => ['nullable', Rule::in(array_keys(config('catalog.age_groups')))],
            'category' => ['nullable', 'string', 'max:120', 'regex:/^[A-Za-z0-9_%.-]+$/'],
            'size' => ['nullable', 'string', 'max:50'],
            'color' => ['nullable', 'string', 'max:60'],
            'min_price' => ['nullable', 'integer', 'min:0'],
            'max_price' => ['nullable', 'integer', 'min:0'],
            'sort' => ['nullable', Rule::in(['newest', 'name', 'price_asc', 'price_desc', 'featured'])],
        ]);

        $inStockOnly = (bool) config('site.hide_out_of_stock');
        $variantFilter = fn ($query) => $inStockOnly ? $query->where('stock', '>', 0) : $query;

        $category = isset($f['category']) ? Category::active()->where('slug', $f['category'])->first() : null;

        $query = $this->catalog->visible()
            ->with(['images', 'categories', 'variants' => fn ($q) => $q->orderBy('sort_order')->orderBy('id')])
            ->withMin(['variants as price_min' => $variantFilter], 'sale_price')
            ->when($f['q'] ?? null, function ($q, $term) {
                // «!» como escape: funciona igual en MySQL y SQLite y deja % y _ como texto literal.
                $like = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term) . '%';
                $q->where(fn ($w) => $w->whereRaw("name LIKE ? ESCAPE '!'", [$like])->orWhereRaw("brand LIKE ? ESCAPE '!'", [$like]));
            })
            ->when($f['gender'] ?? null, fn ($q, $v) => $q->where('gender', $v))
            ->when($f['age_group'] ?? null, fn ($q, $v) => $q->where('age_group', $v))
            ->when($f['category'] ?? null, fn ($q, $slug) => $q->whereHas('categories', fn ($c) => $c->whereIn('categories.id', $category ? $this->categoryIds($category) : [0])))
            ->when($f['size'] ?? null, fn ($q, $v) => $q->whereHas('variants', fn ($w) => $variantFilter($w->where('size', $v))))
            ->when($f['color'] ?? null, fn ($q, $v) => $q->whereHas('variants', fn ($w) => $variantFilter($w->where('color', $v))))
            ->when(isset($f['min_price']), fn ($q) => $q->whereHas('variants', fn ($w) => $variantFilter($w->where('sale_price', '>=', $f['min_price']))))
            ->when(isset($f['max_price']), fn ($q) => $q->whereHas('variants', fn ($w) => $variantFilter($w->where('sale_price', '<=', $f['max_price']))));

        match ($f['sort'] ?? 'newest') {
            'name' => $query->orderBy('name'),
            'price_asc' => $query->orderBy('price_min')->orderBy('name'),
            'price_desc' => $query->orderByDesc('price_min')->orderBy('name'),
            'featured' => $this->orderFeatured($query, $category),
            // Orden manual del dueño; los que aún no tienen posición (nuevos) van primero.
            default => $query->orderBy('site_position')->orderByDesc('updated_at')->orderByDesc('id'),
        };

        $page = $query->paginate((int) ($f['per_page'] ?? config('site.per_page')));

        return response()->json([
            'data' => $page->getCollection()->map(fn ($p) => $this->catalog->summary($p))->values(),
            'meta' => [
                'page' => $page->currentPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'last_page' => $page->lastPage(),
            ],
        ]);
    }

    public function show(string $slug): JsonResponse
    {
        $with = ['images', 'categories', 'variants' => fn ($q) => $q->orderBy('sort_order')->orderBy('id')];
        // Una dirección antigua (productos unidos por color) devuelve el producto actual; el sitio
        // redirige cuando `data.slug` no es el que pidió.
        $product = $this->catalog->visible()->with($with)->where('slug', $slug)->first()
            ?? $this->catalog->visible()->with($with)->whereJsonContains('attributes->previous_slugs', $slug)->first();

        if (!$product) {
            return response()->json(['message' => 'Producto no encontrado.'], 404);
        }

        return response()->json(['data' => $this->catalog->detail($product)]);
    }

    /** Valores disponibles para armar los filtros del listado. */
    public function facets(): JsonResponse
    {
        $products = $this->catalog->visible()->with(['variants', 'categories'])->get();
        $variants = $products->flatMap->variants
            ->when(config('site.hide_out_of_stock'), fn ($c) => $c->filter(fn (ProductVariant $v) => $v->stock > 0));

        $labelled = fn (array $labels, $values) => collect($values)->filter()->unique()->map(fn ($v) => ['value' => $v, 'label' => $labels[$v] ?? $v])->values();

        return response()->json(['data' => [
            'genders' => $labelled(config('catalog.genders'), $products->pluck('gender')),
            'age_groups' => $labelled(config('catalog.age_groups'), $products->pluck('age_group')),
            'categories' => $products->flatMap(fn ($p) => $this->catalog->categories($p))->unique('slug')->sortBy('name')->map(fn ($c) => ['value' => $c['slug'], 'label' => $c['name']])->values(),
            'sizes' => $variants->pluck('size')->filter()->unique()->values(),
            'colors' => $variants->pluck('color')->filter(fn ($c) => $c !== '')->unique()->values(),
            'price' => [
                'min' => $variants->isEmpty() ? null : (int) round($variants->min('sale_price')),
                'max' => $variants->isEmpty() ? null : (int) round($variants->max('sale_price')),
            ],
        ]]);
    }

    /** Id de la categoría y de sus subcategorías activas (una principal muestra también lo de sus hijas). */
    protected function categoryIds(Category $c): array
    {
        return Category::active()->where('parent_id', $c->id)->pluck('id')->prepend($c->id)->all();
    }

    /**
     * Destacados primero, luego el orden manual (los sin orden al final) y por último las novedades.
     * Con `category` rige el orden de esa categoría; sin ella, basta estar destacado en cualquiera.
     */
    protected function orderFeatured($query, ?Category $category): void
    {
        $scope = $category ? 'cp.category_id = ?' : '1 = 1';
        $bind = $category ? [$category->id] : [];
        $row = "from category_product cp where cp.product_id = products.id and {$scope}";

        $query->orderByRaw("coalesce((select max(cp.is_featured) {$row}), 0) desc", $bind)
            ->orderByRaw("(select min(cp.position) {$row}) is null asc", $bind)
            ->orderByRaw("(select min(cp.position) {$row}) asc", $bind)
            ->orderBy('site_position')
            ->orderByDesc('updated_at')->orderByDesc('id');
    }

    /** Categorías visibles (activas y con productos visibles), en el orden del menú. */
    public function categories(): JsonResponse
    {
        return response()->json(['data' => $this->catalog->visibleCategories()
            ->map(fn ($r) => $this->catalog->category($r['category'], $r['count']))->values()]);
    }

    public function category(string $slug): JsonResponse
    {
        $c = Category::active()->with(['parent', 'children' => fn ($q) => $q->where('is_active', true)])->where('slug', $slug)->first();

        if (!$c) {
            return response()->json(['message' => 'Categoría no encontrada.'], 404);
        }

        $count = $this->catalog->visible()->whereHas('categories', fn ($q) => $q->whereIn('categories.id', $this->categoryIds($c)))->count();

        return response()->json(['data' => $this->catalog->category($c, $count) + [
            'children' => $c->children->map(fn ($k) => ['slug' => $k->slug, 'name' => $k->name])->values()->all(),
        ]]);
    }

    /** Para que el sitio arme su sitemap.xml sin paginar todo el catálogo. */
    public function sitemap(): JsonResponse
    {
        // `data` sigue siendo la lista de productos (no rompe al sitio actual); categorías y páginas van aparte.
        return response()->json([
            'data' => $this->catalog->visible()->orderBy('slug')->get(['id', 'slug', 'updated_at'])
                ->map(fn ($p) => [
                    'slug' => $p->slug,
                    'canonical_path' => $this->catalog->canonicalPath($p),
                    'updated_at' => $p->updated_at->toIso8601String(),
                ])->values(),
            'categories' => $this->catalog->visibleCategories()->map(fn ($r) => [
                'slug' => $r['category']->slug,
                'canonical_path' => str_replace('{slug}', $r['category']->slug, config('site.category_path')),
                'updated_at' => $r['category']->updated_at->toIso8601String(),
            ])->values(),
            'pages' => SitePage::active()->orderBy('slug')->get()->map(fn ($p) => [
                'slug' => $p->slug,
                'canonical_path' => str_replace('{slug}', $p->slug, config('site.page_path')),
                'updated_at' => $p->updated_at->toIso8601String(),
            ])->values(),
        ]);
    }
}
