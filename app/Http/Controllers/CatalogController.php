<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductVariant;
use App\Services\ImageService;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class CatalogController extends Controller
{
    public function __construct(protected ImageService $images)
    {
    }

    public function index(Request $request)
    {
        $search = trim((string) $request->query('q', ''));

        $products = Product::query()
            ->catalog()
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w
                ->where('name', 'like', "%{$search}%")
                ->orWhere('brand', 'like', "%{$search}%")
                ->orWhere('sku', 'like', "%{$search}%")))
            ->with(['images', 'variants' => fn ($q) => $q->orderBy('sort_order')->orderBy('id')])
            ->orderBy('name')
            ->get()
            ->map(fn ($p) => $this->serialize($p));

        return Inertia::render('Catalogo/Index', [
            'products' => $products,
            'search' => $search,
            'options' => [
                'genders' => config('catalog.genders'),
                'ageGroups' => config('catalog.age_groups'),
                'statuses' => config('catalog.statuses'),
                'maxImages' => config('catalog.images.max_per_product'),
                'minSide' => config('catalog.images.min_side'),
            ],
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:255']]);

        Product::create([
            'name' => $data['name'],
            'source' => Product::SOURCE_CATALOG,
            'status' => 'draft',
            'slug' => $this->uniqueSlug($data['name']),
            'price' => 0,
        ]);

        return back()->with('success', 'Producto creado como borrador.');
    }

    public function update(Request $request, Product $product)
    {
        $this->ensureCatalog($product);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'brand' => ['nullable', 'string', 'max:120'],
            'material' => ['nullable', 'string', 'max:255'],
            'gender' => ['nullable', Rule::in(array_keys(config('catalog.genders')))],
            'age_group' => ['nullable', Rule::in(array_keys(config('catalog.age_groups')))],
            'status' => ['required', Rule::in(array_keys(config('catalog.statuses')))],
            'description' => ['nullable', 'string', 'max:50000'],
            'seo_title' => ['nullable', 'string', 'max:255'],
            'seo_description' => ['nullable', 'string', 'max:320'],
            'slug' => ['nullable', 'string', 'max:255', 'alpha_dash', Rule::unique('products', 'slug')->ignore($product->id)],
            'sku' => ['nullable', 'string', 'max:100'],
        ]);

        $data['slug'] = ($data['slug'] ?? null) ?: $this->uniqueSlug($data['name'], $product->id);

        $product->update($data);

        return back()->with('success', 'Producto actualizado.');
    }

    public function destroy(Product $product)
    {
        $this->ensureCatalog($product);

        $this->images->deleteAll($product);
        $product->delete();

        return back()->with('success', 'Producto eliminado.');
    }

    public function storeImages(Request $request, Product $product)
    {
        $this->ensureCatalog($product);

        $request->validate([
            'images' => ['required', 'array', 'min:1'],
            'images.*' => ['file', 'max:' . config('catalog.images.max_kb')],
        ]);

        foreach ($request->file('images') as $file) {
            $this->images->store($product, $file);
        }

        return back()->with('success', 'Fotos subidas.');
    }

    public function reorderImages(Request $request, Product $product)
    {
        $this->ensureCatalog($product);

        $data = $request->validate([
            'image_ids' => ['required', 'array'],
            'image_ids.*' => ['integer'],
        ]);

        $ids = $product->images()->pluck('id')->sort()->values()->all();
        abort_unless(collect($data['image_ids'])->sort()->values()->all() === $ids, 422);

        foreach ($data['image_ids'] as $index => $id) {
            ProductImage::where('id', $id)->update(['sort_order' => $index]);
        }

        return back()->with('success', 'Orden de fotos actualizado.');
    }

    public function updateImage(Request $request, ProductImage $image)
    {
        $this->ensureCatalog($image->product);

        $data = $request->validate(['alt_text' => ['nullable', 'string', 'max:255']]);
        $image->update(['alt_text' => $data['alt_text'] ?: null]);

        return back();
    }

    public function destroyImage(ProductImage $image)
    {
        $this->ensureCatalog($image->product);

        $this->images->delete($image);

        return back()->with('success', 'Foto eliminada.');
    }

    public function storeVariant(Request $request, Product $product)
    {
        $this->ensureCatalog($product);

        $data = $this->validateVariant($request, $product);
        $data['sort_order'] = (int) $product->variants()->max('sort_order') + 1;

        $product->variants()->create($data);

        return back()->with('success', 'Variante agregada.');
    }

    public function updateVariant(Request $request, ProductVariant $variant)
    {
        $this->ensureCatalog($variant->product);

        $variant->update($this->validateVariant($request, $variant->product, $variant));

        return back()->with('success', 'Variante actualizada.');
    }

    public function destroyVariant(ProductVariant $variant)
    {
        $this->ensureCatalog($variant->product);

        $variant->delete();

        return back()->with('success', 'Variante eliminada.');
    }

    protected function validateVariant(Request $request, Product $product, ?ProductVariant $variant = null): array
    {
        $data = $request->validate([
            'size' => ['nullable', 'string', 'max:50'],
            'color' => ['nullable', 'string', 'max:60'],
            'sku' => ['nullable', 'string', 'max:100'],
            'ean' => ['nullable', 'string', 'max:20', 'regex:/^\d{8,14}$/'],
            'sale_price' => ['required', 'numeric', 'min:0'],
            'stock' => ['required', 'integer', 'min:0'],
        ], ['ean.regex' => 'El código de barras debe tener entre 8 y 14 dígitos.']);

        $data['size'] = ($data['size'] ?? null) ?: null;
        $data['color'] = trim((string) ($data['color'] ?? ''));
        $data['sku'] = ($data['sku'] ?? null) ?: null;
        $data['ean'] = ($data['ean'] ?? null) ?: null;

        $duplicate = $product->variants()
            ->when($variant, fn ($q) => $q->where('id', '!=', $variant->id))
            ->where('size', $data['size'])
            ->where('color', $data['color'])
            ->exists();

        if ($duplicate) {
            abort(back()->withErrors(['size' => 'Ya existe una variante con esa talla y color.'])->withInput());
        }

        return $data;
    }

    protected function uniqueSlug(string $name, ?int $ignoreId = null): string
    {
        $base = Str::slug($name) ?: 'producto';
        $slug = $base;
        $i = 2;

        while (Product::where('slug', $slug)->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))->exists()) {
            $slug = $base . '-' . $i++;
        }

        return $slug;
    }

    protected function ensureCatalog(Product $product): void
    {
        abort_unless($product->source === Product::SOURCE_CATALOG, 404);
    }

    protected function serialize(Product $p): array
    {
        return [
            'id' => $p->id,
            'name' => $p->name,
            'brand' => $p->brand,
            'material' => $p->material,
            'gender' => $p->gender,
            'age_group' => $p->age_group,
            'status' => $p->status,
            'description' => $p->description,
            'seo_title' => $p->seo_title,
            'seo_description' => $p->seo_description,
            'slug' => $p->slug,
            'sku' => $p->sku,
            'stock' => (int) $p->variants->sum('stock'),
            'cover_url' => $p->images->first()?->url(),
            'images' => $p->images->map(fn ($i) => [
                'id' => $i->id,
                'url' => $i->url(),
                'alt_text' => $i->alt_text,
                'width' => $i->width,
                'height' => $i->height,
            ])->values(),
            'variants' => $p->variants->map(fn ($v) => [
                'id' => $v->id,
                'size' => $v->size,
                'color' => $v->color,
                'sku' => $v->sku,
                'ean' => $v->ean,
                'sale_price' => (float) $v->sale_price,
                'stock' => (int) $v->stock,
            ])->values(),
        ];
    }
}
