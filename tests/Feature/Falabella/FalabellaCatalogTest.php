<?php

namespace Tests\Feature\Falabella;

use App\Services\Channels\FalabellaCatalog;
use App\Services\FalabellaApiException;

class FalabellaCatalogTest extends FalabellaTestCase
{
    protected function catalog(): FalabellaCatalog
    {
        return app(FalabellaCatalog::class);
    }

    public function test_the_category_tree_is_flattened_to_its_leaves_with_full_paths(): void
    {
        $this->fakeFalabella();

        $leaves = collect($this->catalog()->leaves());

        $this->assertGreaterThan(5, $leaves->count());
        $leaf = $leaves->firstWhere('id', '2757');
        $this->assertSame('Alimentos y bebidas > Alimentos preparados|en conserva > Productos hechos con huevos|lácteos > Productos a base de leche no listos para comer|beber congelados', $leaf['path']);
        $this->assertSame('22', $leaf['attribute_set_id']);
        $this->assertNull($leaves->firstWhere('id', '1'), 'Una categoría con hijos no es hoja');   // «Alimentos y bebidas» no se publica
        $this->assertTrue($leaves->every(fn ($l) => $l['id'] !== '' && $l['path'] !== ''));
    }

    public function test_search_ignores_accents_and_case_and_ranks_by_matching_words(): void
    {
        $this->fakeFalabella();

        $byAccentless = $this->catalog()->search('LACTEOS congelados');
        $this->assertSame('2757', $byAccentless[0]['id']);

        $this->assertSame([], $this->catalog()->search('xyzxyz'));
        $this->assertSame([], $this->catalog()->search('a b'));            // palabras muy cortas no cuentan
        $this->assertLessThanOrEqual(2, count($this->catalog()->search('bebes', 2)));
    }

    public function test_attributes_are_normalized_from_the_real_response(): void
    {
        $this->fakeFalabella();

        $attrs = collect($this->catalog()->attributes('2757'))->keyBy('id');

        // Lista con opciones reales: «Nuevo» es el valor de ConditionType en Chile.
        $this->assertSame('list', $attrs['ConditionType']['type']);
        $this->assertContains('Nuevo', array_column($attrs['ConditionType']['values'], 'name'));
        $this->assertTrue($attrs['ConditionType']['required']);

        // Lo que el publicador completa solo no se le pide a Claude.
        foreach (['Name', 'Brand', 'Description', 'PackageWeight', 'SellerSku', 'ConditionType'] as $handled) {
            $this->assertFalse($attrs[$handled]['editable'], $handled);
        }

        // Atributos propios de la categoría: obligatorios y editables.
        $this->assertTrue($attrs['RegistroSanitario']['required']);
        $this->assertTrue($attrs['RegistroSanitario']['editable']);
        $this->assertSame('list', $attrs['UnidadDeMedida']['type']);
        $this->assertNotEmpty($attrs['UnidadDeMedida']['values']);

        // Variation es obligatorio en esta categoría; ParentSku/SellerSku no son atributos de variación.
        $this->assertTrue($attrs['Variation']['required']);
        $this->assertTrue($attrs['Variation']['allow_variations']);
        $this->assertFalse($attrs['SellerSku']['allow_variations']);
    }

    public function test_hints_drop_the_english_half_of_bilingual_descriptions(): void
    {
        $this->fakeFalabella();

        $hint = collect($this->catalog()->attributes('2757'))->firstWhere('id', 'ConditionType')['hint'];

        $this->assertNotNull($hint);
        $this->assertStringNotContainsString('//', $hint);
    }

    public function test_a_category_with_the_variation_attribute_does_not_support_variations(): void
    {
        $this->fakeFalabella();

        $this->assertFalse($this->catalog()->supportsVariations('2757'));
    }

    public function test_brand_lookup_ignores_accents_and_case(): void
    {
        $this->fakeFalabella();

        $this->assertSame('GENERICO', $this->catalog()->brand('genérico')['name']);
        $this->assertSame('GENERICO', $this->catalog()->brand('  GENERICO ')['name']);
        $this->assertNull($this->catalog()->brand('GYC'));     // la marca propia no existe en Falabella
    }

    public function test_catalog_data_is_cached_between_calls(): void
    {
        $this->fakeFalabella();

        $this->catalog()->leaves();
        $this->catalog()->leaves();
        $this->catalog()->attributes('2757');
        $this->catalog()->attributes('2757');
        $this->catalog()->brand('GENERICO');
        $this->catalog()->brand('otra');

        $this->assertCount(1, $this->callsTo('GetCategoryTree'));
        $this->assertCount(1, $this->callsTo('GetCategoryAttributes'));
        $this->assertCount(1, $this->callsTo('GetBrands'));
    }

    public function test_stale_cache_is_served_if_falabella_fails(): void
    {
        $this->fakeFalabella();
        $this->catalog()->leaves();

        $this->fakeFalabella(['GetCategoryTree' => [$this->errorResponse('9', 'caído'), 500]]);
        $this->travel(8)->days();

        $this->assertNotEmpty($this->catalog()->leaves());   // sirve la copia vieja en vez de romper
    }

    public function test_without_any_cache_a_failure_propagates(): void
    {
        $this->fakeFalabella(['GetCategoryTree' => [$this->errorResponse('9', 'caído'), 500]]);

        $this->expectException(FalabellaApiException::class);
        $this->catalog()->leaves();
    }
}
