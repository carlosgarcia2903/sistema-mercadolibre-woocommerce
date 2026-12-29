<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Services\Catalog\ImageBank;
use Illuminate\Http\Request;
use Inertia\Inertia;

class ImageBankController extends Controller
{
    protected const PER_PAGE = 48;

    public function __construct(protected ImageBank $bank)
    {
    }

    public function index()
    {
        return Inertia::render('ImageBank/Index');
    }

    /** La usan la pantalla del banco y el selector del editor de productos. */
    public function images(Request $request)
    {
        $f = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'source' => ['nullable', 'in:productos,sitio'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $all = $this->bank->all((string) ($f['q'] ?? ''), (string) ($f['source'] ?? ''));
        $page = (int) ($f['page'] ?? 1);

        return response()->json([
            'data' => $all->forPage($page, self::PER_PAGE)->values(),
            'total' => $all->count(),
            'has_more' => $page * self::PER_PAGE < $all->count(),
        ]);
    }

    public function attach(Request $request, Product $product)
    {
        abort_unless($product->source === Product::SOURCE_CATALOG, 404);

        $data = $request->validate([
            'paths' => ['required', 'array', 'min:1', 'max:20'],
            'paths.*' => ['required', 'string', 'max:255'],
            'color' => ['nullable', 'string', 'max:60'],
        ]);

        $this->bank->copyTo($product, $data['paths'], $data['color'] ?? null);

        return back()->with('success', 'Fotos agregadas desde el banco.');
    }
}
