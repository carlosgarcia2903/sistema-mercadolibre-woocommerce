<?php

namespace App\Http\Controllers;

use App\Models\Category;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class CategoriesController extends Controller
{
    public function index()
    {
        return Inertia::render('Categorias/Index', [
            'categories' => Category::withCount('products')->orderBy('sort_order')->orderBy('name')->get()
                ->map(fn ($c) => $c->only(['id', 'parent_id', 'name', 'slug', 'description', 'seo_title', 'seo_description', 'is_active', 'sort_order']) + ['products_count' => $c->products_count]),
            'publicPath' => config('site.category_path'),
        ]);
    }

    public function store(Request $request)
    {
        $data = $this->validated($request);
        $data['slug'] = ($data['slug'] ?? null) ?: Category::uniqueSlug($data['name']);
        $this->guardParent($data['parent_id'] ?? null, null);

        Category::create($data + ['sort_order' => (int) Category::max('sort_order') + 1]);

        return back()->with('success', 'Categoría creada.');
    }

    public function update(Request $request, Category $category)
    {
        $data = $this->validated($request, $category);
        $data['slug'] = ($data['slug'] ?? null) ?: $category->slug;
        $this->guardParent($data['parent_id'] ?? null, $category);

        $category->update($data);

        return back()->with('success', 'Categoría actualizada.');
    }

    public function destroy(Category $category)
    {
        // Los productos no se borran: solo pierden esta categoría (la tabla puente cae sola); las hijas quedan sueltas.
        $category->delete();

        return back()->with('success', 'Categoría eliminada. Sus productos siguen existiendo.');
    }

    protected function validated(Request $request, ?Category $category = null): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'slug' => ['nullable', 'string', 'max:160', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/', Rule::unique('categories', 'slug')->ignore($category?->id)],
            'parent_id' => ['nullable', 'integer', 'exists:categories,id'],
            'description' => ['nullable', 'string', 'max:5000'],
            'seo_title' => ['nullable', 'string', 'max:255'],
            'seo_description' => ['nullable', 'string', 'max:320'],
            'is_active' => ['boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:100000'],
        ]);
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
