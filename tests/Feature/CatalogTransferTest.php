<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Services\Catalog\CatalogTransfer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CatalogTransferTest extends TestCase
{
    use RefreshDatabase;

    private function product(string $slug, array $variants, array $attributes = []): Product
    {
        $p = Product::create(['name' => $slug, 'source' => Product::SOURCE_CATALOG, 'status' => 'active', 'slug' => $slug, 'price' => 0, 'attributes' => $attributes]);
        foreach ($variants as [$color, $price, $stock]) {
            $p->variants()->create(['size' => 'T0', 'color' => $color, 'sale_price' => $price, 'stock' => $stock]);
        }
        Storage::disk('public')->put("catalog/{$p->id}/{$slug}.jpg", $slug);
        $p->images()->create(['path' => "catalog/{$p->id}/{$slug}.jpg", 'sort_order' => 0, 'width' => 800, 'height' => 800]);

        return $p;
    }

    public function test_moves_a_merged_catalog_onto_a_base_with_separate_products(): void
    {
        Storage::fake('public');
        $file = tempnam(sys_get_temp_dir(), 'cat') . '.zip';

        $merged = $this->product('ajuar', [['Blanco', 4990, 0], ['Rosado', 4990, 0]], ['previous_slugs' => ['ajuar-rosado']]);
        $merged->categories()->attach(Category::create(['name' => 'Ajuares', 'slug' => 'ajuares'])->id, ['position' => 3, 'is_featured' => true]);
        app(CatalogTransfer::class)->export($file);

        // «Producción»: los productos siguen separados y hay uno propio.
        Product::query()->delete();
        Category::query()->delete();
        $old = $this->product('ajuar-rosado', [['', 4000, 0]]);
        $own = $this->product('solo-produccion', [['', 1000, 0]]);

        $report = app(CatalogTransfer::class)->import($file, true);
        $this->assertSame(['ajuar'], $report['created']);
        $this->assertSame('active', $old->fresh()->status);
        $this->assertNull(Product::where('slug', 'ajuar')->first());

        $report = app(CatalogTransfer::class)->import($file);
        $this->assertSame(['ajuar-rosado'], $report['archived']);
        $this->assertSame(['solo-produccion'], $report['extra']);
        $this->assertSame('active', $own->fresh()->status);
        $new = Product::where('slug', 'ajuar')->firstOrFail();
        $this->assertSame($new->id, $old->fresh()->attributes['merged_into']);
        $this->assertSame(2, $new->variants()->count());
        $this->assertSame(['ajuares'], $new->categories->pluck('slug')->all());
        Storage::disk('public')->assertExists("catalog/{$new->id}/ajuar.jpg");

        // Repetir conserva el stock cargado en el destino y no duplica nada.
        $new->variants()->first()->update(['stock' => 7, 'sale_price' => 1]);
        app(CatalogTransfer::class)->import($file);
        $this->assertSame(7, $new->variants()->first()->stock);
        $this->assertEquals(4990, $new->variants()->first()->sale_price);
        $this->assertSame(2, $new->variants()->count());
        $this->assertSame(1, $new->images()->count());
        unlink($file);
    }
}
