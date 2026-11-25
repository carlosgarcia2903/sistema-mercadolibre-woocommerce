<?php

namespace Tests\Feature\Catalog;

use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class WooCommerceImportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.woocommerce.url' => 'https://tienda.test', 'services.woocommerce.key' => 'ck', 'services.woocommerce.secret' => 'cs',
            'catalog.image_disk' => 'public', 'site.hide_out_of_stock' => false, 'site.api_token' => 'tok',
        ]);
        Storage::fake('public');
    }

    protected function jpeg(int $w = 800, int $h = 800): string
    {
        $im = imagecreatetruecolor($w, $h);
        ob_start();
        imagejpeg($im);

        return ob_get_clean();
    }

    protected function wcProduct(array $over = []): array
    {
        return $over + [
            'id' => 9635, 'name' => 'Ajuar Gris &amp; Blanco – 5 Piezas', 'slug' => 'ajuar-gris-5-piezas', 'type' => 'variable', 'status' => 'publish',
            'permalink' => 'https://tienda.test/producto/ajuar-gris-5-piezas/',
            'description' => '<p data-start="1"><strong>Ajuar suave</strong> de algodón.</p><ul><li>Cierre fácil</li></ul><script>alert(1)</script>',
            'short_description' => '', 'sku' => '', 'price' => '14990', 'stock_status' => 'instock',
            'categories' => [['id' => 5, 'name' => 'AJUARES', 'slug' => 'ajuares'], ['id' => 6, 'name' => 'Promociones', 'slug' => 'promociones']],
            'tags' => [['name' => 'algodón']],
            'images' => [['src' => 'https://img.test/a.jpg', 'alt' => 'Ajuar gris'], ['src' => 'https://img.test/b.jpg', 'alt' => ''], ['src' => 'https://img.test/a.jpg', 'alt' => 'repetida']],
            'attributes' => [['name' => 'Talla', 'options' => ['Talla 0 - Recién Nacido', 'Talla 1 - 0 a 3 meses', 'Talla 2 - 3 a 6 meses']]],
            'meta_data' => [
                ['key' => '_yoast_wpseo_focuskw', 'value' => 'ajuar bebé gris'],
                ['key' => '_yoast_wpseo_title', 'value' => '%%title%% %%sep%% %%sitename%%'],
                ['key' => '_yoast_wpseo_metadesc', 'value' => 'Meta de respaldo'],
            ],
            'yoast_head_json' => ['title' => 'Ajuar Gris para Bebé - G&C', 'description' => 'Ajuar de algodón para recién nacido.'],
        ];
    }

    protected function variation(int $id, string $size, string $price = '14990', array $over = []): array
    {
        return $over + ['id' => $id, 'status' => 'publish', 'sku' => '', 'price' => $price, 'regular_price' => $price, 'attributes' => [['name' => 'Talla', 'option' => $size]]];
    }

    protected function fake(array $products, array $variations = [], mixed $image = null): void
    {
        Http::swap(new Factory());
        Http::fake([
            'tienda.test/wp-json/wc/v3/products/*/variations*' => fn (Request $r) => Http::response($variations[(int) preg_replace('~.*/products/(\d+)/variations.*~', '$1', $r->url())] ?? []),
            'tienda.test/wp-json/wc/v3/products*' => Http::response($products),
            'img.test/*' => $image ?? Http::response($this->jpeg(), 200, ['Content-Type' => 'image/jpeg']),
        ]);
    }

    protected function standardFake(): void
    {
        $this->fake([$this->wcProduct()], [9635 => [
            $this->variation(1, 'Talla 2 - 3 a 6 meses', '15990'),
            $this->variation(2, 'Talla 0 - Recién Nacido'),
            $this->variation(3, 'Talla 1 - 0 a 3 meses'),
            $this->variation(4, 'Talla 9 desactivada', '1', ['status' => 'private']),
        ]]);
    }

    public function test_imports_content_seo_categories_variants_and_photos(): void
    {
        $this->standardFake();

        $this->artisan('catalog:import-woocommerce')->assertSuccessful();

        $p = Product::catalog()->firstOrFail();
        $this->assertSame('Ajuar Gris & Blanco – 5 Piezas', $p->name);
        $this->assertSame('ajuar-gris-5-piezas', $p->slug);                                   // misma URL que en WooCommerce
        $this->assertSame('draft', $p->status);                                               // por defecto no sale al sitio
        $this->assertSame('Ajuar Gris para Bebé - G&C', $p->seo_title);
        $this->assertSame('Ajuar de algodón para recién nacido.', $p->seo_description);
        $this->assertStringContainsString("Ajuar suave de algodón.\n\n- Cierre fácil", $p->description);
        $this->assertStringContainsString('<strong>Ajuar suave</strong>', $p->attributes['site']['description_html']);
        $this->assertStringNotContainsString('<script', $p->attributes['site']['description_html']);
        $this->assertStringNotContainsString('data-start', $p->attributes['site']['description_html']);
        $this->assertSame('ajuar bebé gris', $p->attributes['site']['focus_keyword']);
        $this->assertSame([['slug' => 'ajuares', 'name' => 'AJUARES'], ['slug' => 'promociones', 'name' => 'Promociones']], $p->categories->map(fn ($c) => ['slug' => $c->slug, 'name' => $c->name])->all());
        $this->assertSame(9635, $p->attributes['woocommerce']['id']);
        $this->assertSame('https://tienda.test/producto/ajuar-gris-5-piezas/', $p->attributes['woocommerce']['permalink']);

        $variants = $p->variants()->orderBy('sort_order')->get();
        $this->assertSame(['Talla 0 - Recién Nacido', 'Talla 1 - 0 a 3 meses', 'Talla 2 - 3 a 6 meses'], $variants->pluck('size')->all());   // orden de la tienda, sin la desactivada
        $this->assertSame([14990, 14990, 15990], $variants->map(fn ($v) => (int) $v->sale_price)->all());
        $this->assertSame([0, 0, 0], $variants->pluck('stock')->all());                       // WooCommerce no guarda cantidades
        $this->assertSame(['2', '3', '1'], $variants->pluck('variant_source_id')->all());              // id de la variación en WooCommerce
        $this->assertSame(14990, (int) $p->price);

        $this->assertSame(2, $p->images()->count());                                          // la repetida no se duplica
        $this->assertSame(['Ajuar gris', null], $p->images->pluck('alt_text')->all());
        Storage::disk('public')->assertExists($p->images->first()->path);
    }

    public function test_yoast_template_variables_are_never_stored_and_fall_back_to_meta(): void
    {
        $this->fake([$this->wcProduct(['yoast_head_json' => []])], [9635 => [$this->variation(1, 'Talla 1')]]);

        $this->artisan('catalog:import-woocommerce', ['--no-images' => true])->assertSuccessful();

        $p = Product::catalog()->first();
        $this->assertNull($p->seo_title);                                                     // «%%title%%…» no sirve
        $this->assertSame('Meta de respaldo', $p->seo_description);
    }

    public function test_simple_products_get_one_variant_and_activate_keeps_published_state(): void
    {
        $this->fake([
            $this->wcProduct(['id' => 1, 'slug' => 'a', 'type' => 'simple', 'sku' => ' SKU-1 ', 'price' => '4990', 'attributes' => []]),
            $this->wcProduct(['id' => 2, 'slug' => 'b', 'type' => 'simple', 'status' => 'draft', 'price' => '5990', 'attributes' => []]),
        ]);

        $this->artisan('catalog:import-woocommerce', ['--no-images' => true, '--activate' => true])->assertSuccessful();

        $a = Product::where('slug', 'a')->first();
        $this->assertSame('active', $a->status);
        $this->assertSame('draft', Product::where('slug', 'b')->value('status'));             // un borrador de WooCommerce no se activa
        $v = $a->variants->sole();
        $this->assertSame([null, '', 'SKU-1', 4990, 0], [$v->size, $v->color, $v->sku, (int) $v->sale_price, $v->stock]);
    }

    public function test_it_is_idempotent_and_update_never_touches_price_stock_status_or_slug(): void
    {
        $this->standardFake();
        $this->artisan('catalog:import-woocommerce', ['--no-images' => true])->assertSuccessful();
        $this->artisan('catalog:import-woocommerce', ['--no-images' => true])->expectsOutputToContain('ya existentes: 1')->assertSuccessful();
        $this->assertSame(1, Product::catalog()->count());

        $p = Product::catalog()->first();
        $p->update(['status' => 'active', 'slug' => 'url-nueva', 'name' => 'Nombre editado']);
        $v = $p->variants()->where('size', 'Talla 1 - 0 a 3 meses')->first();
        $v->update(['stock' => 7, 'sale_price' => 12345, 'cost_price' => 5000]);

        $this->fake([$this->wcProduct(['name' => 'Nombre nuevo en WC', 'description' => '<p>Texto nuevo</p>'])], [9635 => [
            $this->variation(1, 'Talla 2 - 3 a 6 meses', '1'), $this->variation(2, 'Talla 0 - Recién Nacido', '1'), $this->variation(3, 'Talla 1 - 0 a 3 meses', '1'),
            $this->variation(5, 'Talla 3 - 6 a 9 meses', '17990'),
        ]]);
        $this->artisan('catalog:import-woocommerce', ['--no-images' => true, '--update' => true])->assertSuccessful();

        $p->refresh();
        $this->assertSame(1, Product::catalog()->count());
        $this->assertSame(['Nombre nuevo en WC', 'Texto nuevo'], [$p->name, $p->description]);   // el contenido se refresca…
        $this->assertSame(['active', 'url-nueva'], [$p->status, $p->slug]);                       // …lo que decidiste aquí no
        $v->refresh();
        $this->assertSame([7, 12345, '5000.00'], [$v->stock, (int) $v->sale_price, (string) $v->cost_price]);
        $this->assertSame(4, $p->variants()->count());                                           // y se suma la talla nueva
        $this->assertSame(17990, (int) $p->variants()->where('size', 'Talla 3 - 6 a 9 meses')->value('sale_price'));
    }

    public function test_update_with_activate_only_moves_published_drafts_to_active(): void
    {
        $this->fake([$this->wcProduct(['id' => 1, 'slug' => 'a', 'type' => 'simple', 'attributes' => []]), $this->wcProduct(['id' => 2, 'slug' => 'b', 'type' => 'simple', 'status' => 'draft', 'attributes' => []]), $this->wcProduct(['id' => 3, 'slug' => 'c', 'type' => 'simple', 'attributes' => []])]);
        $this->artisan('catalog:import-woocommerce', ['--no-images' => true])->assertSuccessful();
        Product::where('slug', 'c')->update(['status' => 'archived']);                          // decisión tomada aquí: se respeta

        $this->artisan('catalog:import-woocommerce', ['--no-images' => true, '--update' => true, '--activate' => true])->assertSuccessful();

        $this->assertSame(['active', 'draft', 'archived'], [Product::where('slug', 'a')->value('status'), Product::where('slug', 'b')->value('status'), Product::where('slug', 'c')->value('status')]);
    }

    public function test_dry_run_writes_nothing_and_downloads_nothing(): void
    {
        $this->standardFake();

        $this->artisan('catalog:import-woocommerce', ['--dry-run' => true])->expectsOutputToContain('nuevos: 1')->assertSuccessful();

        $this->assertSame(0, Product::catalog()->count());
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'img.test'));
    }

    public function test_slug_collisions_get_a_suffix(): void
    {
        Product::create(['name' => 'Otro', 'source' => 'catalogo', 'slug' => 'ajuar-gris-5-piezas', 'price' => 0]);
        $this->standardFake();

        $this->artisan('catalog:import-woocommerce', ['--no-images' => true])->assertSuccessful();

        $this->assertSame('ajuar-gris-5-piezas-2', Product::where('attributes->woocommerce->id', 9635)->value('slug'));
    }

    public function test_bad_photos_are_reported_but_do_not_stop_the_import(): void
    {
        $this->fake([$this->wcProduct()], [9635 => [$this->variation(1, 'Talla 1')]], Http::sequence()
            ->push($this->jpeg(100, 100), 200)                                                  // muy chica (mínimo 500 px)
            ->push('no soy una imagen', 200));

        $this->artisan('catalog:import-woocommerce')->expectsOutputToContain('Foto no importada')->assertSuccessful();

        $p = Product::catalog()->first();
        $this->assertSame(0, $p->images()->count());
        $this->assertSame(1, $p->variants()->count());                                         // el producto sí quedó
    }

    public function test_variable_products_without_usable_variations_are_flagged(): void
    {
        $this->fake([$this->wcProduct(['images' => []])], [9635 => [$this->variation(1, 'Talla 1', '100', ['status' => 'private'])]]);

        $this->artisan('catalog:import-woocommerce', ['--dry-run' => true])
            ->expectsOutputToContain('no quedó ninguna variación usable')->expectsOutputToContain('no tiene fotos')->assertSuccessful();
    }

    public function test_the_site_api_exposes_imported_categories_and_filters_by_them(): void
    {
        $this->fake([
            $this->wcProduct(['id' => 1, 'slug' => 'ajuar-1', 'type' => 'simple', 'attributes' => [], 'categories' => [['id' => 5, 'name' => 'AJUARES', 'slug' => 'ajuares']]]),
            $this->wcProduct(['id' => 2, 'slug' => 'body-1', 'name' => 'Body', 'type' => 'simple', 'attributes' => [], 'categories' => [['id' => 7, 'name' => 'BODYS', 'slug' => 'bodys'], ['id' => 6, 'name' => 'Promociones', 'slug' => 'promociones']]]),
        ]);
        $this->artisan('catalog:import-woocommerce', ['--no-images' => true, '--activate' => true])->assertSuccessful();
        $h = ['Authorization' => 'Bearer tok'];

        $list = $this->getJson('/api/v1/products?category=bodys', $h)->assertOk();
        $this->assertSame(['body-1'], collect($list->json('data'))->pluck('slug')->all());
        $this->assertSame([['slug' => 'bodys', 'name' => 'BODYS'], ['slug' => 'promociones', 'name' => 'Promociones']], $list->json('data.0.categories'));

        $this->assertCount(2, $this->getJson('/api/v1/products', $h)->json('data'));
        $this->assertCount(0, $this->getJson('/api/v1/products?category=boy', $h)->json('data'));          // no es búsqueda parcial
        $this->getJson('/api/v1/products?category=' . urlencode('a"b'), $h)->assertStatus(422);

        $this->assertSame(['ajuares', 'bodys', 'promociones'], collect($this->getJson('/api/v1/facets', $h)->json('data.categories'))->pluck('value')->all());
        $this->assertSame('ajuares', $this->getJson('/api/v1/products/ajuar-1', $h)->json('data.categories.0.slug'));
    }

    public function test_it_refuses_to_run_without_woocommerce_credentials(): void
    {
        config(['services.woocommerce.url' => '']);

        $this->artisan('catalog:import-woocommerce')->expectsOutputToContain('Faltan WOOCOMMERCE_URL')->assertFailed();
    }
}
