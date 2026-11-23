<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PublisherProbeTest extends TestCase
{
    public function test_ml_probe_saves_discovery_and_required_attributes(): void
    {
        Storage::fake('local');
        config([
            'services.mercadolibre.token' => 'tok',
            'services.mercadolibre.url' => 'https://api.mercadolibre.com',
        ]);

        Http::fake([
            '*/users/me' => Http::response(['id' => 1, 'nickname' => 'GYC', 'site_id' => 'MLC']),
            '*/domain_discovery/search*' => Http::response([
                ['category_id' => 'MLC123', 'category_name' => 'Bodies', 'domain_name' => 'Baby bodysuits'],
            ]),
            '*/categories/MLC123/attributes' => Http::response([
                ['id' => 'BRAND', 'name' => 'Marca', 'value_type' => 'string', 'tags' => ['required' => true]],
                ['id' => 'COLOR', 'name' => 'Color', 'value_type' => 'string', 'tags' => []],
            ]),
            '*/categories/MLC123' => Http::response(['settings' => ['max_title_length' => 60]]),
        ]);

        $this->artisan('publisher:probe', ['channel' => 'ml'])
            ->expectsOutputToContain('Cuenta ML: GYC')
            ->assertSuccessful();

        $files = Storage::disk('local')->files('probes');
        $this->assertTrue(collect($files)->contains(fn ($f) => str_contains($f, 'ml-domain-discovery')));
        $this->assertTrue(collect($files)->contains(fn ($f) => str_contains($f, 'ml-category-attributes-MLC123')));
    }

    public function test_ml_probe_does_not_refresh_an_expired_token(): void
    {
        config(['services.mercadolibre.token' => 'old']);

        Http::fake(['*/users/me' => Http::response(['message' => 'expired'], 401)]);

        $this->artisan('publisher:probe', ['channel' => 'ml'])
            ->expectsOutputToContain('Token de ML vencido')
            ->assertFailed();

        Http::assertSentCount(1);
    }

    public function test_falabella_probe_finds_leaf_categories_by_query(): void
    {
        Storage::fake('local');
        config([
            'services.falabella.user_id' => 'u@x.cl',
            'services.falabella.api_key' => 'k',
            'services.falabella.url' => 'https://sellercenter-api.falabella.com',
        ]);

        Http::fake(function ($request) {
            return match ($request['Action'] ?? '') {
                'GetCategoryTree' => Http::response(['SuccessResponse' => ['Body' => ['Categories' => ['Category' => [
                    ['Name' => 'Bebé', 'CategoryId' => '1', 'Children' => ['Category' => [
                        ['Name' => 'Bodies', 'CategoryId' => '55', 'AttributeSetId' => '9', 'Children' => []],
                    ]]],
                ]]]]]),
                default => Http::response(['SuccessResponse' => ['Body' => []]]),
            };
        });

        $this->artisan('publisher:probe', ['channel' => 'falabella', '--q' => 'bodies bebe'])
            ->assertSuccessful();

        $this->assertTrue(collect(Storage::disk('local')->files('probes'))
            ->contains(fn ($f) => str_contains($f, 'fb-category-attributes-55')));
    }
}
