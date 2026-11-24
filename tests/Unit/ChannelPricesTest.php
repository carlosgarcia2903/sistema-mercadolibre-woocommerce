<?php

namespace Tests\Unit;

use App\Support\ChannelPrices;
use PHPUnit\Framework\TestCase;

class ChannelPricesTest extends TestCase
{
    public function test_a_platform_uses_its_own_price_or_falls_back_to_the_site_price(): void
    {
        $v = ['price' => 9990, 'channel_prices' => ['mercadolibre' => 12990]];

        $this->assertSame(12990, ChannelPrices::price($v, 'mercadolibre'));
        $this->assertSame(9990, ChannelPrices::price($v, 'falabella'));                       // sin precio propio: el del sitio
        $this->assertSame(9990, ChannelPrices::price(['price' => 9990], 'mercadolibre'));      // sin channel_prices
        $this->assertSame(9990, ChannelPrices::price(['price' => 9990, 'channel_prices' => ['mercadolibre' => null]], 'mercadolibre'));
        $this->assertSame(9990, ChannelPrices::price(['price' => 9990, 'channel_prices' => ['mercadolibre' => 0]], 'mercadolibre'));
        $this->assertSame(0, ChannelPrices::price([], 'mercadolibre'));
    }

    public function test_has_own_tells_a_real_price_from_the_same_as_the_site(): void
    {
        $this->assertTrue(ChannelPrices::hasOwn(['channel_prices' => ['mercadolibre' => 5000]], 'mercadolibre'));
        $this->assertFalse(ChannelPrices::hasOwn(['channel_prices' => ['mercadolibre' => null]], 'mercadolibre'));
        $this->assertFalse(ChannelPrices::hasOwn(['price' => 1], 'mercadolibre'));
    }

    public function test_it_finds_a_variant_ignoring_case_and_spaces(): void
    {
        $payload = ['product' => ['variants' => [
            ['size' => '3-6 meses', 'color' => 'Blanco', 'price' => 9990, 'channel_prices' => ['mercadolibre' => 12990]],
            ['size' => '3-6 meses', 'color' => 'Rojo', 'price' => 9990],
        ]]];

        $this->assertSame(12990, ChannelPrices::forVariant($payload, ' 3-6 MESES ', 'blanco', 'mercadolibre', 1));
        $this->assertSame(9990, ChannelPrices::forVariant($payload, '3-6 meses', 'Rojo', 'mercadolibre', 1));
        $this->assertSame(777, ChannelPrices::forVariant($payload, 'RN', 'Azul', 'mercadolibre', 777));   // variante desconocida: el respaldo
    }

    public function test_a_new_version_without_channel_prices_keeps_the_previous_ones(): void
    {
        $previous = ['product' => ['variants' => [
            ['size' => 'S', 'color' => 'Rojo', 'price' => 1000, 'channel_prices' => ['mercadolibre' => 1500]],
            ['size' => 'M', 'color' => 'Rojo', 'price' => 1000, 'channel_prices' => ['mercadolibre' => 1600]],
        ]]];
        $incoming = ['product' => ['variants' => [
            ['size' => 's', 'color' => 'rojo', 'price' => 1000],                                                  // no trae: se conserva
            ['size' => 'M', 'color' => 'Rojo', 'price' => 1000, 'channel_prices' => ['mercadolibre' => 1800]],   // trae uno explícito: gana
            ['size' => 'L', 'color' => 'Rojo', 'price' => 1000],                                                  // variante nueva: nada que heredar
        ]]];

        $out = ChannelPrices::carryOver($previous, $incoming)['product']['variants'];

        $this->assertSame(1500, $out[0]['channel_prices']['mercadolibre']);
        $this->assertSame(1800, $out[1]['channel_prices']['mercadolibre']);
        $this->assertArrayNotHasKey('channel_prices', $out[2]);
    }
}
