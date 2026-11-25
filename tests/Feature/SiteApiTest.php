<?php

namespace Tests\Feature;

use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SiteApiTest extends TestCase
{
    use RefreshDatabase;

    const TOKEN = 'token-de-prueba-del-sitio';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        config([
            'catalog.image_disk' => 'public',
            'site.api_token' => self::TOKEN,
            'site.public_url' => 'https://gycconfecciones.cl',
            'site.product_path' => '/producto/{slug}',
            'site.hide_out_of_stock' => true,
            'app.url' => 'https://sistema.gycconfecciones.cl',
        ]);
    }

    protected function auth(): array
    {
        return ['Authorization' => 'Bearer ' . self::TOKEN];
    }

    protected function product(array $attrs = [], array $variants = [['3-6 meses', 'Blanco', 9990, 5]]): Product
    {
        $name = $attrs['name'] ?? 'Body Algodón';
        $p = Product::create($attrs + [
            'name' => $name, 'slug' => str($name)->slug()->toString(), 'source' => 'catalogo', 'status' => 'active',
            'price' => 0, 'brand' => 'GYC', 'material' => '100% algodón', 'gender' => 'unisex', 'age_group' => 'bebe',
            'description' => "Body suave.\n\nCómodo para el día.",
            'seo_title' => 'Body de algodón para bebé', 'seo_description' => 'Body suave para bebé.',
            'attributes' => ['site' => [
                'description_html' => '<h2>Body</h2><p>Suave</p><script>alert(1)</script>',
                'bullets' => ['Manga larga', 'Cierre cómodo'],
                'faq' => [['question' => '¿Tallas?', 'answer' => '0 a 12 meses'], ['question' => '', 'answer' => 'huérfana']],
            ]],
        ]);
        foreach ($variants as $i => [$size, $color, $price, $stock]) {
            $p->variants()->create(['size' => $size, 'color' => $color, 'sale_price' => $price, 'stock' => $stock, 'sort_order' => $i, 'cost_price' => 3000, 'wholesale_price' => 8000, 'sku' => "SKU-{$i}"]);
        }
        $p->images()->create(['path' => "catalog/{$p->id}/a.jpg", 'sort_order' => 0, 'alt_text' => 'Body blanco', 'width' => 800, 'height' => 800]);

        return $p;
    }

    // ---- Acceso ----

    public function test_the_api_is_closed_when_no_token_is_configured(): void
    {
        config(['site.api_token' => '']);

        $this->getJson('/api/v1/products')->assertStatus(503);
        $this->getJson('/api/v1/products', ['Authorization' => 'Bearer '])->assertStatus(503);
    }

    public function test_it_requires_the_right_token(): void
    {
        $this->getJson('/api/v1/products')->assertUnauthorized();
        $this->getJson('/api/v1/products', ['Authorization' => 'Bearer otra'])->assertUnauthorized();
        $this->getJson('/api/v1/products', $this->auth())->assertOk();
        $this->getJson('/api/v1/products', ['X-Api-Key' => self::TOKEN])->assertOk();
    }

    public function test_the_api_always_answers_json_even_on_errors(): void
    {
        $this->get('/api/v1/products/no-existe', ['Authorization' => 'Bearer ' . self::TOKEN])
            ->assertNotFound()->assertHeader('content-type', 'application/json');
        $this->get('/api/v1/nada', $this->auth())->assertNotFound()->assertHeader('content-type', 'application/json');
    }

    // ---- Visibilidad ----

    public function test_only_active_catalog_products_with_stock_are_visible(): void
    {
        $this->product(['name' => 'Visible']);
        $this->product(['name' => 'En borrador', 'status' => 'draft']);
        $this->product(['name' => 'Archivado', 'status' => 'archived']);
        $this->product(['name' => 'Sin stock'], [['RN', 'Blanco', 5000, 0]]);
        $this->product(['name' => 'Sin slug', 'slug' => null]);
        Product::create(['name' => 'Del POS', 'slug' => 'del-pos', 'source' => 'presencial', 'status' => 'active', 'price' => 0]);

        $names = collect($this->getJson('/api/v1/products', $this->auth())->json('data'))->pluck('name')->all();

        $this->assertSame(['Visible'], $names);
        $this->getJson('/api/v1/products/en-borrador', $this->auth())->assertNotFound();
        $this->getJson('/api/v1/products/sin-stock', $this->auth())->assertNotFound();
        $this->getJson('/api/v1/products/del-pos', $this->auth())->assertNotFound();
    }

    public function test_out_of_stock_products_can_be_shown_when_configured(): void
    {
        config(['site.hide_out_of_stock' => false]);
        $this->product(['name' => 'Sin stock'], [['RN', 'Blanco', 5000, 0]]);

        $json = $this->getJson('/api/v1/products', $this->auth())->json('data');

        $this->assertCount(1, $json);
        $this->assertFalse($json[0]['in_stock']);
        $this->getJson('/api/v1/products/sin-stock', $this->auth())->assertOk()->assertJsonPath('data.variants.0.in_stock', false);
    }

    // ---- Datos que NO deben salir ----

    public function test_no_internal_or_sensitive_data_is_exposed(): void
    {
        $this->product();

        $list = $this->getJson('/api/v1/products', $this->auth())->getContent();
        $detail = $this->getJson('/api/v1/products/body-algodon', $this->auth())->getContent();

        foreach ([$list, $detail] as $body) {
            foreach (['cost_price', 'wholesale', '3000', '8000', 'source', 'presencial', 'catalogo', 'channel', 'external', 'stock":5', '"stock"', 'attributes', 'password'] as $leak) {
                $this->assertStringNotContainsString($leak, $body, "La API no debe exponer: {$leak}");
            }
        }
    }

    // ---- Listado ----

    public function test_list_items_have_the_expected_shape(): void
    {
        $this->product(attrs: [], variants: [['0-3 meses', 'Blanco', 9990, 5], ['3-6 meses', 'Blanco', 11990, 2]]);

        $item = $this->getJson('/api/v1/products', $this->auth())->assertOk()->json('data.0');

        $this->assertSame('body-algodon', $item['slug']);
        $this->assertSame('/producto/body-algodon', $item['canonical_path']);
        $this->assertSame(9990, $item['price_from']);
        $this->assertSame(11990, $item['price_to']);
        $this->assertTrue($item['in_stock']);
        $this->assertSame('Body blanco', $item['image']['alt']);
        $this->assertStringContainsString('/catalog/', $item['image']['url']);

        config(['site.assets_url' => 'http://localhost:8010']);                                  // la dirección de las fotos se puede fijar aparte
        $other = $this->getJson('/api/v1/products', $this->auth())->json('data.0');
        $this->assertStringStartsWith('http://localhost:8010/storage/catalog/', $other['image']['url']);
        $this->assertSame(['page' => 1, 'per_page' => 24, 'total' => 1, 'last_page' => 1], $this->getJson('/api/v1/products', $this->auth())->json('meta'));
    }

    public function test_price_range_ignores_out_of_stock_variants(): void
    {
        $this->product(variants: [['RN', 'Blanco', 5000, 0], ['3-6 meses', 'Blanco', 9990, 3]]);

        $item = $this->getJson('/api/v1/products', $this->auth())->json('data.0');

        $this->assertSame(9990, $item['price_from']);
        $this->assertSame(9990, $item['price_to']);
    }

    public function test_filters_sort_and_pagination(): void
    {
        $this->product(['name' => 'Body Niña', 'gender' => 'niña', 'age_group' => 'bebe'], [['0-3 meses', 'Rosado', 12990, 3]]);
        $this->product(['name' => 'Polera Niño', 'gender' => 'niño', 'age_group' => 'ninos'], [['2 años', 'Azul', 7990, 3]]);
        $this->product(['name' => 'Pijama Unisex', 'gender' => 'unisex', 'brand' => 'Otra'], [['RN', 'Blanco', 15990, 3], ['RN', 'Amarillo', 15990, 0]]);
        $get = fn (string $q) => collect($this->getJson("/api/v1/products?{$q}", $this->auth())->json('data'))->pluck('name')->all();

        $this->assertSame(['Body Niña'], $get('gender=niña'));
        $this->assertSame(['Polera Niño'], $get('age_group=ninos'));
        $this->assertSame(['Pijama Unisex'], $get('q=otra'));            // busca por marca
        $this->assertSame(['Body Niña'], $get('size=0-3 meses'));
        $this->assertSame(['Polera Niño'], $get('color=Azul'));
        $this->assertSame([], $get('color=Amarillo'));                   // esa variante no tiene stock
        $this->assertSame(['Body Niña', 'Pijama Unisex'], $get('min_price=10000&sort=name'));
        $this->assertSame(['Polera Niño'], $get('max_price=8000'));
        $this->assertSame(['Polera Niño', 'Body Niña', 'Pijama Unisex'], $get('sort=price_asc'));
        $this->assertSame(['Pijama Unisex', 'Body Niña', 'Polera Niño'], $get('sort=price_desc'));

        $page = $this->getJson('/api/v1/products?per_page=2&sort=name&page=2', $this->auth())->json();
        $this->assertSame(['Polera Niño'], collect($page['data'])->pluck('name')->all());
        $this->assertSame(['page' => 2, 'per_page' => 2, 'total' => 3, 'last_page' => 2], $page['meta']);
    }

    public function test_invalid_query_parameters_are_rejected(): void
    {
        foreach (['per_page=500', 'per_page=0', 'gender=otro', 'sort=random', 'min_price=abc', 'page=0'] as $q) {
            $this->getJson("/api/v1/products?{$q}", $this->auth())->assertStatus(422);
        }
    }

    public function test_search_treats_like_wildcards_literally(): void
    {
        $this->product(['name' => 'Body 100% algodón']);
        $this->product(['name' => 'Body sencillo']);

        $this->assertCount(1, $this->getJson('/api/v1/products?q=100%25', $this->auth())->json('data'));
        $this->assertCount(0, $this->getJson('/api/v1/products?q=%25%25', $this->auth())->json('data'));
    }

    // ---- Detalle ----

    public function test_detail_has_content_variants_and_seo(): void
    {
        $this->product(variants: [['0-3 meses', 'Blanco', 9990, 5], ['3-6 meses', '', 9990, 0]]);

        $d = $this->getJson('/api/v1/products/body-algodon', $this->auth())->assertOk()->json('data');

        $this->assertSame('100% algodón', $d['material']);
        $this->assertSame(['Manga larga', 'Cierre cómodo'], $d['bullets']);
        $this->assertSame([['question' => '¿Tallas?', 'answer' => '0 a 12 meses']], $d['faq']);   // descarta la incompleta
        $this->assertSame('<h2>Body</h2><p>Suave</p>', $d['description_html']);                  // sin <script>
        $this->assertSame('SKU-0', $d['variants'][0]['sku']);
        $this->assertSame([true, false], array_column($d['variants'], 'in_stock'));
        $this->assertNull($d['variants'][1]['color']);                                          // '' → null
        $this->assertSame('Body de algodón para bebé', $d['seo']['title']);
        $this->assertSame('https://gycconfecciones.cl/producto/body-algodon', $d['seo']['canonical_url']);
        $this->assertCount(1, $d['images']);
    }

    public function test_json_ld_is_valid_schema_org_product(): void
    {
        $this->product(variants: [['0-3 meses', 'Blanco', 9990, 5], ['3-6 meses', 'Blanco', 11990, 2]]);

        $ld = $this->getJson('/api/v1/products/body-algodon', $this->auth())->json('data.seo.json_ld');

        $this->assertSame('https://schema.org', $ld['@context']);
        $this->assertSame('Product', $ld['@type']);
        $this->assertSame('GYC', $ld['brand']['name']);
        $this->assertSame('AggregateOffer', $ld['offers']['@type']);
        $this->assertSame(9990, $ld['offers']['lowPrice']);
        $this->assertSame(11990, $ld['offers']['highPrice']);
        $this->assertSame('CLP', $ld['offers']['priceCurrency']);
        $this->assertSame('https://schema.org/InStock', $ld['offers']['availability']);
        $this->assertSame('https://gycconfecciones.cl/producto/body-algodon', $ld['url']);
        $this->assertArrayNotHasKey('sku', $ld);   // varias variantes: sin SKU único
    }

    public function test_a_single_priced_product_uses_a_simple_offer_with_its_sku(): void
    {
        $this->product();

        $ld = $this->getJson('/api/v1/products/body-algodon', $this->auth())->json('data.seo.json_ld');

        $this->assertSame('Offer', $ld['offers']['@type']);
        $this->assertSame(9990, $ld['offers']['price']);
        $this->assertSame('SKU-0', $ld['sku']);
    }

    public function test_products_without_html_content_fall_back_to_escaped_plain_text(): void
    {
        $this->product(['attributes' => null, 'description' => "Hola <b>mundo</b>\n\nSegundo párrafo"]);

        $d = $this->getJson('/api/v1/products/body-algodon', $this->auth())->json('data');

        $this->assertSame('<p>Hola &lt;b&gt;mundo&lt;/b&gt;</p><p>Segundo párrafo</p>', $d['description_html']);
        $this->assertSame([], $d['bullets']);
    }

    public function test_seo_falls_back_when_the_product_has_none(): void
    {
        $this->product(['seo_title' => null, 'seo_description' => null]);

        $seo = $this->getJson('/api/v1/products/body-algodon', $this->auth())->json('data.seo');

        $this->assertSame('Body Algodón', $seo['title']);
        $this->assertNotEmpty($seo['description']);
        $this->assertLessThanOrEqual(163, mb_strlen($seo['description']));
    }

    public function test_canonical_urls_are_omitted_when_the_public_site_is_not_configured(): void
    {
        config(['site.public_url' => '']);
        $this->product();

        $seo = $this->getJson('/api/v1/products/body-algodon', $this->auth())->json('data.seo');

        $this->assertNull($seo['canonical_url']);
        $this->assertSame('/producto/body-algodon', $seo['canonical_path']);
        $this->assertArrayNotHasKey('url', $seo['json_ld']);
    }

    // ---- Facets y sitemap ----

    public function test_facets_list_only_what_is_available(): void
    {
        $this->product(['name' => 'A', 'gender' => 'niña'], [['0-3 meses', 'Rosado', 9990, 3], ['3-6 meses', 'Rosado', 12990, 0]]);
        $this->product(['name' => 'B', 'gender' => 'unisex', 'age_group' => null], [['RN', '', 7990, 1]]);

        $f = $this->getJson('/api/v1/facets', $this->auth())->assertOk()->json('data');

        $this->assertEqualsCanonicalizing(['niña', 'unisex'], array_column($f['genders'], 'value'));
        $this->assertSame('Niña', collect($f['genders'])->firstWhere('value', 'niña')['label']);
        $this->assertEqualsCanonicalizing(['0-3 meses', 'RN'], $f['sizes']);     // la talla sin stock no aparece
        $this->assertSame(['Rosado'], $f['colors']);
        $this->assertSame(['min' => 7990, 'max' => 9990], $f['price']);
    }

    public function test_sitemap_lists_visible_products_with_their_dates(): void
    {
        $this->product(['name' => 'Uno']);
        $this->product(['name' => 'Oculto', 'status' => 'draft']);

        $data = $this->getJson('/api/v1/sitemap', $this->auth())->json('data');

        $this->assertCount(1, $data);
        $this->assertSame('uno', $data[0]['slug']);
        $this->assertSame('/producto/uno', $data[0]['canonical_path']);
        $this->assertNotEmpty($data[0]['updated_at']);
    }

    // ---- HTTP ----

    public function test_etag_returns_304_when_nothing_changed(): void
    {
        $this->product();

        $first = $this->getJson('/api/v1/products/body-algodon', $this->auth());
        $etag = $first->headers->get('ETag');
        $this->assertNotEmpty($etag);

        $this->getJson('/api/v1/products/body-algodon', $this->auth() + ['If-None-Match' => $etag])->assertStatus(304);

        Product::where('slug', 'body-algodon')->update(['name' => 'Cambiado']);
        $this->getJson('/api/v1/products/body-algodon', $this->auth() + ['If-None-Match' => $etag])->assertOk();
    }

    public function test_cors_allows_only_the_configured_origin(): void
    {
        config(['cors.allowed_origins' => ['https://gycconfecciones.cl']]);
        $this->product();

        $ok = $this->getJson('/api/v1/products', $this->auth() + ['Origin' => 'https://gycconfecciones.cl']);
        $this->assertSame('https://gycconfecciones.cl', $ok->headers->get('Access-Control-Allow-Origin'));

        // Con un solo origen permitido la cabecera siempre nombra ese origen; el navegador del otro sitio la rechaza.
        $other = $this->getJson('/api/v1/products', $this->auth() + ['Origin' => 'https://malo.example']);
        $this->assertNotSame('https://malo.example', $other->headers->get('Access-Control-Allow-Origin'));
        $this->assertNotSame('*', $other->headers->get('Access-Control-Allow-Origin'));
    }

    public function test_the_api_is_read_only(): void
    {
        $this->postJson('/api/v1/products', [], $this->auth())->assertStatus(405);
        $this->deleteJson('/api/v1/products/body-algodon', [], $this->auth())->assertStatus(405);
    }
}
