<?php

namespace Tests\Unit;

use App\Support\FalabellaShipping;
use PHPUnit\Framework\TestCase;

class FalabellaShippingTest extends TestCase
{
    private function raw(string $type, string $provider, string $method): array
    {
        return ['items' => [['ShippingProviderType' => $type, 'ShipmentProvider' => $provider, 'DeliveryMethod' => $method]]];
    }

    public function test_direct_seller_shipping(): void
    {
        $r = FalabellaShipping::describe($this->raw('direct', 'falaflex', 'Home_delivery'));

        $this->assertSame('seller', $r['mode']);
        $this->assertSame('Envío directo por seller', $r['label']);
    }

    public function test_falabella_pickup_point(): void
    {
        $r = FalabellaShipping::describe($this->raw('clickandcollect', 'home delivery corp', 'Collect'));

        $this->assertSame('falabella', $r['mode']);
        $this->assertSame('Envío Falabella', $r['label']);
        $this->assertSame('Punto de entrega', $r['detail']);
    }

    public function test_falabella_home_delivery_regular_and_nextday(): void
    {
        $this->assertSame('Domicilio', FalabellaShipping::describe($this->raw('regular', 'home delivery corp', 'Home_delivery'))['detail']);
        $this->assertSame('Domicilio · Next day', FalabellaShipping::describe($this->raw('nextday', 'home delivery corp', 'Home_delivery'))['detail']);
    }

    public function test_orders_without_shipping_data_return_null(): void
    {
        $this->assertNull(FalabellaShipping::describe(null));
        $this->assertNull(FalabellaShipping::describe(['items' => []]));
        $this->assertNull(FalabellaShipping::describe($this->raw('', '', '')));
    }
}
