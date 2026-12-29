<?php

namespace App\Services\Catalog;

use App\Models\ChannelListing;
use App\Models\Product;
use App\Models\Sale;
use App\Services\ImageService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Une productos que solo se diferencian en el color en uno solo con variantes. El primero se queda con
 * todo (las variantes conservan su id, así ventas y stock no se pierden); los demás quedan archivados y
 * sus direcciones antiguas siguen respondiendo en la API.
 */
class ColorMerger
{
    public function __construct(protected ImageService $images)
    {
    }

    /** @param array<int, array{product_id: int, color: string}> $items en el orden en que se mostrarán los colores */
    public function merge(array $items, string $name): Product
    {
        $colors = collect($items)->mapWithKeys(fn ($i) => [(int) $i['product_id'] => trim($i['color'])]);
        $found = Product::catalog()->with(['variants', 'images', 'categories'])->whereIn('id', $colors->keys())->get()->keyBy('id');

        $this->check($colors->count() >= 2 && $found->count() === $colors->count(), 'Elige al menos dos productos del catálogo.');
        $this->check($colors->filter()->map(fn ($c) => Str::slug($c))->unique()->count() === $colors->count(), 'Cada producto necesita un color distinto.');
        foreach ($found as $p) {
            $this->check($p->variants->isNotEmpty(), "«{$p->name}» no tiene tallas ni precio: complétalo antes de unirlo.");
            $this->check($p->variants->every(fn ($v) => (string) $v->color === ''), "«{$p->name}» ya tiene colores en sus variantes.");
        }

        $this->backup($found->values()->all());

        $main = $found[$colors->keys()->first()];
        $slugs = $found->flatMap(fn ($p) => array_merge([$p->slug], (array) ($p->attributes['previous_slugs'] ?? [])))->filter()->unique()->values()->all();

        DB::transaction(function () use ($colors, $found, $main, $name, $slugs) {
            $order = 0;
            $photo = 0;
            foreach ($colors as $id => $color) {
                $p = $found[$id];
                foreach ($p->variants->sortBy([['sort_order', 'asc'], ['id', 'asc']]) as $v) {
                    $v->update(['product_id' => $main->id, 'color' => $color, 'sort_order' => $order++]);
                }
                foreach ($p->images as $image) {
                    $image->update(['product_id' => $main->id, 'color' => $color, 'sort_order' => $photo++]);
                }
                if ($p->id !== $main->id) {
                    Sale::where('product_id', $p->id)->update(['product_id' => $main->id]);
                    ChannelListing::where('product_id', $p->id)->update(['product_id' => $main->id]);
                    $main->categories()->syncWithoutDetaching($p->categories->pluck('id')->all());
                    $p->update(['status' => 'archived', 'attributes' => array_merge((array) $p->attributes, ['merged_into' => $main->id])]);
                }
            }

            $slug = $base = Str::slug($name) ?: 'producto';
            for ($i = 2; Product::where('slug', $slug)->where('id', '!=', $main->id)->exists(); $i++) {
                $slug = "{$base}-{$i}";
            }

            $main->update([
                'name' => $name,
                'slug' => $slug,
                'seo_title' => null,
                'seo_description' => null,
                'attributes' => array_merge((array) $main->attributes, ['previous_slugs' => array_values(array_diff($slugs, [$slug]))]),
            ]);
        });

        // Fuera de la transacción: renombrar archivos no se puede deshacer con un rollback.
        $main->refresh()->load('images');
        foreach ($main->images as $image) {
            $image->alt_text = null;
            $this->images->setColor($main, $image, $image->color);
        }

        return $main;
    }

    protected function backup(array $products): void
    {
        Storage::disk('local')->put('respaldo-union-colores-' . now()->format('YmdHis') . '-' . $products[0]->id . '.json', json_encode(
            collect($products)->map(fn ($p) => $p->toArray() + ['sale_ids' => Sale::where('product_id', $p->id)->pluck('id')])->all(),
            JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT
        ));
    }

    protected function check(bool $ok, string $message): void
    {
        if (!$ok) {
            throw ValidationException::withMessages(['merge' => $message]);
        }
    }
}
