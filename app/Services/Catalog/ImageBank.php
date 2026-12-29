<?php

namespace App\Services\Catalog;

use App\Models\Product;
use App\Models\ProductImage;
use App\Services\ImageService;
use App\Support\CatalogPresenter;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Todas las fotos que ya están en el sistema (productos y sitio web), para reutilizarlas. */
class ImageBank
{
    public function __construct(protected ImageService $images)
    {
    }

    /** @return Collection<int, array{path: string, url: string, name: string, color: ?string, source: string}> */
    public function all(string $search = '', string $source = ''): Collection
    {
        $products = ProductImage::with('product')->latest('id')->get()
            ->filter(fn ($i) => $i->product)
            ->map(fn ($i) => [
                'path' => $i->path,
                'url' => CatalogPresenter::photo($i),
                'name' => $i->product->name,
                'color' => $i->color,
                'source' => 'productos',
            ]);

        $site = collect($this->images->disk()->files('site'))
            ->filter(fn ($p) => Str::endsWith($p, '.jpg'))
            ->map(fn ($p) => [
                'path' => $p,
                'url' => CatalogPresenter::photo((object) ['path' => $p]),
                'name' => 'Imagen del sitio (portada, banner…)',
                'color' => null,
                'source' => 'sitio',
            ]);

        $words = array_filter(explode(' ', Str::lower(Str::ascii($search))));

        return $products->concat($site)
            ->when($source !== '', fn ($c) => $c->where('source', $source))
            ->filter(function ($item) use ($words) {
                $text = Str::lower(Str::ascii($item['name'] . ' ' . $item['color']));

                return collect($words)->every(fn ($w) => str_contains($text, $w));
            })
            ->unique('path')->values();
    }

    /** Copia fotos del banco a un producto: cada uno tiene su archivo, así borrar uno no afecta al otro. */
    public function copyTo(Product $product, array $paths, ?string $color): void
    {
        $known = $this->all()->pluck('path')->flip();

        foreach ($paths as $path) {
            if (!$known->has($path)) {
                throw ValidationException::withMessages(['images' => 'Una de las imágenes ya no está en el banco.']);
            }
            $image = $this->images->adoptChatImage($product, $path);
            if ($color) {
                $this->images->setColor($product, $image, $color);
            }
        }
    }
}
