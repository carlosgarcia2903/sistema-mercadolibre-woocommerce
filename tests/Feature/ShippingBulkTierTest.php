<?php

namespace Tests\Feature;

use App\Models\ShippingMethod;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ShippingBulkTierTest extends TestCase
{
    use RefreshDatabase;

    public function test_more_than_the_threshold_uses_the_bigger_tier(): void
    {
        $m = ShippingMethod::create(['name' => 'Blue', 'price' => 0, 'rate_tier' => 'S', 'bulk_over_units' => 20, 'bulk_rate_tier' => 'M',
            'region_rates' => ['Valparaíso' => ['S' => 5600, 'M' => 7300]]]);

        $this->assertSame(5600, $m->priceFor(1000, 'Valparaíso', 20));
        $this->assertSame(7300, $m->priceFor(1000, 'Valparaíso', 21));
        $this->assertSame(7300, $m->sellerCost('Valparaíso', 21));

        $m->update(['bulk_over_units' => null]);
        $this->assertSame(5600, $m->priceFor(1000, 'Valparaíso', 100));
    }
}
