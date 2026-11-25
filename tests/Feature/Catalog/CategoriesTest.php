<?php

namespace Tests\Feature\Catalog;

use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class CategoriesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        config(['site.api_token' => 'tok', 'site.hide_out_of_stock' => false, 'site.public_url' => 'https://gyc.test']);
        $this->actingAs(User::factory()->create());
    }

    protected function product(string $slug, string $status = 'active', array $categories = []): Product
    {
        $p = Product::create(['name' => ucfirst($slug), 'source' => 'catalogo', 'slug' => $slug, 'status' => $status, 'price' => 0]);
        $p->variants()->create(['size' => 'S', 'color' => '', 'sale_price' => 5000, 'stock' => 1]);
        $p->categories()->attach(collect($categories)->map(fn ($c) => $c->id)->all());

        return $p;
    }

    protected function api(string $path)
    {
        return $this->getJson("/api/v1{$path}", ['Authorization' => 'Bearer tok']);
    }

    public function test_the_page_lists_categories_with_product_counts_and_the_public_path(): void
    {
        $bodys = Category::create(['name' => 'BODYS', 'slug' => 'bodys']);
        $this->product('a', 'active', [$bodys]);
        $this->product('b', 'draft', [$bodys]);

        $this->get('/categorias')->assertInertia(fn (Assert $p) => $p
            ->where('categories.0.slug', 'bodys')->where('categories.0.products_count', 2)->where('publicPath', '/categoria/{slug}')->etc());
    }

    public function test_create_edit_and_validate(): void
    {
        $this->post('/categorias', ['name' => 'Pijama Bebé', 'description' => 'Para dormir', 'seo_title' => 'Pijamas'])->assertSessionHasNoErrors();
        $c = Category::firstWhere('slug', 'pijama-bebe');
        $this->assertSame(['Pijama Bebé', true], [$c->name, $c->is_active]);

        $this->post('/categorias', ['name' => 'Pijama Bebé'])->assertSessionHasNoErrors();           // mismo nombre: la URL se desambigua
        $this->assertTrue(Category::where('slug', 'pijama-bebe-2')->exists());

        $this->patch("/categorias/{$c->id}", ['name' => 'Pijamas', 'slug' => 'pijamas', 'is_active' => false])->assertSessionHasNoErrors();
        $this->assertSame(['Pijamas', 'pijamas', false], [$c->fresh()->name, $c->fresh()->slug, $c->fresh()->is_active]);

        $this->patch("/categorias/{$c->id}", ['name' => 'X', 'slug' => 'Con Espacios'])->assertSessionHasErrors('slug');
        $this->patch("/categorias/{$c->id}", ['name' => 'X', 'slug' => 'pijama-bebe-2'])->assertSessionHasErrors('slug');   // ya la usa otra
        $this->post('/categorias', ['name' => ''])->assertSessionHasErrors('name');
    }

    public function test_only_two_levels_and_no_self_parent(): void
    {
        $top = Category::create(['name' => 'Ropa', 'slug' => 'ropa']);
        $child = Category::create(['name' => 'Bodys', 'slug' => 'bodys', 'parent_id' => $top->id]);

        $this->post('/categorias', ['name' => 'Nieta', 'parent_id' => $child->id])->assertSessionHasErrors('parent_id');          // el padre ya es hija
        $this->patch("/categorias/{$top->id}", ['name' => 'Ropa', 'parent_id' => $top->id])->assertSessionHasErrors('parent_id');  // de sí misma
        $other = Category::create(['name' => 'Otra', 'slug' => 'otra']);
        $this->patch("/categorias/{$top->id}", ['name' => 'Ropa', 'parent_id' => $other->id])->assertSessionHasErrors('parent_id'); // tiene hijas
        $this->patch("/categorias/{$child->id}", ['name' => 'Bodys', 'parent_id' => $other->id])->assertSessionHasNoErrors();      // mover entre principales sí
        $this->assertSame($other->id, $child->fresh()->parent_id);
    }

    public function test_deleting_a_category_keeps_its_products_and_frees_its_children(): void
    {
        $top = Category::create(['name' => 'Ropa', 'slug' => 'ropa']);
        $child = Category::create(['name' => 'Bodys', 'slug' => 'bodys', 'parent_id' => $top->id]);
        $p = $this->product('a', 'active', [$top, $child]);

        $this->delete("/categorias/{$top->id}")->assertSessionHas('success');

        $this->assertDatabaseHas('products', ['id' => $p->id]);
        $this->assertSame(['bodys'], $p->categories()->pluck('slug')->all());
        $this->assertNull($child->fresh()->parent_id);
    }

    public function test_api_lists_active_categories_with_visible_counts_and_seo(): void
    {
        $top = Category::create(['name' => 'Ropa', 'slug' => 'ropa', 'description' => '<b>Todo</b> para el bebé', 'seo_title' => 'Ropa de bebé', 'sort_order' => 2]);
        $bodys = Category::create(['name' => 'Bodys', 'slug' => 'bodys', 'parent_id' => $top->id, 'sort_order' => 1]);
        Category::create(['name' => 'Oculta', 'slug' => 'oculta', 'is_active' => false]);
        $this->product('visible', 'active', [$bodys]);
        $this->product('borrador', 'draft', [$bodys]);          // no cuenta: no está visible en el sitio

        $list = $this->api('/categories')->assertOk()->json('data');
        $this->assertSame(['bodys', 'ropa'], array_column($list, 'slug'));                          // orden del menú; la oculta no sale
        $this->assertSame([1, 1], array_column($list, 'product_count'));   // la principal cuenta los productos de sus hijas
        $this->assertSame(['slug' => 'ropa', 'name' => 'Ropa'], $list[0]['parent']);

        $d = $this->api('/categories/ropa')->assertOk()->json('data');
        $this->assertSame('Ropa de bebé', $d['seo']['title']);
        $this->assertSame('Todo para el bebé', $d['seo']['description']);                          // sin HTML
        $this->assertSame(['/categoria/ropa', 'https://gyc.test/categoria/ropa'], [$d['seo']['canonical_path'], $d['seo']['canonical_url']]);
        $this->assertSame([['slug' => 'bodys', 'name' => 'Bodys']], $d['children']);

        $this->api('/categories/oculta')->assertNotFound();
        $this->api('/categories/no-existe')->assertNotFound();
    }

    public function test_hidden_categories_disappear_from_products_filters_and_facets(): void
    {
        $bodys = Category::create(['name' => 'Bodys', 'slug' => 'bodys']);
        $p = $this->product('body-1', 'active', [$bodys]);

        $this->assertSame(['bodys'], array_column($this->api('/products/body-1')->json('data.categories'), 'slug'));
        $this->assertCount(1, $this->api('/products?category=bodys')->json('data'));

        $bodys->update(['is_active' => false]);

        $this->assertSame([], $this->api('/products/body-1')->json('data.categories'));
        $this->assertCount(0, $this->api('/products?category=bodys')->json('data'));
        $this->assertSame([], $this->api('/facets')->json('data.categories'));
        $this->assertCount(1, $this->api('/products')->json('data'));                                // el producto sigue visible
    }

    public function test_the_api_requires_the_token_for_categories_too(): void
    {
        $this->getJson('/api/v1/categories')->assertStatus(401);
    }
}
