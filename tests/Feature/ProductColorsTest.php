<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ProductColorsTest extends TestCase
{
    use RefreshDatabase;

    protected function product(string $slug, int $price = 4990): Product
    {
        $p = Product::create(['name' => "Ajuar {$slug}", 'source' => Product::SOURCE_CATALOG, 'status' => 'active', 'slug' => $slug, 'price' => 0]);
        $p->variants()->create(['size' => 'T0', 'color' => '', 'sale_price' => $price, 'stock' => 2]);
        Storage::disk('public')->put("catalog/{$p->id}/a.jpg", 'x');
        $p->images()->create(['path' => "catalog/{$p->id}/a.jpg", 'sort_order' => 0, 'width' => 800, 'height' => 800]);

        return $p;
    }

    public function test_merges_products_into_color_variants_and_keeps_old_urls(): void
    {
        Storage::fake('public');
        Storage::fake('local');
        config(['site.api_token' => 'secreto', 'site.hide_out_of_stock' => false]);
        $white = $this->product('ajuar-blanco');
        $pink = $this->product('ajuar-rosado');
        $variant = $pink->variants()->first();

        $this->actingAs(User::factory()->create())->post('/catalogo/merge-colors', [
            'name' => 'Ajuar de algodón',
            'items' => [['product_id' => $white->id, 'color' => 'Blanco'], ['product_id' => $pink->id, 'color' => 'Rosado']],
        ])->assertSessionHasNoErrors();

        $this->assertSame($white->id, $variant->fresh()->product_id);
        $this->assertSame('archived', $pink->fresh()->status);
        $image = $white->images()->where('color', 'Rosado')->first();
        $this->assertStringContainsString('ajuar-de-algodon-rosado', $image->path);
        $this->assertSame('Ajuar de algodón color Rosado', $image->alt_text);
        Storage::disk('public')->assertExists($image->path);

        $data = $this->withToken('secreto')->getJson('/api/v1/products/ajuar-rosado')->assertOk()->json('data');
        $this->assertSame('ajuar-de-algodon', $data['slug']);
        $this->assertSame(['Blanco', 'Rosado'], array_column($data['colors'], 'name'));
        $this->assertSame('#F4ABC4', $data['colors'][1]['hex']);
        $this->assertStringContainsString('rosado', $data['colors'][1]['image']['url']);
    }

    public function test_copies_a_photo_from_the_bank_to_another_product(): void
    {
        Storage::fake('public');
        $source = $this->product('origen');
        $jpg = \Illuminate\Http\UploadedFile::fake()->image('a.jpg', 800, 800)->getContent();
        Storage::disk('public')->put($source->images()->first()->path, $jpg);
        $target = $this->product('destino');
        $user = User::factory()->create();
        $path = $source->images()->first()->path;

        $this->actingAs($user)->getJson('/banco-imagenes/lista?q=origen')->assertOk()->assertJsonPath('total', 1);
        $this->actingAs($user)->post("/catalogo/products/{$target->id}/images/from-bank", ['paths' => [$path], 'color' => 'Rojo'])->assertSessionHasNoErrors();

        $copy = $target->images()->where('color', 'Rojo')->first();
        $this->assertNotSame($path, $copy->path);
        Storage::disk('public')->assertExists($path);
        $this->actingAs($user)->post("/catalogo/products/{$target->id}/images/from-bank", ['paths' => ['../.env']])->assertSessionHasErrors('images');
    }

    public function test_deletes_the_selected_products(): void
    {
        Storage::fake('public');
        $a = $this->product('uno');
        $b = $this->product('dos');
        $keep = $this->product('tres');

        $this->actingAs(User::factory()->create())->post('/catalogo/delete-products', ['ids' => [$a->id, $b->id]])->assertSessionHasNoErrors();

        $this->assertSame([$keep->id], Product::catalog()->pluck('id')->all());
        Storage::disk('public')->assertMissing("catalog/{$a->id}/a.jpg");
    }

    public function test_the_site_follows_the_order_set_by_the_owner(): void
    {
        Storage::fake('public');
        config(['site.api_token' => 'secreto', 'site.hide_out_of_stock' => false]);
        $a = $this->product('uno');
        $b = $this->product('dos');
        $c = $this->product('tres');

        $this->actingAs(User::factory()->create())->post('/catalogo/positions', ['ids' => [$b->id, $c->id, $a->id]])->assertSessionHasNoErrors();

        $slugs = $this->withToken('secreto')->getJson('/api/v1/products?sort=newest')->assertOk()->json('data.*.slug');
        $this->assertSame(['dos', 'tres', 'uno'], $slugs);
    }

    public function test_duplicates_a_product_as_an_independent_draft(): void
    {
        Storage::fake('public');
        $p = $this->product('original');

        $this->actingAs(User::factory()->create())->post("/catalogo/products/{$p->id}/duplicate")->assertSessionHasNoErrors();

        $copy = Product::catalog()->where('id', '!=', $p->id)->first();
        $this->assertSame(['draft', 'Ajuar original (copia)'], [$copy->status, $copy->name]);
        $this->assertSame(0, $copy->variants()->first()->stock);
        $this->assertNotSame($p->images()->first()->path, $copy->images()->first()->path);
        Storage::disk('public')->assertExists($copy->images()->first()->path);
    }

    public function test_each_color_gets_its_own_photo(): void
    {
        $p = $this->product('fotos');
        $p->images()->first()->update(['color' => 'Rojo']);
        $p->images()->create(['path' => "catalog/{$p->id}/b.jpg", 'color' => 'Gris', 'sort_order' => 1, 'width' => 800, 'height' => 800]);

        $this->assertStringEndsWith('b.jpg', $p->fresh()->imagesFor('Gris')->first()->path);
    }

    public function test_adds_a_color_with_the_same_sizes(): void
    {
        Storage::fake('public');
        $p = $this->product('ajuar');
        $p->variants()->first()->update(['color' => 'Blanco']);

        $this->actingAs(User::factory()->create())->post("/catalogo/products/{$p->id}/colors", ['color' => 'Naranjo'])->assertSessionHasNoErrors();

        $new = $p->variants()->where('color', 'Naranjo')->first();
        $this->assertSame('T0', $new->size);
        $this->assertSame(0, $new->stock);
    }
}
