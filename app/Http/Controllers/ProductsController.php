<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Support\CatalogPresenter;
use Illuminate\Http\Request;
use Inertia\Inertia;

class ProductsController extends Controller
{
    public function index(Request $request)
    {
        $tab = $request->query('tab', 'woocommerce');
        $tab = in_array($tab, ['woocommerce', 'mercadolibre', 'falabella', 'paris'], true) ? $tab : 'woocommerce';

        // «Sitio Web» muestra y edita el catálogo maestro (lo importado de WooCommerce y lo que se publique para
        // el sitio nuevo). Las demás pestañas siguen siendo listas de lo sincronizado desde cada plataforma.
        if ($tab === 'woocommerce') {
            return $this->catalog($request);
        }

        return Inertia::render('Products/Index', [
            'tab' => $tab,
            'catalogMode' => false,
            'products' => Product::query()->where('source', $tab)->orderBy('name')->paginate(20)->withQueryString(),
        ]);
    }

    protected function catalog(Request $request)
    {
        $q = trim((string) $request->query('q', ''));
        $status = in_array($request->query('status'), array_keys(config('catalog.statuses')), true) ? $request->query('status') : null;

        $products = Product::catalog()
            ->with(['images', 'categories', 'variants' => fn ($v) => $v->orderBy('sort_order')->orderBy('id')])
            ->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->where('name', 'like', "%{$q}%")->orWhere('slug', 'like', "%{$q}%")->orWhere('sku', 'like', "%{$q}%")))
            ->when($status, fn ($w) => $w->where('status', $status))
            ->orderBy('site_position')
            ->orderBy('name')
            ->paginate(25)
            ->withQueryString()
            ->through(fn ($p) => CatalogPresenter::product($p));

        return Inertia::render('Products/Index', [
            'tab' => 'woocommerce',
            'catalogMode' => true,
            'products' => $products,
            'filters' => ['q' => $q, 'status' => $status],
            'counts' => Product::catalog()->selectRaw('status, count(*) c')->groupBy('status')->pluck('c', 'status'),
            'categoryOptions' => \App\Models\Category::orderBy('name')->pluck('name'),
            'options' => [
                'genders' => config('catalog.genders'),
                'ageGroups' => config('catalog.age_groups'),
                'statuses' => config('catalog.statuses'),
                'maxImages' => config('catalog.images.max_per_product'),
                'minSide' => config('catalog.images.min_side'),
            ],
        ]);
    }
}
