<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\SitePage;
use App\Models\SiteSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SiteContentTest extends TestCase
{
    use RefreshDatabase;

    const TOKEN = 'tok-sitio';

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Storage::fake('public');
        config([
            'catalog.image_disk' => 'public', 'site.api_token' => self::TOKEN, 'site.hide_out_of_stock' => false,
            'site.public_url' => 'https://gyc.test', 'site.assets_url' => 'https://sistema.test',
            'site.revalidate_url' => null,
        ]);
    }

    protected function api(string $path)
    {
        return $this->getJson("/api/v1{$path}", ['Authorization' => 'Bearer ' . self::TOKEN]);
    }

    protected function admin(): static
    {
        return $this->actingAs(User::factory()->create(['is_admin' => true]));
    }

    protected function product(string $slug, array $categories = [], string $status = 'active'): Product
    {
        $p = Product::create(['name' => ucfirst($slug), 'source' => 'catalogo', 'slug' => $slug, 'status' => $status, 'price' => 0]);
        $p->variants()->create(['size' => 'S', 'color' => '', 'sale_price' => 5000, 'stock' => 3, 'cost_price' => 1000, 'wholesale_price' => 4000]);
        $p->categories()->attach(collect($categories)->map(fn ($c) => $c->id)->all());

        return $p;
    }

    /** `updated_at` no es asignable en masa: se fija directo para controlar el orden de novedades. */
    protected function touchAt(Product $p, int $minutes): void
    {
        \Illuminate\Support\Facades\DB::table('products')->where('id', $p->id)->update(['updated_at' => now()->addMinutes($minutes)]);
    }

    protected function homeWithoutCategoryCards(): array
    {
        $payload = $this->homePayload();
        $payload['categories']['items'] = [];

        return $payload;
    }

    protected function cat(string $slug, array $extra = []): Category
    {
        return Category::create($extra + ['name' => ucfirst($slug), 'slug' => $slug]);
    }

    // ---- acceso ----

    public function test_new_endpoints_require_the_token(): void
    {
        foreach (['/menu', '/home', '/pages', '/pages/x', '/categories', '/sitemap'] as $path) {
            $this->getJson("/api/v1{$path}")->assertStatus(401);
            $this->getJson("/api/v1{$path}", ['Authorization' => 'Bearer mala'])->assertStatus(401);
        }
    }

    public function test_new_endpoints_answer_503_without_a_configured_token(): void
    {
        config(['site.api_token' => null]);

        foreach (['/menu', '/home', '/pages', '/categories'] as $path) {
            $this->getJson("/api/v1{$path}", ['Authorization' => 'Bearer x'])->assertStatus(503);
        }
    }

    public function test_responses_carry_an_etag_and_answer_304(): void
    {
        $etag = $this->api('/home')->assertOk()->headers->get('ETag');
        $this->assertNotEmpty($etag);

        $this->getJson('/api/v1/home', ['Authorization' => 'Bearer ' . self::TOKEN, 'If-None-Match' => $etag])->assertStatus(304);
    }

    // ---- menú ----

    public function test_menu_is_404_until_it_is_configured_then_resolves_hrefs(): void
    {
        $this->api('/menu')->assertNotFound();

        $this->admin();
        $this->cat('bebes', ['name' => 'Bebés']);
        $this->cat('bodys');
        SitePage::create(['slug' => 'cambios', 'title' => 'Cambios y devoluciones']);

        $this->put('/sitio-web/menu', [
            'header' => [
                ['label' => 'Inicio', 'type' => 'home', 'visible' => true, 'children' => []],
                ['label' => 'Bebés', 'type' => 'category', 'value' => 'bebes', 'visible' => true, 'children' => [
                    ['label' => 'Bodys', 'type' => 'category', 'value' => 'bodys', 'visible' => true],
                    ['label' => 'Oculto', 'type' => 'catalog', 'visible' => false],
                ]],
                ['label' => 'Niñas', 'type' => 'gender', 'value' => 'niña', 'visible' => true],
                ['label' => 'Recién nacido', 'type' => 'age', 'value' => 'recien_nacido', 'visible' => true],
                ['label' => 'Todo', 'type' => 'catalog', 'visible' => true],
                ['label' => 'Promos', 'type' => 'promos', 'visible' => true],
                ['label' => 'Instagram', 'type' => 'link', 'value' => 'https://instagram.com/gyc', 'visible' => true],
                ['label' => 'No se ve', 'type' => 'home', 'visible' => false],
            ],
            'footer' => [['label' => 'Información', 'visible' => true, 'links' => [['label' => 'Cambios', 'type' => 'page', 'value' => 'cambios', 'visible' => true]]]],
        ])->assertSessionHasNoErrors();

        $menu = $this->api('/menu')->assertOk()->json('data');

        $this->assertSame(['/', '/categoria/bebes', '/catalogo?gender=niña', '/catalogo?age_group=recien_nacido', '/catalogo', '/promos', 'https://instagram.com/gyc'], array_column($menu['header'], 'href'));
        $this->assertSame([['label' => 'Bodys', 'href' => '/categoria/bodys']], $menu['header'][1]['children']);       // el oculto no sale
        $this->assertSame([], $menu['header'][0]['children']);
        $this->assertSame([['label' => 'Información', 'children' => [['label' => 'Cambios', 'href' => '/paginas/cambios']]]], $menu['footer']);
    }

    public function test_menu_drops_links_to_hidden_categories_and_inactive_pages(): void
    {
        $this->admin();
        $c = $this->cat('bodys');
        $page = SitePage::create(['slug' => 'terminos', 'title' => 'Términos']);
        $this->put('/sitio-web/menu', [
            'header' => [['label' => 'Bodys', 'type' => 'category', 'value' => 'bodys', 'visible' => true]],
            'footer' => [['label' => 'Info', 'visible' => true, 'links' => [['label' => 'Términos', 'type' => 'page', 'value' => 'terminos', 'visible' => true]]]],
        ])->assertSessionHasNoErrors();

        $c->update(['is_active' => false]);
        $page->update(['is_active' => false]);

        $menu = $this->api('/menu')->json('data');
        $this->assertSame([], $menu['header']);
        $this->assertSame([], $menu['footer']);        // una columna sin enlaces no se muestra
    }

    public function test_menu_order_is_the_saved_order(): void
    {
        $this->admin();
        $items = fn (array $labels) => array_map(fn ($l) => ['label' => $l, 'type' => 'link', 'value' => '/' . strtolower($l), 'visible' => true], $labels);

        $this->put('/sitio-web/menu', ['header' => $items(['B', 'C', 'A']), 'footer' => []]);
        $this->assertSame(['B', 'C', 'A'], array_column($this->api('/menu')->json('data.header'), 'label'));

        $this->put('/sitio-web/menu', ['header' => $items(['A', 'B', 'C']), 'footer' => []]);
        $this->assertSame(['A', 'B', 'C'], array_column($this->api('/menu')->json('data.header'), 'label'));
    }

    public function test_unsafe_hrefs_are_rejected_when_saving(): void
    {
        $this->admin();

        foreach (['javascript:alert(1)', 'JaVaScRiPt:alert(1)', 'data:text/html,x', '//evil.com', 'ftp://x.cl', 'vbscript:x', '/ruta con espacio', ''] as $bad) {
            $this->put('/sitio-web/menu', ['header' => [['label' => 'X', 'type' => 'link', 'value' => $bad, 'visible' => true]], 'footer' => []])
                ->assertSessionHasErrors('header.0.value');
        }
        $this->assertNull(SiteSetting::read('menu_header'));

        $this->put('/sitio-web/menu', ['header' => [['label' => 'X', 'type' => 'link', 'value' => '/catalogo?gender=niño', 'visible' => true]], 'footer' => []])
            ->assertSessionHasNoErrors();
    }

    public function test_an_unsafe_href_already_stored_is_never_delivered(): void
    {
        SiteSetting::write('menu_header', [['label' => 'Mal', 'visible' => true, 'type' => 'link', 'value' => 'javascript:alert(1)', 'children' => []]]);

        $this->assertSame([], $this->api('/menu')->assertOk()->json('data.header'));
    }

    public function test_menu_item_rules(): void
    {
        $this->admin();
        $put = fn (array $item) => $this->put('/sitio-web/menu', ['header' => [$item + ['visible' => true]], 'footer' => []]);

        $put(['label' => 'X', 'type' => 'category', 'value' => 'no-existe'])->assertSessionHasErrors('header.0.value');
        $put(['label' => 'X', 'type' => 'gender', 'value' => 'robot'])->assertSessionHasErrors('header.0.value');
        $put(['label' => 'X', 'type' => 'age', 'value' => 'viejo'])->assertSessionHasErrors('header.0.value');
        $put(['label' => 'X', 'type' => 'page', 'value' => 'nada'])->assertSessionHasErrors('header.0.value');
        $put(['label' => 'X', 'type' => 'otro'])->assertSessionHasErrors('header.0.type');

        $this->put('/sitio-web/menu', ['header' => array_fill(0, 13, ['label' => 'X', 'type' => 'home', 'visible' => true]), 'footer' => []])->assertSessionHasErrors('header');
    }

    // ---- home ----

    protected function homePayload(array $over = []): array
    {
        return array_replace_recursive([
            'hero' => ['eyebrow' => 'GC', 'title' => 'Pequeños momentos,', 'title_accent' => 'grandes ternuras.', 'text' => 'Prendas <b>suaves</b>', 'image' => '',
                'primary_cta' => ['label' => 'Descubrir', 'type' => 'category', 'value' => 'bebes'],
                'secondary_cta' => ['label' => 'WhatsApp', 'type' => 'link', 'value' => 'https://wa.me/56928760819']],
            'categories' => ['eyebrow' => 'Estilo', 'title' => 'Por categoría', 'items' => [['category' => 'bebes', 'label' => '', 'tagline' => 'Suavidad', 'image' => '']]],
            'sections' => [
                ['eyebrow' => 'Recién llegados', 'title' => 'Novedades', 'limit' => 8, 'source' => ['type' => 'latest'], 'cta' => ['label' => 'Ver catálogo', 'type' => 'catalog', 'value' => '']],
                ['eyebrow' => '', 'title' => 'Bodys', 'limit' => 4, 'source' => ['type' => 'category', 'value' => 'bebes'], 'cta' => ['label' => '', 'type' => 'catalog', 'value' => '']],
            ],
            'benefits' => [['icon' => '🚚', 'title' => 'Envíos', 'text' => 'A todo Chile']],
        ], $over);
    }

    public function test_home_is_empty_until_configured(): void
    {
        $this->assertSame([], $this->api('/home')->assertOk()->json('data'));
    }

    public function test_home_has_the_contract_shape(): void
    {
        $this->admin();
        $this->cat('bebes', ['name' => 'Bebés']);
        $this->put('/sitio-web/ajustes', ['announcement' => '✨ Envíos ✨', 'footer_about' => 'Calidad', 'whatsapp' => '+56 9 2876 0819', 'whatsapp_label' => '+56 9 2876 0819', 'footer_note' => 'Hecho con cariño'])->assertSessionHasNoErrors();
        $this->put('/sitio-web/home', $this->homePayload())->assertSessionHasNoErrors();

        $d = $this->api('/home')->assertOk()->json('data');

        $this->assertSame(['announcement', 'footer_about', 'whatsapp', 'whatsapp_label', 'footer_note'], array_keys($d['site']));
        $this->assertSame('56928760819', $d['site']['whatsapp']);                                   // solo dígitos
        $this->assertSame('Prendas suaves', $d['hero']['text']);                                  // texto plano
        $this->assertSame(['label' => 'Descubrir', 'href' => '/categoria/bebes'], $d['hero']['primary_cta']);
        $this->assertSame(['label' => 'WhatsApp', 'href' => 'https://wa.me/56928760819'], $d['hero']['secondary_cta']);
        $this->assertArrayNotHasKey('image', $d['hero']);                                          // sin imagen, no hay clave
        $this->assertSame([['label' => 'Bebés', 'tagline' => 'Suavidad', 'href' => '/categoria/bebes']], $d['categories']['items']);
        $this->assertSame([['icon' => '🚚', 'title' => 'Envíos', 'text' => 'A todo Chile']], $d['benefits']);
        $this->assertSame(['type' => 'latest'], $d['sections'][0]['source']);
        $this->assertSame(['type' => 'category', 'value' => 'bebes'], $d['sections'][1]['source']);
    }

    public function test_sections_deliver_cta_only_when_it_has_a_label(): void
    {
        $this->admin();
        $this->cat('bebes');
        $this->put('/sitio-web/home', $this->homePayload())->assertSessionHasNoErrors();

        $s = $this->api('/home')->json('data.sections');

        $this->assertSame(['label' => 'Ver catálogo', 'href' => '/catalogo'], $s[0]['cta']);
        $this->assertArrayNotHasKey('cta', $s[1]);                                                 // etiqueta vacía = sin botón
        $this->assertSame(['eyebrow', 'title', 'limit', 'source', 'cta'], array_keys($s[0]));
    }

    public function test_section_cta_destinations_resolve_like_menu_links_and_validate_the_href(): void
    {
        $this->admin();
        $this->cat('bebes');
        SitePage::create(['slug' => 'envios', 'title' => 'Envíos']);
        $cta = fn (array $c) => $this->homePayload(['sections' => [1 => ['cta' => $c]]]);

        $this->put('/sitio-web/home', $cta(['label' => 'Ver bebés', 'type' => 'category', 'value' => 'bebes']))->assertSessionHasNoErrors();
        $this->assertSame('/categoria/bebes', $this->api('/home')->json('data.sections.1.cta.href'));

        $this->put('/sitio-web/home', $cta(['label' => 'Envíos', 'type' => 'page', 'value' => 'envios']))->assertSessionHasNoErrors();
        $this->assertSame('/paginas/envios', $this->api('/home')->json('data.sections.1.cta.href'));

        $this->put('/sitio-web/home', $cta(['label' => 'Niñas', 'type' => 'gender', 'value' => 'niña']))->assertSessionHasNoErrors();
        $this->assertSame('/catalogo?gender=niña', $this->api('/home')->json('data.sections.1.cta.href'));

        foreach (['javascript:alert(1)', 'data:text/html;base64,AAA', '//evil.com'] as $bad) {
            $this->put('/sitio-web/home', $cta(['label' => 'Malo', 'type' => 'link', 'value' => $bad]))->assertSessionHasErrors('sections.1.cta.value');
        }
        // La etiqueta vacía anula el botón: no se guarda ni se valida el destino.
        $this->put('/sitio-web/home', $cta(['label' => '', 'type' => 'link', 'value' => 'javascript:x']))->assertSessionHasNoErrors();
    }

    public function test_home_sections_validate_source_limit_and_order(): void
    {
        $this->admin();
        $this->cat('bebes');
        $sec = fn (array $s) => $this->put('/sitio-web/home', $this->homePayload(['sections' => [$s]]));
        $base = ['title' => 'X', 'limit' => 8, 'source' => ['type' => 'latest'], 'cta' => ['label' => '']];

        $sec(['limit' => 25] + $base)->assertSessionHasErrors('sections.0.limit');
        $sec(['limit' => 0] + $base)->assertSessionHasErrors('sections.0.limit');
        $sec(['source' => ['type' => 'category', 'value' => 'nada']] + $base)->assertSessionHasErrors('sections.0.source.value');
        $sec(['source' => ['type' => 'magia']] + $base)->assertSessionHasErrors('sections.0.source.type');
        $sec(['source' => ['type' => 'gender', 'value' => 'niño']] + $base)->assertSessionHasNoErrors();
        $sec(['limit' => 24, 'source' => ['type' => 'age_group', 'value' => 'bebe']] + $base)->assertSessionHasNoErrors();

        $this->put('/sitio-web/home', $this->homePayload(['sections' => [['title' => 'Primera'] + $base, ['title' => 'Segunda'] + $base]]));
        $this->assertSame(['Primera', 'Segunda'], array_column($this->api('/home')->json('data.sections'), 'title'));

        $this->put('/sitio-web/home', array_merge($this->homePayload(), ['sections' => []]));
        $this->assertSame([], $this->api('/home')->json('data.sections'));                         // vacío = el bloque se oculta
    }

    public function test_home_images_are_absolute_urls_and_only_uploaded_paths_are_accepted(): void
    {
        $this->admin();
        $this->cat('bebes');

        $up = $this->post('/sitio-web/imagenes', ['image' => UploadedFile::fake()->image('hero.jpg', 900, 600)])->assertOk()->json();
        $this->assertMatchesRegularExpression('#^site/[0-9a-f-]+\.jpg$#', $up['path']);
        Storage::disk('public')->assertExists($up['path']);

        $this->put('/sitio-web/home', $this->homePayload(['hero' => ['image' => $up['path']]]))->assertSessionHasNoErrors();
        $this->assertSame('https://sistema.test/storage/' . $up['path'], $this->api('/home')->json('data.hero.image'));

        foreach (['../.env', 'site/../x.jpg', 'https://evil.com/a.jpg', 'catalog/1/a.jpg'] as $bad) {
            $this->put('/sitio-web/home', $this->homePayload(['hero' => ['image' => $bad]]))->assertSessionHasErrors('hero.image');
        }
        $this->post('/sitio-web/imagenes', ['image' => UploadedFile::fake()->image('chica.jpg', 100, 100)])->assertSessionHasErrors('images');
    }

    public function test_a_null_block_is_left_unconfigured_so_the_site_keeps_its_default(): void
    {
        $this->admin();
        $this->cat('bebes');
        $payload = $this->homePayload();
        $payload['hero'] = null;
        $payload['benefits'] = null;

        $this->put('/sitio-web/home', $payload)->assertSessionHasNoErrors();

        $d = $this->api('/home')->json('data');
        $this->assertArrayNotHasKey('hero', $d);
        $this->assertArrayNotHasKey('benefits', $d);
        $this->assertArrayHasKey('sections', $d);
    }

    public function test_whatsapp_must_be_a_phone_number(): void
    {
        $this->admin();

        $this->put('/sitio-web/ajustes', ['whatsapp' => '123'])->assertSessionHasErrors('whatsapp');
        $this->put('/sitio-web/ajustes', ['whatsapp' => ''])->assertSessionHasNoErrors();
        $this->assertArrayNotHasKey('whatsapp', $this->api('/home')->json('data.site'));
    }

    // ---- páginas de contenido ----

    public function test_pages_are_sanitized_and_only_active_ones_are_delivered(): void
    {
        $this->admin();
        $this->post('/sitio-web/paginas', [
            'title' => 'Cambios y devoluciones',
            'body_html' => '<h2 onclick="x()">Plazo</h2><p>10 días <a href="javascript:alert(1)">aquí</a></p><script>alert(1)</script><img src=x onerror=alert(1)><ul><li>Uno</li></ul><h1>No</h1>',
        ])->assertSessionHasNoErrors();
        $this->post('/sitio-web/paginas', ['title' => 'Borrador', 'is_active' => false]);

        $page = SitePage::firstWhere('slug', 'cambios-y-devoluciones');
        $this->assertStringNotContainsString('<script', $page->body_html);          // se limpia ya al guardar

        $list = $this->api('/pages')->assertOk()->json('data');
        $this->assertSame(['cambios-y-devoluciones'], array_column($list, 'slug'));

        $one = $this->api('/pages/cambios-y-devoluciones')->assertOk()->json('data');
        $this->assertSame('<h2>Plazo</h2><p>10 días aquí</p><ul><li>Uno</li></ul>No', $one['body_html']);
        $this->assertSame(['slug', 'title', 'body_html', 'seo', 'updated_at'], array_keys($one));
        $this->assertSame(['title', 'description', 'canonical_path', 'canonical_url'], array_keys($one['seo']));
        $this->assertSame('/paginas/cambios-y-devoluciones', $one['seo']['canonical_path']);

        $this->api('/pages/borrador')->assertNotFound();
        $this->api('/pages/no-existe')->assertNotFound();
    }

    public function test_the_html_is_sanitized_when_delivered_even_if_it_was_stored_dirty(): void
    {
        SitePage::create(['slug' => 'sucia', 'title' => 'Sucia', 'body_html' => '<p>ok</p><script>alert(1)</script><iframe src="x"></iframe>']);

        $this->assertSame('<p>ok</p>', $this->api('/pages/sucia')->json('data.body_html'));
    }

    public function test_a_published_page_cannot_change_its_slug_until_hidden(): void
    {
        $this->admin();
        $page = SitePage::create(['slug' => 'envios', 'title' => 'Envíos']);

        $this->patch("/sitio-web/paginas/{$page->id}", ['title' => 'Envíos', 'slug' => 'despachos'])->assertSessionHasErrors('slug');
        $this->patch("/sitio-web/paginas/{$page->id}", ['title' => 'Envíos', 'slug' => 'despachos', 'is_active' => false])->assertSessionHasNoErrors();
        $this->assertSame('despachos', $page->fresh()->slug);

        $this->post('/sitio-web/paginas', ['title' => 'Otra', 'slug' => 'despachos'])->assertSessionHasErrors('slug');
        $this->post('/sitio-web/paginas', ['title' => 'Otra', 'slug' => 'Con Espacios'])->assertSessionHasErrors('slug');
    }

    // ---- categorías ----

    public function test_categories_have_the_contract_shape_and_hide_internal_data(): void
    {
        $this->admin();
        $up = $this->post('/sitio-web/imagenes', ['image' => UploadedFile::fake()->image('b.jpg', 1200, 400)])->json('path');
        $top = $this->cat('bebes', ['name' => 'Bebés', 'title' => 'Ropa para bebés', 'description' => '<p>Todo <b>suave</b></p><script>x</script>', 'banner_path' => $up, 'banner_alt' => 'Bebés felices', 'seo_title' => 'Bebés | GYC', 'sort_order' => 2]);
        $child = $this->cat('bodys', ['parent_id' => $top->id, 'sort_order' => 1]);
        $this->cat('vacia');                                                                      // sin productos: no sale
        $this->product('body-1', [$child]);

        $list = $this->api('/categories')->assertOk()->json('data');

        $this->assertSame(['bodys', 'bebes'], array_column($list, 'slug'));
        $bebes = $list[1];
        foreach (['slug', 'name', 'title', 'description_html', 'image', 'seo', 'parent_slug', 'product_count', 'sort_order'] as $key) {
            $this->assertArrayHasKey($key, $bebes);
        }
        $this->assertSame('Ropa para bebés', $bebes['title']);
        $this->assertSame('<p>Todo <b>suave</b></p>', $bebes['description_html']);
        $this->assertSame(['url' => 'https://sistema.test/storage/' . $up, 'alt' => 'Bebés felices'], $bebes['image']);
        $this->assertSame('Bebés | GYC', $bebes['seo']['title']);
        $this->assertSame(1, $bebes['product_count']);                                            // cuenta los de su hija
        $this->assertNull($bebes['parent_slug']);
        $this->assertSame('bebes', $list[0]['parent_slug']);
        $this->assertNull($list[0]['image']);

        $json = json_encode($list);
        foreach (['cost', 'wholesale', 'banner_path', 'parent_id', '"stock"'] as $secret) {
            $this->assertStringNotContainsString($secret, $json);
        }
    }

    public function test_hidden_categories_are_404_and_vanish_from_the_list(): void
    {
        $c = $this->cat('oculta', ['is_active' => false]);
        $this->product('p', [$c]);

        $this->api('/categories/oculta')->assertNotFound();
        $this->api('/categories/no-existe')->assertNotFound();
        $this->assertSame([], $this->api('/categories')->json('data'));

        $c->update(['is_active' => true]);
        $this->api('/categories/oculta')->assertOk()->assertJsonPath('data.slug', 'oculta');
    }

    public function test_featured_sort_puts_featured_then_manual_order_then_newest(): void
    {
        $c = $this->cat('bodys');
        $a = $this->product('a', [$c]);
        $b = $this->product('b', [$c]);
        $d = $this->product('d', [$c]);
        $e = $this->product('e', [$c]);
        $this->touchAt($d, 4);
        $this->touchAt($b, 3);
        $this->touchAt($a, 2);
        $this->touchAt($e, 1);                                       // novedades: d, b, a, e

        $slugs = fn () => array_column($this->api('/products?category=bodys&sort=featured')->assertOk()->json('data'), 'slug');

        $this->assertSame(['d', 'b', 'a', 'e'], $slugs());                                        // sin orden manual: novedades

        $this->admin();
        $this->putJson("/categorias/{$c->id}/productos", ['items' => [
            ['id' => $e->id, 'is_featured' => false], ['id' => $a->id, 'is_featured' => true], ['id' => $d->id, 'is_featured' => true], ['id' => $b->id, 'is_featured' => false],
        ]])->assertSessionHasNoErrors();

        $this->assertSame(['a', 'd', 'e', 'b'], $slugs());                                        // destacados (en su orden), luego el resto en el suyo
        $this->assertSame(['d', 'b', 'a', 'e'], array_column($this->api('/products?category=bodys')->json('data'), 'slug'));   // el orden por defecto no cambia
    }

    public function test_manual_order_is_per_category_and_unordered_products_go_last(): void
    {
        $x = $this->cat('x');
        $y = $this->cat('y');
        $p1 = $this->product('p1', [$x, $y]);
        $p2 = $this->product('p2', [$x, $y]);
        $p3 = $this->product('p3', [$x]);
        $this->touchAt($p3, 3);
        $this->touchAt($p2, 2);
        $this->touchAt($p1, 1);

        $this->admin();
        $this->putJson("/categorias/{$x->id}/productos", ['items' => [['id' => $p1->id], ['id' => $p2->id]]]);

        $this->assertSame(['p1', 'p2'], array_slice(array_column($this->api('/products?category=x&sort=featured')->json('data'), 'slug'), 0, 2));
        $this->assertSame(['p2', 'p1'], array_column($this->api('/products?category=y&sort=featured')->json('data'), 'slug'));   // en «y» no hay orden: novedades
    }

    public function test_featured_sort_without_a_category_puts_any_featured_product_first(): void
    {
        $c = $this->cat('bodys');
        $old = $this->product('vieja', [$c]);
        $new = $this->product('nueva', [$c]);
        $this->touchAt($new, 1);

        $this->admin();
        $this->putJson("/categorias/{$c->id}/productos", ['items' => [['id' => $old->id, 'is_featured' => true], ['id' => $new->id]]]);

        $this->assertSame(['vieja', 'nueva'], array_column($this->api('/products?sort=featured')->assertOk()->json('data'), 'slug'));
    }

    public function test_parent_category_listing_includes_children_products(): void
    {
        $top = $this->cat('ropa');
        $child = $this->cat('bodys', ['parent_id' => $top->id]);
        $this->product('del-hijo', [$child]);
        $this->product('del-padre', [$top]);

        $this->assertCount(2, $this->api('/products?category=ropa')->json('data'));
        $this->assertCount(1, $this->api('/products?category=bodys')->json('data'));
        $this->assertSame(2, $this->api('/categories/ropa')->json('data.product_count'));
    }

    public function test_sort_products_endpoint_rejects_foreign_or_repeated_products(): void
    {
        $this->admin();
        $c = $this->cat('bodys');
        $mine = $this->product('mine', [$c]);
        $foreign = $this->product('foreign');

        $this->putJson("/categorias/{$c->id}/productos", ['items' => [['id' => $foreign->id]]])->assertStatus(422);
        $this->putJson("/categorias/{$c->id}/productos", ['items' => [['id' => $mine->id], ['id' => $mine->id]]])->assertStatus(422);

        $this->getJson("/categorias/{$c->id}/productos")->assertOk()->assertJsonPath('products.0.slug', 'mine');
    }

    public function test_category_page_fields_are_saved_sanitized_and_the_slug_of_a_published_one_is_locked(): void
    {
        $this->admin();
        $up = $this->post('/sitio-web/imagenes', ['image' => UploadedFile::fake()->image('b.jpg', 1200, 400)])->json('path');
        $c = $this->cat('bodys');

        $this->patch("/categorias/{$c->id}", ['name' => 'Bodys', 'title' => 'Bodys para bebé', 'description' => '<p>Hola</p><script>x</script>', 'banner_path' => $up, 'is_active' => true])->assertSessionHasNoErrors();
        $c->refresh();
        $this->assertSame(['Bodys para bebé', '<p>Hola</p>', $up], [$c->title, $c->description, $c->banner_path]);

        $this->patch("/categorias/{$c->id}", ['name' => 'Bodys', 'slug' => 'otro', 'is_active' => true])->assertSessionHasErrors('slug');
        $this->patch("/categorias/{$c->id}", ['name' => 'Bodys', 'banner_path' => '../../x.jpg'])->assertSessionHasErrors('banner_path');
        $this->patch("/categorias/{$c->id}", ['name' => 'Bodys', 'slug' => 'otro', 'is_active' => false])->assertSessionHasNoErrors();
    }

    public function test_sitemap_lists_products_categories_and_pages(): void
    {
        $c = $this->cat('bodys');
        $this->product('body-1', [$c]);
        SitePage::create(['slug' => 'envios', 'title' => 'Envíos']);
        SitePage::create(['slug' => 'oculta', 'title' => 'Oculta', 'is_active' => false]);

        $r = $this->api('/sitemap')->assertOk()->json();

        $this->assertSame(['body-1'], array_column($r['data'], 'slug'));
        $this->assertSame(['/categoria/bodys'], array_column($r['categories'], 'canonical_path'));
        $this->assertSame(['/paginas/envios'], array_column($r['pages'], 'canonical_path'));
    }

    // ---- permisos ----

    public function test_only_admins_can_use_the_site_screens(): void
    {
        $c = $this->cat('bodys');
        $this->actingAs(User::factory()->create(['is_admin' => false]));

        $this->get('/sitio-web')->assertForbidden();
        $this->put('/sitio-web/menu', ['header' => [], 'footer' => []])->assertForbidden();
        $this->put('/sitio-web/home', $this->homePayload())->assertForbidden();
        $this->post('/sitio-web/paginas', ['title' => 'X'])->assertForbidden();
        $this->get('/categorias')->assertForbidden();
        $this->patch("/categorias/{$c->id}", ['name' => 'Hackeada'])->assertForbidden();
        $this->putJson("/categorias/{$c->id}/productos", ['items' => []])->assertForbidden();
        $this->assertSame('Bodys', $c->fresh()->name);
    }

    public function test_guests_are_sent_to_login(): void
    {
        $this->get('/sitio-web')->assertRedirect('/login');
    }

    public function test_the_admin_screen_loads_with_the_editable_content_and_a_preview(): void
    {
        $this->admin();
        $this->cat('bodys');
        $this->cat('bebes');
        $this->put('/sitio-web/home', $this->homeWithoutCategoryCards())->assertSessionHasNoErrors();

        $this->get('/sitio-web')->assertOk()->assertInertia(fn ($p) => $p
            ->component('SitioWeb/Index')
            ->where('home.sections.0.cta.label', 'Ver catálogo')
            ->where('options.categories.0.slug', 'bebes')
            ->has('preview.home.sections')->etc());
    }

    // ---- revalidación ----

    public function test_saving_notifies_the_site_with_the_right_event_and_secret(): void
    {
        Http::swap($http = new Factory());
        $http->fake(['*' => Http::response(['ok' => true])]);
        config(['site.revalidate_url' => 'https://gyc.test/api/revalidate', 'site.revalidate_secret' => 's3cret']);
        $this->admin();
        $c = $this->cat('bodys');
        $this->cat('bebes');

        $this->put('/sitio-web/menu', ['header' => [], 'footer' => []]);
        $this->put('/sitio-web/home', $this->homeWithoutCategoryCards());
        $this->put('/sitio-web/ajustes', ['announcement' => 'Hola']);
        $this->patch("/categorias/{$c->id}", ['name' => 'Bodys']);
        $this->post('/sitio-web/paginas', ['title' => 'Envíos']);

        $sent = collect($http->recorded())->map(fn ($pair) => $pair[0]->data());
        $this->assertSame(
            [['menu.updated', '/'], ['home.updated', '/'], ['home.updated', '/'], ['category.updated', '/categoria/bodys'], ['page.updated', '/paginas/envios']],
            $sent->map(fn ($d) => [$d['event'], $d['path']])->all()
        );
        $http->assertSent(fn ($r) => $r->hasHeader('X-Revalidate-Secret', 's3cret'));
    }

    public function test_a_failed_notification_still_saves_and_warns(): void
    {
        Http::swap($http = new Factory());
        $http->fake(['*' => Http::response('boom', 500)]);
        config(['site.revalidate_url' => 'https://gyc.test/api/revalidate']);
        $this->admin();

        $this->put('/sitio-web/ajustes', ['announcement' => 'Guardado'])
            ->assertSessionHas('success')->assertSessionHas('warning');

        $this->assertSame('Guardado', SiteSetting::read('site')['announcement']);
    }

    public function test_without_a_webhook_nothing_is_sent_and_there_is_no_warning(): void
    {
        Http::swap($http = new Factory());
        $http->fake();
        $this->admin();

        $this->put('/sitio-web/ajustes', ['announcement' => 'x'])->assertSessionHas('success')->assertSessionMissing('warning');
        $http->assertNothingSent();
    }
}
