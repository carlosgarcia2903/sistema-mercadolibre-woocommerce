<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductVariant;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class CatalogTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Storage::fake('public');
        config(['catalog.image_disk' => 'public']);
        $this->actingAs(User::factory()->create());
    }

    protected function catalogProduct(array $attrs = []): Product
    {
        return Product::create(array_merge([
            'name' => 'Body Algodón',
            'source' => Product::SOURCE_CATALOG,
            'slug' => 'body-algodon',
            'price' => 0,
        ], $attrs));
    }

    public function test_requires_authentication(): void
    {
        auth()->logout();

        $this->get('/catalogo')->assertRedirect('/login');
    }

    public function test_index_lists_only_catalog_products(): void
    {
        $this->catalogProduct();
        Product::create(['name' => 'Poleras POS', 'source' => 'presencial', 'price' => 0]);
        Product::create(['name' => 'Woo', 'source' => 'woocommerce', 'price' => 0]);

        $this->get('/catalogo')->assertInertia(fn (Assert $page) => $page
            ->component('Catalogo/Index')
            ->has('products', 1)
            ->where('products.0.name', 'Body Algodón'));
    }

    public function test_creates_product_as_draft_with_unique_slug(): void
    {
        $this->post('/catalogo/products', ['name' => 'Body Algodón']);
        $this->post('/catalogo/products', ['name' => 'Body Algodón']);

        $products = Product::catalog()->orderBy('id')->get();
        $this->assertCount(2, $products);
        $this->assertSame('draft', $products[0]->status);
        $this->assertSame('body-algodon', $products[0]->slug);
        $this->assertSame('body-algodon-2', $products[1]->slug);
    }

    public function test_updates_product_details(): void
    {
        $p = $this->catalogProduct();

        $this->patch("/catalogo/products/{$p->id}", [
            'name' => 'Body Algodón Orgánico',
            'brand' => 'GYC',
            'gender' => 'unisex',
            'age_group' => 'bebe',
            'status' => 'active',
            'seo_description' => 'Body suave',
        ])->assertSessionHasNoErrors();

        $p->refresh();
        $this->assertSame('GYC', $p->brand);
        $this->assertSame('body-algodon-organico', $p->slug);
    }

    public function test_rejects_invalid_gender(): void
    {
        $p = $this->catalogProduct();

        $this->patch("/catalogo/products/{$p->id}", ['name' => 'X', 'status' => 'active', 'gender' => 'marciano'])
            ->assertSessionHasErrors('gender');
    }

    public function test_cannot_edit_non_catalog_products(): void
    {
        $pos = Product::create(['name' => 'POS', 'source' => 'presencial', 'price' => 0]);

        $this->patch("/catalogo/products/{$pos->id}", ['name' => 'Hack', 'status' => 'active'])->assertNotFound();
        $this->delete("/catalogo/products/{$pos->id}")->assertNotFound();
    }

    public function test_variants_allow_same_size_in_different_colors_but_not_duplicates(): void
    {
        $p = $this->catalogProduct();
        $base = ['size' => '3-6 meses', 'sale_price' => 9990, 'stock' => 4];

        $this->post("/catalogo/products/{$p->id}/variants", $base + ['color' => 'Blanco'])->assertSessionHasNoErrors();
        $this->post("/catalogo/products/{$p->id}/variants", $base + ['color' => 'Celeste'])->assertSessionHasNoErrors();
        $this->post("/catalogo/products/{$p->id}/variants", $base + ['color' => 'Blanco'])->assertSessionHasErrors('size');

        $this->assertSame(2, $p->variants()->count());
        $this->assertSame(8, (int) $p->variants()->sum('stock'));
    }

    public function test_variant_validation(): void
    {
        $p = $this->catalogProduct();

        $this->post("/catalogo/products/{$p->id}/variants", ['sale_price' => 1000, 'stock' => -1])->assertSessionHasErrors('stock');
        $this->post("/catalogo/products/{$p->id}/variants", ['sale_price' => 1000, 'stock' => 1, 'ean' => 'abc'])->assertSessionHasErrors('ean');
    }

    public function test_updates_and_deletes_variant(): void
    {
        $p = $this->catalogProduct();
        $v = $p->variants()->create(['size' => 'M', 'color' => '', 'sale_price' => 5000, 'stock' => 1]);

        $this->patch("/catalogo/variants/{$v->id}", ['size' => 'M', 'color' => 'Rojo', 'sale_price' => 6000, 'stock' => 7])
            ->assertSessionHasNoErrors();

        $v->refresh();
        $this->assertSame('Rojo', $v->color);
        $this->assertSame(7, $v->stock);

        $this->delete("/catalogo/variants/{$v->id}");
        $this->assertDatabaseMissing('product_variants', ['id' => $v->id]);
    }

    public function test_uploads_image_and_normalizes_it_to_jpg(): void
    {
        $p = $this->catalogProduct();

        $this->post("/catalogo/products/{$p->id}/images", [
            'images' => [UploadedFile::fake()->image('foto.png', 800, 600)],
        ])->assertSessionHasNoErrors();

        $image = $p->images()->first();
        $this->assertNotNull($image);
        $this->assertSame([800, 600], [$image->width, $image->height]);
        $this->assertStringEndsWith('.jpg', $image->path);
        Storage::disk('public')->assertExists($image->path);
    }

    public function test_downsizes_images_larger_than_2000px(): void
    {
        $p = $this->catalogProduct();

        $this->post("/catalogo/products/{$p->id}/images", [
            'images' => [UploadedFile::fake()->image('grande.jpg', 2500, 2000)],
        ])->assertSessionHasNoErrors();

        $image = $p->images()->first();
        $this->assertSame(2000, $image->width);
        $this->assertSame(1600, $image->height);
    }

    public function test_rejects_images_below_minimum_size(): void
    {
        $p = $this->catalogProduct();

        $this->post("/catalogo/products/{$p->id}/images", [
            'images' => [UploadedFile::fake()->image('chica.jpg', 300, 300)],
        ])->assertSessionHasErrors('images');

        $this->assertSame(0, $p->images()->count());
    }

    public function test_rejects_non_images(): void
    {
        $p = $this->catalogProduct();

        $this->post("/catalogo/products/{$p->id}/images", [
            'images' => [UploadedFile::fake()->createWithContent('x.jpg', 'esto no es una imagen')],
        ])->assertSessionHasErrors('images');
    }

    public function test_enforces_max_images_per_product(): void
    {
        config(['catalog.images.max_per_product' => 2]);
        $p = $this->catalogProduct();

        $this->post("/catalogo/products/{$p->id}/images", [
            'images' => [
                UploadedFile::fake()->image('a.jpg', 600, 600),
                UploadedFile::fake()->image('b.jpg', 600, 600),
                UploadedFile::fake()->image('c.jpg', 600, 600),
            ],
        ])->assertSessionHasErrors('images');

        $this->assertSame(2, $p->images()->count());
    }

    public function test_reorders_and_deletes_images(): void
    {
        $p = $this->catalogProduct();
        foreach (['a', 'b'] as $n) {
            $this->post("/catalogo/products/{$p->id}/images", ['images' => [UploadedFile::fake()->image("$n.jpg", 600, 600)]]);
        }
        [$first, $second] = $p->images()->get()->all();

        $this->post("/catalogo/products/{$p->id}/images/reorder", ['image_ids' => [$second->id, $first->id]])
            ->assertSessionHasNoErrors();
        $this->assertSame($second->id, $p->images()->first()->id);

        $this->post("/catalogo/products/{$p->id}/images/reorder", ['image_ids' => [$second->id]])->assertStatus(422);

        $path = $second->path;
        $this->delete("/catalogo/images/{$second->id}");
        $this->assertDatabaseMissing('product_images', ['id' => $second->id]);
        Storage::disk('public')->assertMissing($path);
    }

    public function test_deleting_product_removes_its_images_and_variants(): void
    {
        $p = $this->catalogProduct();
        $this->post("/catalogo/products/{$p->id}/images", ['images' => [UploadedFile::fake()->image('a.jpg', 600, 600)]]);
        $p->variants()->create(['size' => 'S', 'color' => '', 'sale_price' => 1, 'stock' => 1]);
        $path = $p->images()->first()->path;

        $this->delete("/catalogo/products/{$p->id}");

        $this->assertDatabaseMissing('products', ['id' => $p->id]);
        $this->assertSame(0, ProductImage::count());
        $this->assertSame(0, ProductVariant::count());
        Storage::disk('public')->assertMissing($path);
    }

    // ---- Regresiones del POS tras cambiar la clave única de variantes ----

    public function test_database_still_blocks_duplicate_size_without_color(): void
    {
        $p = Product::create(['name' => 'Polera', 'source' => 'presencial', 'price' => 0]);
        $p->variants()->create(['size' => 'M', 'sale_price' => 5000]);

        $this->expectException(QueryException::class);
        $p->variants()->create(['size' => 'M', 'sale_price' => 6000]);
    }

    public function test_pos_variant_creation_and_checkout_still_work(): void
    {
        $p = Product::create(['name' => 'Polera', 'source' => 'presencial', 'price' => 0]);

        $this->post("/pos/products/{$p->id}/variants", ['size' => 'M', 'sale_price' => 5000, 'wholesale_price' => 4000])
            ->assertSessionHasNoErrors();
        $variant = $p->variants()->first();
        $this->assertSame('', $variant->color);

        $this->post('/pos/checkout', ['items' => [['variant_id' => $variant->id, 'quantity' => 3]]])
            ->assertSessionHasNoErrors();

        $order = Order::where('platform', 'presencial')->first();
        $this->assertNotNull($order);
        $this->assertEquals(12000, $order->total);
    }
}
