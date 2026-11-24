<?php

namespace Tests\Feature\Publisher;

use App\Services\Publisher\Cost;
use App\Services\Publisher\DraftValidator;

class DraftValidatorTest extends PublisherTestCase
{
    protected function validate(array $draft): array
    {
        $this->fakeMercadoLibre();

        return app(DraftValidator::class)->validate($draft, ['site', 'mercadolibre']);
    }

    protected function withMl(array $changes): array
    {
        $d = $this->validDraft();
        $d['channels']['mercadolibre'] = array_replace($d['channels']['mercadolibre'], $changes);

        return $d;
    }

    protected function withSite(array $changes): array
    {
        $d = $this->validDraft();
        $d['channels']['site'] = array_replace($d['channels']['site'], $changes);

        return $d;
    }

    public function test_a_complete_draft_has_no_errors(): void
    {
        $r = $this->validate($this->validDraft());

        $this->assertSame([], $r['errors']);
    }

    public function test_requires_a_price_and_variants(): void
    {
        $d = $this->validDraft();
        $d['product']['variants'][0]['price'] = 0;
        $this->assertStringContainsString('precio', implode(' ', $this->validate($d)['errors']));

        $d['product']['variants'] = [];
        $this->assertStringContainsString('al menos una variante', implode(' ', $this->validate($d)['errors']));
    }

    public function test_rejects_duplicate_variants(): void
    {
        $d = $this->validDraft();
        $d['product']['variants'][1]['size'] = '0-3 meses';

        $this->assertStringContainsString('repite talla y color', implode(' ', $this->validate($d)['errors']));
    }

    public function test_rejects_ml_title_over_category_limit(): void
    {
        $r = $this->validate($this->withMl(['family_name' => str_repeat('Body Bebé ', 8)]));

        $this->assertStringContainsString('el máximo de la categoría es 60', implode(' ', $r['errors']));
    }

    public function test_rejects_unknown_category(): void
    {
        \Illuminate\Support\Facades\Http::fake(['*' => \Illuminate\Support\Facades\Http::response(['message' => 'nf'], 404)]);

        $r = app(DraftValidator::class)->validate($this->withMl(['category_id' => 'MLC0']), ['mercadolibre']);

        $this->assertStringContainsString('no existe o no se pudo consultar', implode(' ', $r['errors']));
    }

    public function test_requires_mandatory_attributes(): void
    {
        $r = $this->validate($this->withMl(['attributes' => []]));
        $text = implode(' | ', $r['errors']);

        $this->assertStringContainsString('BRAND', $text);
        $this->assertStringContainsString('MODEL', $text);
        $this->assertStringContainsString('GTIN', $text);
        // GENDER es fijo con un solo valor: se completa solo, no se exige.
        $this->assertStringNotContainsString('GENDER', $text);
    }

    public function test_list_attributes_need_a_valid_value_id(): void
    {
        $bad = $this->withMl(['attributes' => [
            ['id' => 'BRAND', 'value_id' => null, 'value_name' => 'GYC'],
            ['id' => 'MODEL', 'value_id' => null, 'value_name' => 'X'],
            ['id' => 'EMPTY_GTIN_REASON', 'value_id' => null, 'value_name' => 'El producto no tiene código'],
        ]]);
        $this->assertStringContainsString('es una lista', implode(' ', $this->validate($bad)['errors']));

        $wrongId = $this->withMl(['attributes' => [
            ['id' => 'BRAND', 'value_id' => null, 'value_name' => 'GYC'],
            ['id' => 'MODEL', 'value_id' => null, 'value_name' => 'X'],
            ['id' => 'EMPTY_GTIN_REASON', 'value_id' => '999', 'value_name' => null],
        ]]);
        $this->assertStringContainsString('no es válido para EMPTY_GTIN_REASON', implode(' ', $this->validate($wrongId)['errors']));
    }

    public function test_rejects_non_editable_and_unknown_attributes(): void
    {
        $d = $this->withMl(['attributes' => array_merge($this->validDraft()['channels']['mercadolibre']['attributes'], [
            ['id' => 'PACKAGE_HEIGHT', 'value_id' => null, 'value_name' => '10 cm'],
            ['id' => 'INVENTADO', 'value_id' => null, 'value_name' => 'x'],
        ])]);
        $text = implode(' | ', $this->validate($d)['errors']);

        $this->assertStringContainsString('PACKAGE_HEIGHT', $text);
        $this->assertStringContainsString('INVENTADO', $text);
    }

    public function test_color_and_size_attributes_are_ignored_with_a_warning(): void
    {
        $d = $this->withMl(['attributes' => array_merge($this->validDraft()['channels']['mercadolibre']['attributes'], [
            ['id' => 'COLOR', 'value_id' => null, 'value_name' => 'Blanco'],
        ])]);
        $r = $this->validate($d);

        $this->assertSame([], $r['errors']);
        $this->assertStringContainsString('COLOR se toma de las variantes', implode(' ', $r['warnings']));
    }

    public function test_variants_must_carry_color_and_size_when_the_category_requires_them(): void
    {
        $d = $this->validDraft();
        $d['product']['variants'][0]['color'] = null;

        $this->assertStringContainsString('no tiene color', implode(' ', $this->validate($d)['errors']));
    }

    public function test_rejects_price_below_category_minimum(): void
    {
        $d = $this->validDraft();
        $d['product']['variants'][0]['price'] = 500;

        $this->assertStringContainsString('es menor que el mínimo', implode(' ', $this->validate($d)['errors']));
    }

    public function test_site_seo_rules(): void
    {
        $long = $this->validate($this->withSite(['seo_title' => str_repeat('a', 75)]));
        $this->assertStringContainsString('seo_title mide 75', implode(' ', $long['errors']));

        $edge = $this->validate($this->withSite(['seo_title' => str_repeat('a', 65)]));
        $this->assertSame([], $edge['errors']);
        $this->assertStringContainsString('lo ideal es hasta 60', implode(' ', $edge['warnings']));

        $slug = $this->validate($this->withSite(['slug' => 'Body Bebé']));
        $this->assertStringContainsString('slug', implode(' ', $slug['errors']));

        $xss = $this->validate($this->withSite(['description_html' => '<p>hola</p><script>alert(1)</script>']));
        $this->assertStringContainsString('scripts', implode(' ', $xss['errors']));
    }

    public function test_cost_uses_cache_prices_and_falls_back_to_opus(): void
    {
        // 1M entrada + 1M salida en Opus 5.5 = 4 + 20
        $this->assertSame(24.0, Cost::usd('claude-opus-5-5', 1_000_000, 1_000_000));
        $this->assertSame(0.2, Cost::usd('claude-opus-5-5', 0, 0, 1_000_000));
        $this->assertSame(5.0, Cost::usd('claude-opus-5-5', 0, 0, 0, 1_000_000));
        $this->assertSame(Cost::usd('claude-opus-5-5', 1000, 1000), Cost::usd('modelo-desconocido', 1000, 1000));
    }

    protected function withMlPrices(array $prices, int $sitePrice = 9990): array
    {
        $d = $this->validDraft();
        foreach ($d['product']['variants'] as $i => &$v) {
            $v['price'] = $sitePrice;
            $v['channel_prices'] = ['mercadolibre' => $prices[$i] ?? null];
        }

        return $d;
    }

    public function test_the_mercado_libre_price_must_be_a_positive_integer_or_empty(): void
    {
        foreach ([0, -5, 'abc', 12.5] as $bad) {
            $d = $this->withMlPrices([$bad]);
            $this->assertStringContainsString('precio inválido en «mercadolibre»', implode(' ', $this->validate($d)['errors']), var_export($bad, true));
        }

        $this->assertSame([], $this->validate($this->withMlPrices([12990, null]))['errors']);   // uno propio y otro igual al sitio
    }

    public function test_the_category_minimum_is_checked_against_the_mercado_libre_price(): void
    {
        // El sitio puede costar menos que el mínimo de ML si el precio de ML sí lo cumple…
        $minErrors = fn (array $d) => array_filter($this->validate($d)['errors'], fn ($e) => str_contains($e, 'mínimo'));
        $this->assertSame([], $minErrors($this->withMlPrices([2000, 2000], sitePrice: 500)));

        // …y al revés: un precio de ML bajo el mínimo falla aunque el del sitio esté bien.
        $errors = implode(' | ', $this->validate($this->withMlPrices([500, null]))['errors']);
        $this->assertStringContainsString('el precio de la variante 1 en Mercado Libre es menor que el mínimo', $errors);
        $this->assertStringNotContainsString('variante 2', $errors);
    }

    public function test_the_draft_schema_and_prompt_describe_per_platform_prices(): void
    {
        $schema = \App\Services\Publisher\DraftSchema::schema(['site', 'mercadolibre']);
        $variant = $schema['properties']['product']['properties']['variants']['items'];

        $this->assertArrayHasKey('channel_prices', $variant['properties']);
        $this->assertContains('channel_prices', $variant['required']);
        $this->assertStringContainsString('NUNCA lo calcules', $variant['properties']['channel_prices']['properties']['mercadolibre']['description']);
        $this->assertStringContainsString('Nunca inventes, calcules ni ajustes estos precios', \App\Services\Publisher\PublisherPrompt::system());
    }
}
