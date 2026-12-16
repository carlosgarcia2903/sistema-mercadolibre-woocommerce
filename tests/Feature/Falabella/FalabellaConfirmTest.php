<?php

namespace Tests\Feature\Falabella;

use App\Models\Order;
use App\Services\FalabellaService;

class FalabellaConfirmTest extends FalabellaTestCase
{
    protected function order(string $status = 'pending'): Order
    {
        return Order::create(['platform' => 'falabella', 'platform_order_id' => '1177', 'status' => $status, 'total' => 17990, 'ordered_at' => now()]);
    }

    protected function items(string $status): array
    {
        return ['SuccessResponse' => ['Head' => ['RequestAction' => 'GetOrderItems'], 'Body' => ['OrderItems' => ['OrderItem' => [
            ['OrderItemId' => '9001', 'Status' => $status, 'ShipmentProvider' => 'Blue Express', 'PackageId' => 'PK1'],
        ]]]]];
    }

    public function test_confirming_records_who_and_when(): void
    {
        $this->fakeFalabella(['GetOrderItems' => $this->items('pending'), 'SetStatusToReadyToShip' => $this->accepted('SetStatusToReadyToShip', 'x')]);
        $order = $this->order();

        $res = app(FalabellaService::class)->confirmOrder($order, 'auto');

        $this->assertTrue($res['ok']);
        $order->refresh();
        $this->assertSame('ready_to_ship', $order->status);
        $this->assertSame('auto', $order->confirmed_via);
        $this->assertNotNull($order->confirmed_at);
        $this->assertCount(1, $this->callsTo('SetStatusToReadyToShip'));
    }

    public function test_the_manual_confirmation_defaults_to_manual(): void
    {
        $this->fakeFalabella(['GetOrderItems' => $this->items('pending'), 'SetStatusToReadyToShip' => $this->accepted('SetStatusToReadyToShip', 'x')]);
        $order = $this->order();

        app(FalabellaService::class)->confirmOrder($order);

        $this->assertSame('manual', $order->fresh()->confirmed_via);
    }

    public function test_an_order_that_is_no_longer_pending_is_not_confirmed_again(): void
    {
        $this->fakeFalabella(['GetOrderItems' => $this->items('ready_to_ship')]);
        $order = $this->order();

        $res = app(FalabellaService::class)->confirmOrder($order, 'auto');

        $this->assertFalse($res['ok']);
        $this->assertNull($order->fresh()->confirmed_at);
        $this->assertCount(0, $this->callsTo('SetStatusToReadyToShip'));
    }

    public function test_a_rejected_confirmation_changes_nothing(): void
    {
        $this->fakeFalabella(['GetOrderItems' => $this->items('pending'), 'SetStatusToReadyToShip' => $this->errorResponse('E999', 'E999: rechazado')]);
        $order = $this->order();

        $res = app(FalabellaService::class)->confirmOrder($order, 'auto');

        $this->assertFalse($res['ok']);
        $order->refresh();
        $this->assertSame('pending', $order->status);
        $this->assertNull($order->confirmed_via);
    }
}
