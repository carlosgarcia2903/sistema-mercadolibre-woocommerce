<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\ProductVariant;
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
            'sort' => ['nullable', Rule::in(['newest', 'name', 'price_asc', 'price_desc'])],
        ]);

        $inStockOnly = (bool) config('site.hide_out_of_stock');
        $variantFilter = fn ($query) => $inStockOnly ? $query->where('stock', '>', 0) : $query;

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
            ->when($f['category'] ?? null, fn ($q, $slug) => $q->whereHas('categories', fn ($c) => $c->where('slug', $slug)->where('is_active', true)))
            ->when($f['size'] ?? null, fn ($q, $v) => $q->whereHas('variants', fn ($w) => $variantFilter($w->where('size', $v))))
            ->when($f['color'] ?? null, fn ($q, $v) => $q->whereHas('variants', fn ($w) => $variantFilter($w->where('color', $v))))
            ->when(isset($f['min_price']), fn ($q) => $q->whereHas('variants', fn ($w) => $variantFilter($w->where('sale_price', '>=', $f['min_price']))))
            ->when(isset($f['max_price']), fn ($q) => $q->whereHas('variants', fn ($w) => $variantFilter($w->where('sale_price', '<=', $f['max_price']))));

        match ($f['sort'] ?? 'newest') {
            'name' => $query->orderBy('name'),
            'price_asc' => $query->orderBy('price_min')->orderBy('name'),
            'price_desc' => $query->orderByDesc('price_min')->orderBy('name'),
            default => $query->orderByDesc('updated_at')->orderByDesc('id'),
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
        $product = $this->catalog->visible()
            ->with(['images', 'categories', 'variants' => fn ($q) => $q->orderBy('sort_order')->orderBy('id')])
            ->where('slug', $slug)
            ->first();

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

    /** Categorías activas para el menú y las páginas de categoría (con cuántos productos visibles tiene cada una). */
    public function categories(): JsonResponse
    {
        $visible = $this->catalog->visible()->pluck('products.id');

        $rows = Category::active()->with('parent')
            ->withCount(['products as product_count' => fn ($q) => $q->whereIn('products.id', $visible)])
            ->orderBy('sort_order')->orderBy('name')->get();

        return response()->json(['data' => $rows->map(fn ($c) => $this->catalog->category($c, (int) $c->product_count))->values()]);
    }

    public function category(string $slug): JsonResponse
    {
        $c = Category::active()->with(['parent', 'children' => fn ($q) => $q->where('is_active', true)])->where('slug', $slug)->first();

        if (!$c) {
            return response()->json(['message' => 'Categoría no encontrada.'], 404);
        }

        $count = $this->catalog->visible()->whereHas('categories', fn ($q) => $q->where('categories.id', $c->id))->count();

        return response()->json(['data' => $this->catalog->category($c, $count) + [
            'children' => $c->children->map(fn ($k) => ['slug' => $k->slug, 'name' => $k->name])->values()->all(),
        ]]);
    }

    /** Para que el sitio arme su sitemap.xml sin paginar todo el catálogo. */
    public function sitemap(): JsonResponse
    {
        return response()->json(['data' => $this->catalog->visible()->orderBy('slug')->get(['id', 'slug', 'updated_at'])
            ->map(fn ($p) => [
                'slug' => $p->slug,
                'canonical_path' => $this->catalog->canonicalPath($p),
                'updated_at' => $p->updated_at->toIso8601String(),
            ])->values()]);
    }
}
