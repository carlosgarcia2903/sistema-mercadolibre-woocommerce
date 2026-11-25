<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\Product;
use App\Services\Site\SiteContent;
use App\Services\Site\SiteNotifier;
use App\Support\HtmlSanitizer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class CategoriesController extends Controller
{
    public function __construct(protected SiteNotifier $notifier)
    {
    }

    public function index()
    {
        return Inertia::render('Categorias/Index', [
            'categories' => Category::withCount('products')->orderBy('sort_order')->orderBy('name')->get()
                ->map(fn ($c) => $c->only(['id', 'parent_id', 'name', 'title', 'banner_path', 'banner_alt', 'slug', 'description', 'seo_title', 'seo_description', 'is_active', 'sort_order']) + ['products_count' => $c->products_count]),
            'publicPath' => config('site.category_path'),
        ]);
    }

    public function store(Request $request)
    {
        $data = $this->validated($request);
        $data['slug'] = ($data['slug'] ?? null) ?: Category::uniqueSlug($data['name']);
        $this->guardParent($data['parent_id'] ?? null, null);

        $category = Category::create($data + ['sort_order' => (int) Category::max('sort_order') + 1]);

        return $this->saved('Categoría creada.', $category);
    }

    public function update(Request $request, Category $category)
    {
        $data = $this->validated($request, $category);
        $data['slug'] = ($data['slug'] ?? null) ?: $category->slug;
        $this->guardParent($data['parent_id'] ?? null, $category);

        // La URL de una categoría publicada no cambia (rompería enlaces y posicionamiento): hay que ocultarla antes.
        if ($data['slug'] !== $category->slug && $category->is_active && ($data['is_active'] ?? true)) {
            throw ValidationException::withMessages(['slug' => 'Esta categoría está publicada: su URL no puede cambiar. Ocúltala primero si de verdad quieres cambiarla.']);
        }

        $category->update($data);

        return $this->saved('Categoría actualizada.', $category);
    }

    public function destroy(Category $category)
    {
        // Los productos no se borran: solo pierden esta categoría (la tabla puente cae sola); las hijas quedan sueltas.
        $category->delete();

        return $this->saved('Categoría eliminada. Sus productos siguen existiendo.', $category);
    }

    /** Productos de la categoría tal como los ordena el sitio (destacados, orden manual, novedades) para reordenarlos. */
    public function products(Category $category)
    {
        $products = $category->products()->with('images')
            ->orderByDesc('category_product.is_featured')
            ->orderByRaw('category_product.position is null')->orderBy('category_product.position')
            ->orderByDesc('products.updated_at')->get();

        return response()->json(['products' => $products->map(fn (Product $p) => [
            'id' => $p->id, 'name' => $p->name, 'slug' => $p->slug, 'status' => $p->status,
            'photo' => ($i = $p->images->first()) ? '/storage/' . ltrim($i->path, '/') : null,
            'is_featured' => (bool) $p->pivot->is_featured,
        ])->values()]);
    }

    /** Guarda el orden manual (posición en la lista) y los destacados de los productos de la categoría. */
    public function sortProducts(Request $request, Category $category)
    {
        $data = $request->validate([
            'items' => ['required', 'array', 'max:2000'],
            'items.*.id' => ['required', 'integer'],
            'items.*.is_featured' => ['boolean'],
        ]);

        $attached = DB::table('category_product')->where('category_id', $category->id)->pluck('product_id')->all();
        $ids = array_column($data['items'], 'id');
        if (array_diff($ids, $attached) || count($ids) !== count(array_unique($ids))) {
            throw ValidationException::withMessages(['items' => 'La lista incluye productos que no pertenecen a esta categoría.']);
        }

        DB::transaction(function () use ($data, $category) {
            foreach (array_values($data['items']) as $i => $item) {
                DB::table('category_product')->where('category_id', $category->id)->where('product_id', $item['id'])
                    ->update(['position' => $i + 1, 'is_featured' => (bool) ($item['is_featured'] ?? false)]);
            }
        });

        return $this->saved('Orden y destacados guardados.', $category);
    }

    protected function saved(string $message, Category $category)
    {
        $warning = $this->notifier->notify('category.updated', str_replace('{slug}', $category->slug, config('site.category_path')));

        return back()->with('success', $message)->with('warning', $warning);
    }

    protected function validated(Request $request, ?Category $category = null): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'slug' => ['nullable', 'string', 'max:160', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/', Rule::unique('categories', 'slug')->ignore($category?->id)],
            'parent_id' => ['nullable', 'integer', 'exists:categories,id'],
            'title' => ['nullable', 'string', 'max:160'],
            'banner_path' => ['nullable', 'string', 'max:255'],
            'banner_alt' => ['nullable', 'string', 'max:160'],
            'description' => ['nullable', 'string', 'max:20000'],
            'seo_title' => ['nullable', 'string', 'max:255'],
            'seo_description' => ['nullable', 'string', 'max:320'],
            'is_active' => ['boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:100000'],
        ]);

        $data['banner_path'] = SiteContent::mediaPath($data['banner_path'] ?? null, 'banner_path');
        // Con etiquetas se limpia con la lista corta del sitio; el texto plano se deja tal cual.
        if (isset($data['description']) && str_contains($data['description'], '<')) {
            $data['description'] = HtmlSanitizer::clean($data['description']);
        }

        return $data;
    }

    /** Solo dos niveles: una categoría con padre no puede tener hijas, ni ser su propio padre. */
    protected function guardParent(?int $parentId, ?Category $category): void
    {
        if (!$parentId) {
            return;
        }

        $parent = Category::findOrFail($parentId);

        if ($category && ($parent->id === $category->id || $category->children()->exists())) {
            throw ValidationException::withMessages(['parent_id' => 'Una categoría con subcategorías no puede colgar de otra, ni de sí misma.']);
        }
        if ($parent->parent_id) {
            throw ValidationException::withMessages(['parent_id' => 'Solo se permiten dos niveles: elige una categoría principal como padre.']);
        }
    }
}
