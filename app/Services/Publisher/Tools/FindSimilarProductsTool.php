<?php

namespace App\Services\Publisher\Tools;

use App\Models\Product;
use App\Models\PublisherConversation;
use App\Services\Publisher\ToolFailure;
use Illuminate\Support\Str;

class FindSimilarProductsTool implements PublisherTool
{
    public function name(): string
    {
        return 'find_similar_products';
    }

    public function definition(): array
    {
        return [
            'name' => $this->name(),
            'description' => 'Busca en el catálogo propio y en lo ya sincronizado productos parecidos (por nombre, marca o SKU). Úsala primero: sirve para no duplicar un producto, reutilizar la marca, el material y los nombres que ya se usan, y ver qué precios y tallas se manejan.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'query' => ['type' => 'string', 'description' => 'Palabras clave del producto (ej. "body algodón").'],
                ],
                'required' => ['query'],
            ],
        ];
    }

    public function run(array $input, PublisherConversation $conversation): array
    {
        $words = collect(preg_split('/\s+/u', Str::lower(trim((string) ($input['query'] ?? '')))))
            ->filter(fn ($w) => mb_strlen($w) >= 3)
            ->take(6)
            ->values();

        if ($words->isEmpty()) {
            throw new ToolFailure('Falta query (al menos una palabra de 3 letras).');
        }

        $candidates = Product::query()
            ->where(function ($q) use ($words) {
                foreach ($words as $w) {
                    $q->orWhere('name', 'like', "%{$w}%")
                        ->orWhere('brand', 'like', "%{$w}%")
                        ->orWhere('sku', 'like', "%{$w}%");
                }
            })
            ->with('variants')
            ->limit(40)
            ->get();

        // Más palabras en común = más parecido (el catálogo mezcla productos de varias fuentes).
        $products = $candidates
            ->sortByDesc(fn (Product $p) => $words->filter(
                fn ($w) => str_contains(Str::lower($p->name . ' ' . $p->brand . ' ' . $p->sku), $w)
            )->count())
            ->take(8)
            ->values();

        return [
            'matches' => $products->map(fn (Product $p) => [
                'name' => $p->name,
                'brand' => $p->brand,
                'material' => $p->material,
                'source' => $p->source,
                'status' => $p->status,
                'sizes' => $p->variants->pluck('size')->filter()->unique()->values()->all(),
                'price_range' => $p->variants->isEmpty() ? null : [
                    (int) $p->variants->min('sale_price'),
                    (int) $p->variants->max('sale_price'),
                ],
            ])->all(),
            'note' => $products->isEmpty() ? 'No hay productos parecidos: es un producto nuevo.' : null,
        ];
    }
}
