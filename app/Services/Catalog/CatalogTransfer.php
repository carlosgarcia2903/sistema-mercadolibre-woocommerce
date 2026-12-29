<?php

namespace App\Services\Catalog;

use App\Models\Category;
use App\Models\Product;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use ZipArchive;

/**
 * Lleva el catálogo maestro de una instalación a otra (local → producción) en un zip.
 * Los productos y categorías se emparejan por slug: los ids no coinciden entre bases.
 * En el destino nunca se pisa el stock ni el costo de una variante que ya existe.
 */
class CatalogTransfer
{
    private const PRODUCT_FIELDS = ['sku', 'name', 'brand', 'material', 'gender', 'age_group', 'status', 'seo_title', 'seo_description', 'slug', 'attributes', 'description', 'price', 'site_position'];
    private const VARIANT_FIELDS = ['sku', 'ean', 'sale_price', 'wholesale_price', 'sort_order'];
    private const CATEGORY_FIELDS = ['name', 'title', 'slug', 'description', 'seo_title', 'seo_description', 'is_active', 'sort_order', 'banner_path', 'banner_alt'];

    private function disk()
    {
        return Storage::disk(config('catalog.image_disk'));
    }

    /** @return array{products:int, photos:int, missing:array} */
    public function export(string $file): array
    {
        $zip = new ZipArchive;
        if ($zip->open($file, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException("No se pudo crear {$file}");
        }
        $photos = 0;
        $missing = [];
        $addFile = function (?string $path) use ($zip, &$photos, &$missing) {
            if (!$path) {
                return;
            }
            if (!$this->disk()->exists($path)) {
                $missing[] = $path;

                return;
            }
            $zip->addFromString("files/{$path}", $this->disk()->get($path));
            $photos++;
        };

        $categories = Category::with('parent')->get()->map(function (Category $c) use ($addFile) {
            $addFile($c->banner_path);

            return $c->only(self::CATEGORY_FIELDS) + ['parent' => $c->parent?->slug];
        })->all();

        $products = Product::catalog()->where('status', '!=', 'archived')->with('variants', 'images', 'categories')->orderBy('id')->get()
            ->map(function (Product $p) use ($addFile) {
                $p->images->each(fn ($i) => $addFile($i->path));

                return [
                    ...$p->only(self::PRODUCT_FIELDS),
                    'variants' => $p->variants->map->only([...self::VARIANT_FIELDS, 'size', 'color', 'stock', 'cost_price'])->values()->all(),
                    'images' => $p->images->map->only(['path', 'color', 'sort_order', 'alt_text', 'width', 'height'])->values()->all(),
                    'categories' => $p->categories->map(function ($c) use ($p) {
                        $pivot = DB::table('category_product')->where(['category_id' => $c->id, 'product_id' => $p->id])->first();

                        return ['slug' => $c->slug, 'position' => $pivot->position, 'is_featured' => $pivot->is_featured];
                    })->values()->all(),
                ];
            })->all();

        $zip->addFromString('catalog.json', json_encode(['version' => 1, 'categories' => $categories, 'products' => $products], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        $zip->close();

        return ['products' => count($products), 'photos' => $photos, 'missing' => $missing];
    }

    /** Con $dryRun hace todo dentro de la transacción y la revierte, sin tocar archivos. */
    public function import(string $file, bool $dryRun = false): array
    {
        $zip = new ZipArchive;
        if ($zip->open($file) !== true) {
            throw new RuntimeException("No se pudo abrir {$file}");
        }
        $data = json_decode((string) $zip->getFromName('catalog.json'), true);
        if (($data['version'] ?? null) !== 1) {
            throw new RuntimeException('El archivo no es una exportación de catálogo.');
        }
        $report = ['created' => [], 'updated' => [], 'archived' => [], 'extra' => [], 'warnings' => []];
        $obsolete = [];

        $put = function (string $source, string $target) use ($zip, $dryRun, &$report) {
            $content = $zip->getFromName("files/{$source}");
            if ($content === false) {
                $report['warnings'][] = "Falta en el paquete la foto {$source}";
            } elseif (!$dryRun) {
                $this->disk()->put($target, $content);
            }
        };

        DB::beginTransaction();
        try {
            $categories = [];
            foreach ($data['categories'] as $row) {
                if ($row['banner_path']) {
                    $row['banner_path'] = 'site/' . basename($row['banner_path']);
                    $put($row['banner_path'], $row['banner_path']);
                }
                $categories[$row['slug']] = Category::updateOrCreate(['slug' => $row['slug']], array_intersect_key($row, array_flip(self::CATEGORY_FIELDS)));
            }
            foreach ($data['categories'] as $row) {
                $categories[$row['slug']]->update(['parent_id' => $row['parent'] ? $categories[$row['parent']]->id : null]);
            }

            $imported = [];
            foreach ($data['products'] as $row) {
                $product = Product::catalog()->where('slug', $row['slug'])->first();
                $report[$product ? 'updated' : 'created'][] = $row['slug'];
                $product ??= new Product(['source' => Product::SOURCE_CATALOG]);
                // site_position no está en $fillable.
                $product->forceFill(array_intersect_key($row, array_flip(self::PRODUCT_FIELDS)))->save();
                $imported[$product->id] = $row;

                $this->variants($product, $row['variants'], $report);

                $kept = [];
                foreach ($row['images'] as $image) {
                    $path = "catalog/{$product->id}/" . basename($image['path']);
                    $put($image['path'], $path);
                    $kept[] = $product->images()->updateOrCreate(['path' => $path], ['path' => $path] + $image)->id;
                }
                foreach ($product->images()->whereNotIn('id', $kept)->get() as $old) {
                    $obsolete[] = $old->path;
                    $old->delete();
                }

                $product->categories()->sync(collect($row['categories'])->mapWithKeys(fn ($c) => [
                    $categories[$c['slug']]->id => ['position' => $c['position'], 'is_featured' => $c['is_featured']],
                ])->all());
            }

            $this->retire($imported, $report);
            $dryRun ? DB::rollBack() : DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        if (!$dryRun) {
            $this->disk()->delete($obsolete);
        }
        $zip->close();

        return $report;
    }

    private function variants(Product $product, array $rows, array &$report): void
    {
        $kept = [];
        foreach ($rows as $row) {
            $variant = $product->variants()->get()->first(fn ($v) => (string) $v->size === (string) $row['size'] && (string) $v->color === (string) $row['color']);
            if ($variant) {
                $variant->update(array_intersect_key($row, array_flip(self::VARIANT_FIELDS)));
            } else {
                $variant = $product->variants()->create(['color' => (string) $row['color']] + $row);
            }
            $kept[] = $variant->id;
        }
        foreach ($product->variants()->whereNotIn('id', $kept)->get() as $old) {
            $used = $old->stock > 0 || $old->sales()->exists() || $old->listings()->exists()
                || DB::table('stock_links')->where('variant_id', $old->id)->exists();
            if ($used) {
                $report['warnings'][] = "{$product->slug}: la variante {$old->size} {$old->color} no está en el paquete pero tiene datos; se conservó.";
            } else {
                $old->delete();
            }
        }
    }

    /** Archiva en el destino los productos que aquí ya se unieron en otro. */
    private function retire(array $imported, array &$report): void
    {
        $merged = [];
        foreach ($imported as $id => $row) {
            foreach ($row['attributes']['previous_slugs'] ?? [] as $slug) {
                $merged[$slug] = $id;
            }
        }
        $others = Product::catalog()->where('status', '!=', 'archived')->whereNotIn('id', array_keys($imported))->with('variants')->get();
        foreach ($others as $old) {
            if (!isset($merged[$old->slug])) {
                $report['extra'][] = $old->slug;
                continue;
            }
            if ($old->variants->sum('stock') > 0 || $old->variants->whereNotNull('cost_price')->isNotEmpty()) {
                $report['warnings'][] = "{$old->slug} tenía stock o costo y se archivó: revísalo en el producto unido.";
            }
            $old->update(['status' => 'archived', 'attributes' => ['merged_into' => $merged[$old->slug]] + (array) $old->attributes]);
            $report['archived'][] = $old->slug;
        }
    }
}
