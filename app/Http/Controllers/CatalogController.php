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
            ->with(['images', 'categories', 'variants' => fn ($q) => $q->orderBy('sort_order')->orderBy('id')])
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
            'description_html' => ['nullable', 'string', 'max:100000'],
            'focus_keyword' => ['nullable', 'string', 'max:120'],
            'bullets' => ['nullable', 'array', 'max:12'],
            'bullets.*' => ['nullable', 'string', 'max:200'],
            'faq' => ['nullable', 'array', 'max:12'],
            'faq.*.question' => ['nullable', 'string', 'max:300'],
            'faq.*.answer' => ['nullable', 'string', 'max:2000'],
            'categories' => ['nullable', 'array', 'max:12'],
            'categories.*.name' => ['required', 'string', 'max:80'],
            'categories.*.slug' => ['nullable', 'string', 'max:120'],
        ]);

        $data['slug'] = ($data['slug'] ?? null) ?: $this->uniqueSlug($data['name'], $product->id);

        $product->update(array_merge(
            \Illuminate\Support\Arr::except($data, ['description_html', 'focus_keyword', 'bullets', 'faq', 'categories']),
            ['attributes' => $this->mergedAttributes($product, $request)],
        ));

        if ($request->has('categories')) {
            // Si el nombre ya existe se reutiliza; si no, se crea la categoría (se afina luego en Categorías).
            $product->categories()->sync(collect($request->input('categories') ?? [])
                ->map(fn ($c) => \App\Models\Category::resolve($c['name'], $c['slug'] ?? null)->id)->unique()->all());
        }

        return back()->with('success', 'Producto actualizado.');
    }

    /** Activar / desactivar / archivar sin pasar por el formulario completo. */
    public function status(Request $request, Product $product)
    {
        $this->ensureCatalog($product);

        $data = $request->validate(['status' => ['required', Rule::in(array_keys(config('catalog.statuses')))]]);
        $product->update($data);

        return back()->with('success', match ($data['status']) {
            'active' => 'Producto activado: ya puede verse en el sitio.',
            'draft' => 'Producto desactivado (borrador): deja de verse en el sitio.',
            default => 'Producto archivado.',
        });
    }

    /** El contenido propio del sitio vive en `attributes`; solo se toca lo que llegó en la petición. */
    protected function mergedAttributes(Product $product, Request $request): array
    {
        $attrs = (array) $product->attributes;

        $site = (array) ($attrs['site'] ?? []);
        if ($request->has('description_html')) {
            $html = \App\Support\HtmlSanitizer::clean($request->input('description_html'));
            $site['description_html'] = trim(strip_tags($html)) === '' ? null : $html;
        }
        if ($request->has('focus_keyword')) {
            $site['focus_keyword'] = trim((string) $request->input('focus_keyword')) ?: null;
        }
        if ($request->has('bullets')) {
            $site['bullets'] = collect($request->input('bullets') ?? [])->map(fn ($b) => trim((string) $b))->filter()->values()->all();
        }
        if ($request->has('faq')) {
            $site['faq'] = collect($request->input('faq') ?? [])
                ->map(fn ($f) => ['question' => trim((string) ($f['question'] ?? '')), 'answer' => trim((string) ($f['answer'] ?? ''))])
                ->filter(fn ($f) => $f['question'] !== '' && $f['answer'] !== '')->values()->all();
        }
        $attrs['site'] = array_filter($site, fn ($v) => $v !== null && $v !== [] && $v !== '');

        return $attrs;
    }

    public function destroy(Product $product)
    {
        $this->ensureCatalog($product);

        $this->images->deleteAll($product);
        $product->delete();

        return back()->with('success', 'Producto eliminado.');
    }

    /** Copia como borrador: mismas tallas, colores, precios, categorías y fotos; sin stock ni códigos. */
    public function duplicate(Product $product)
    {
        $this->ensureCatalog($product);

        $name = Str::limit($product->name, 240, '') . ' (copia)';
        $copy = $product->replicate(['slug', 'sku', 'site_position', 'source_id']);
        $copy->fill([
            'name' => $name,
            'slug' => $this->uniqueSlug($name),
            'status' => 'draft',
            // Nada que la ligue al original: origen de WooCommerce, direcciones antiguas o unión de colores.
            'attributes' => \Illuminate\Support\Arr::except((array) $product->attributes, ['woocommerce', 'previous_slugs', 'merged_into']),
        ])->save();

        foreach ($product->variants()->orderBy('sort_order')->orderBy('id')->get() as $v) {
            $copy->variants()->create($v->only(['size', 'color', 'sort_order', 'sale_price', 'wholesale_price', 'cost_price']) + ['stock' => 0]);
        }

        foreach ($product->images()->get() as $image) {
            // Cada producto con su propio archivo: borrar una foto en uno no afecta al otro.
            $path = "catalog/{$copy->id}/" . Str::uuid() . '.jpg';
            if ($this->images->disk()->exists($image->path) && $this->images->disk()->copy($image->path, $path)) {
                $copy->images()->create(['path' => $path, 'color' => $image->color, 'sort_order' => $image->sort_order, 'width' => $image->width, 'height' => $image->height]);
            }
        }

        $copy->categories()->sync($product->categories()->pluck('categories.id')->all());

        return back()->with('success', "Se creó «{$copy->name}» como borrador y sin stock.");
    }

    /** Todos los productos no archivados en el orden del sitio, para arrastrarlos. */
    public function positions()
    {
        return response()->json(['data' => Product::catalog()->where('status', '!=', 'archived')->with('images')
            ->orderBy('site_position')->orderByDesc('updated_at')->orderByDesc('id')->get()
            ->map(fn ($p) => [
                'id' => $p->id,
                'name' => $p->name,
                'status' => $p->status,
                'cover' => ($i = $p->images->first()) ? \App\Support\CatalogPresenter::photo($i) : null,
            ])]);
    }

    public function savePositions(Request $request)
    {
        $data = $request->validate(['ids' => ['required', 'array', 'min:1'], 'ids.*' => ['integer', 'distinct']]);

        \Illuminate\Support\Facades\DB::transaction(function () use ($data) {
            foreach ($data['ids'] as $index => $id) {
                // Sin Eloquent: reordenar no debe cambiar `updated_at`.
                \Illuminate\Support\Facades\DB::table('products')->where('id', $id)
                    ->where('source', Product::SOURCE_CATALOG)->update(['site_position' => $index + 1]);
            }
        });

        return back()->with('success', 'Orden guardado. En la tienda puede tardar unos 5 minutos en verse.');
    }

    /** Elimina varios productos seleccionados en la lista. */
    public function destroyMany(Request $request)
    {
        $data = $request->validate(['ids' => ['required', 'array', 'min:1', 'max:100'], 'ids.*' => ['integer']]);
        $products = Product::catalog()->with('images')->whereIn('id', $data['ids'])->get();

        foreach ($products as $product) {
            $this->images->deleteAll($product);
            $product->delete();
        }

        return back()->with('success', $products->count() === 1 ? 'Producto eliminado.' : "{$products->count()} productos eliminados.");
    }

    public function storeImages(Request $request, Product $product)
    {
        $this->ensureCatalog($product);

        $request->validate([
            'images' => ['required', 'array', 'min:1'],
            'images.*' => ['file', 'max:' . config('catalog.images.max_kb')],
            'color' => ['nullable', 'string', 'max:60'],
        ]);

        foreach ($request->file('images') as $file) {
            $this->images->store($product, $file, $request->input('color') ?: null);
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

        $data = $request->validate([
            'alt_text' => ['nullable', 'string', 'max:255'],
            'color' => ['nullable', 'string', 'max:60'],
        ]);
        if ($request->has('alt_text')) {
            $image->update(['alt_text' => $data['alt_text'] ?: null]);
        }
        if ($request->has('color')) {
            $this->images->setColor($image->product, $image, $data['color'] ?: null);
        }

        return back();
    }

    public function destroyImage(ProductImage $image)
    {
        $this->ensureCatalog($image->product);

        $this->images->delete($image);

        return back()->with('success', 'Foto eliminada.');
    }

    /** Tono del puntito de un color en este producto. */
    public function colorHex(Request $request, Product $product)
    {
        $this->ensureCatalog($product);

        $data = $request->validate([
            'color' => ['required', 'string', 'max:60'],
            'hex' => ['required', 'regex:/^#[0-9a-fA-F]{6}$/'],
        ]);
        $attrs = (array) $product->attributes;
        $attrs['colors'][Str::slug($data['color'])] = strtoupper($data['hex']);
        $product->update(['attributes' => $attrs]);

        return back()->with('success', 'Tono actualizado.');
    }

    /** Agrega un color con las mismas tallas y precios del producto, sin stock. */
    public function storeColor(Request $request, Product $product)
    {
        $this->ensureCatalog($product);

        $color = trim((string) $request->validate(['color' => ['required', 'string', 'max:60']])['color']);
        $variants = $product->variants()->orderBy('sort_order')->orderBy('id')->get();

        if ($variants->contains(fn ($v) => Str::slug($v->color) === Str::slug($color))) {
            return back()->withErrors(['size' => 'Ese color ya existe.']);
        }
        if ($variants->isEmpty()) {
            return back()->withErrors(['size' => 'Primero agrega una talla con su precio.']);
        }

        $order = (int) $variants->max('sort_order');
        foreach ($variants->unique('size') as $v) {
            $product->variants()->create(['size' => $v->size, 'color' => $color, 'sale_price' => $v->sale_price, 'stock' => 0, 'sort_order' => ++$order]);
        }

        return back()->with('success', "Color {$color} agregado. Carga su stock y sus fotos.");
    }

    public function mergeColors(Request $request, \App\Services\Catalog\ColorMerger $merger)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'items' => ['required', 'array', 'min:2', 'max:40'],
            'items.*.product_id' => ['required', 'integer', 'distinct'],
            'items.*.color' => ['required', 'string', 'max:60'],
        ]);

        $product = $merger->merge($data['items'], $data['name']);

        return back()->with('success', "Productos unidos en «{$product->name}». Revisa su descripción: aún puede nombrar un solo color.");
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
        return \App\Support\CatalogPresenter::product($p);
    }
}
