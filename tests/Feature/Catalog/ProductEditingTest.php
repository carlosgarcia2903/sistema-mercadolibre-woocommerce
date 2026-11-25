<?php

namespace Tests\Feature\Catalog;

use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ProductEditingTest extends TestCase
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

    protected function imported(array $over = []): Product
    {
        $p = Product::create($over + [
            'name' => 'Ajuar Gris', 'source' => 'catalogo', 'slug' => 'ajuar-gris-5-piezas', 'status' => 'draft', 'price' => 0,
            'attributes' => [
                'site' => ['description_html' => '<p>Original</p>', 'focus_keyword' => 'ajuar gris', 'x_otra_clave' => 'se conserva'],
                'woocommerce' => ['id' => 9635, 'permalink' => 'https://tienda.test/producto/ajuar-gris-5-piezas/', 'status' => 'publish', 'stock_status' => 'instock', 'tags' => ['algodón'], 'imported_at' => '2026-11-24T10:00:00-03:00'],
            ],
        ]);
        $p->categories()->attach(Category::firstOrCreate(['slug' => 'ajuares'], ['name' => 'AJUARES'])->id);
        $p->variants()->create(['size' => 'Talla 1', 'color' => '', 'sale_price' => 4990, 'stock' => 3]);
        $p->variants()->create(['size' => 'Talla 2', 'color' => '', 'sale_price' => 5990, 'stock' => 0]);

        return $p;
    }

    public function test_the_site_tab_lists_the_catalog_with_everything_that_was_imported(): void
    {
        $p = $this->imported();
        Product::create(['name' => 'Viejo de Woo', 'source' => 'woocommerce', 'price' => 1]);     // lo sincronizado de ventas no es el catálogo

        $this->get('/products')->assertInertia(fn (Assert $page) => $page
            ->where('catalogMode', true)
            ->has('products.data', 1)
            ->where('products.data.0.id', $p->id)
            ->where('products.data.0.price_from', 4990)
            ->where('products.data.0.price_to', 5990)
            ->where('products.data.0.stock', 3)
            ->where('products.data.0.categories.0.name', 'AJUARES')
            ->where('products.data.0.description_html', '<p>Original</p>')
            ->where('products.data.0.focus_keyword', 'ajuar gris')
            ->where('products.data.0.woo.id', 9635)
            ->where('products.data.0.woo.permalink', 'https://tienda.test/producto/ajuar-gris-5-piezas/')
            ->where('counts.draft', 1)
            ->where('categoryOptions', ['AJUARES'])
            ->etc());
    }

    public function test_search_and_status_filters(): void
    {
        $this->imported();
        $this->imported(['name' => 'Body Rojo', 'slug' => 'body-rojo', 'status' => 'active']);

        $this->get('/products?q=rojo')->assertInertia(fn (Assert $p) => $p->has('products.data', 1)->where('products.data.0.slug', 'body-rojo')->etc());
        $this->get('/products?status=draft')->assertInertia(fn (Assert $p) => $p->has('products.data', 1)->where('products.data.0.slug', 'ajuar-gris-5-piezas')->etc());
        $this->get('/products?status=cualquiera')->assertInertia(fn (Assert $p) => $p->has('products.data', 2)->etc());
    }

    public function test_the_other_tabs_still_list_what_each_platform_synced(): void
    {
        Product::create(['name' => 'De Falabella', 'source' => 'falabella', 'price' => 1]);
        Product::create(['name' => 'De ML', 'source' => 'mercadolibre', 'price' => 1]);

        $this->get('/products?tab=falabella')->assertInertia(fn (Assert $p) => $p->where('catalogMode', false)->has('products.data', 1)->where('products.data.0.name', 'De Falabella')->etc());
    }

    public function test_editing_site_content_categories_and_seo(): void
    {
        $p = $this->imported();

        $this->patch("/catalogo/products/{$p->id}", [
            'name' => 'Ajuar Gris Editado', 'status' => 'draft', 'slug' => 'ajuar-gris-5-piezas', 'seo_title' => 'Nuevo título',
            'focus_keyword' => 'ajuar bebé gris',
            'description_html' => '<h2>Titulo</h2><p onclick="x()">Suave</p><script>alert(1)</script>',
            'bullets' => ['Cierre fácil', '   ', 'Algodón'],
            'faq' => [['question' => '¿Se lava?', 'answer' => 'Sí'], ['question' => 'vacía', 'answer' => '']],
            'categories' => [['name' => 'AJUARES', 'slug' => 'ajuares'], ['name' => 'Pijama Bebé'], ['name' => 'ajuares']],
        ])->assertSessionHasNoErrors();

        $p->refresh();
        $this->assertSame(['Ajuar Gris Editado', 'Nuevo título'], [$p->name, $p->seo_title]);
        $site = $p->attributes['site'];
        $this->assertSame('ajuar bebé gris', $site['focus_keyword']);
        $this->assertStringContainsString('<p>Suave</p>', $site['description_html']);
        $this->assertStringNotContainsString('script', $site['description_html']);
        $this->assertStringNotContainsString('onclick', $site['description_html']);
        $this->assertSame(['Cierre fácil', 'Algodón'], $site['bullets']);
        $this->assertSame([['question' => '¿Se lava?', 'answer' => 'Sí']], $site['faq']);
        $this->assertSame(['ajuares', 'pijama-bebe'], $p->categories->pluck('slug')->all());          // «ajuares» repetida no duplica; «Pijama Bebé» se crea
        $this->assertSame('Pijama Bebé', Category::where('slug', 'pijama-bebe')->value('name'));
        $this->assertSame('se conserva', $site['x_otra_clave']);                                       // lo que no se editó no se pierde
        $this->assertSame(9635, $p->attributes['woocommerce']['id']);
    }

    public function test_saving_the_basic_form_does_not_touch_site_content_or_categories(): void
    {
        $p = $this->imported();

        $this->patch("/catalogo/products/{$p->id}", ['name' => 'Solo nombre', 'status' => 'draft', 'slug' => 'ajuar-gris-5-piezas'])->assertSessionHasNoErrors();

        $p->refresh();
        $this->assertSame('<p>Original</p>', $p->attributes['site']['description_html']);
        $this->assertSame(['AJUARES'], $p->categories->pluck('name')->all());
    }

    public function test_emptying_the_html_removes_it_and_categories_can_be_cleared(): void
    {
        $p = $this->imported();

        $this->patch("/catalogo/products/{$p->id}", ['name' => 'X', 'status' => 'draft', 'slug' => 'ajuar-gris-5-piezas', 'description_html' => '<p> </p>', 'categories' => []])->assertSessionHasNoErrors();

        $p->refresh();
        $this->assertArrayNotHasKey('description_html', $p->attributes['site']);
        $this->assertSame(0, $p->categories()->count());
        $this->assertSame(1, Category::count());                                                   // la categoría sigue existiendo, solo se desligó
    }

    public function test_activate_and_deactivate_change_what_the_site_api_shows(): void
    {
        config(['site.api_token' => 'tok', 'site.hide_out_of_stock' => false]);
        $p = $this->imported();
        $h = ['Authorization' => 'Bearer tok'];
        $this->assertCount(0, $this->getJson('/api/v1/products', $h)->json('data'));

        $this->patch("/catalogo/products/{$p->id}/status", ['status' => 'active'])->assertSessionHas('success', fn ($m) => str_contains($m, 'activado'));
        $this->assertCount(1, $this->getJson('/api/v1/products', $h)->json('data'));

        $this->patch("/catalogo/products/{$p->id}/status", ['status' => 'draft'])->assertSessionHas('success', fn ($m) => str_contains($m, 'desactivado'));
        $this->assertCount(0, $this->getJson('/api/v1/products', $h)->json('data'));
        $this->getJson("/api/v1/products/{$p->slug}", $h)->assertNotFound();

        $this->patch("/catalogo/products/{$p->id}/status", ['status' => 'borrar'])->assertSessionHasErrors('status');
    }

    public function test_admin_photos_use_relative_addresses_so_they_show_from_any_host(): void
    {
        config(['app.url' => 'http://sistemagyc.test']);
        $p = $this->imported();
        $p->images()->create(['path' => "catalog/{$p->id}/a.jpg", 'sort_order' => 0]);

        $this->get('/products')->assertInertia(fn (Assert $page) => $page
            ->where('products.data.0.cover_url', "/storage/catalog/{$p->id}/a.jpg")
            ->where('products.data.0.images.0.url', "/storage/catalog/{$p->id}/a.jpg")->etc());
    }

    public function test_status_only_applies_to_catalog_products(): void
    {
        $woo = Product::create(['name' => 'Woo', 'source' => 'woocommerce', 'price' => 1]);

        $this->patch("/catalogo/products/{$woo->id}/status", ['status' => 'active'])->assertNotFound();
        $this->delete("/catalogo/products/{$woo->id}")->assertNotFound();
        $this->assertDatabaseHas('products', ['id' => $woo->id]);
    }

    public function test_deleting_removes_the_product_its_variants_and_photos(): void
    {
        $p = $this->imported();
        Storage::disk('public')->put("catalog/{$p->id}/a.jpg", 'x');
        $p->images()->create(['path' => "catalog/{$p->id}/a.jpg", 'sort_order' => 0]);

        $this->delete("/catalogo/products/{$p->id}")->assertSessionHas('success');

        $this->assertDatabaseMissing('products', ['id' => $p->id]);
        $this->assertDatabaseMissing('product_variants', ['product_id' => $p->id]);
        Storage::disk('public')->assertMissing("catalog/{$p->id}/a.jpg");
    }
}
