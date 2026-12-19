<?php

namespace Tests\Feature;

use App\Mail\NuevaOrdenFalabella;
use Tests\TestCase;

class FalabellaEmailShippingTest extends TestCase
{
    private function orden(?array $shipping): array
    {
        return ['order_id' => '1', 'customer' => 'Ana', 'status' => 'pending', 'pdf_path' => null, 'total' => 17990, 'shipping' => $shipping,
            'items' => [['name' => 'Pack', 'size' => null, 'quantity' => 1, 'unit_price' => 17990, 'total' => 17990]]];
    }

    public function test_the_email_shows_the_shipping_type(): void
    {
        $html = (new NuevaOrdenFalabella($this->orden(['mode' => 'seller', 'label' => 'Envío directo por seller', 'detail' => 'Domicilio'])))->render();

        $this->assertStringContainsString('Tipo de envío:', $html);
        $this->assertStringContainsString('Envío directo por seller', $html);
    }

    public function test_the_email_still_renders_without_shipping_data(): void
    {
        $html = (new NuevaOrdenFalabella($this->orden(null)))->render();

        $this->assertStringNotContainsString('Tipo de envío', $html);
    }
}
