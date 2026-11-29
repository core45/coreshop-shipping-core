<?php

declare(strict_types=1);

use App\Models\Order;
use App\Models\Shipping;
use Core45\Shipping\Contracts\ResolvesOrderShipmentLines;
use Core45\Shipping\ShippingHandlerRegistry;
use Core45\Shipping\Tests\Support\FakeShippingHandler;
use Core45\Shipping\Tests\Support\ShipmentTesting;

beforeEach(function (): void {
    ShipmentTesting::registerFakeCarrier();
    app(ShippingHandlerRegistry::class)->extend(new FakeShippingHandler(key: 'fake_courier', requiresDeliveryPoint: false));
});

function shipmentLines(Order $order): array
{
    return app(ResolvesOrderShipmentLines::class)->lines($order);
}

it('reads the bulk locker point from the shipping-core snapshot', function (): void {
    $lines = shipmentLines(ShipmentTesting::lockerOrder());

    expect($lines)->toHaveCount(1)
        ->and($lines[0]->key)->toBe('bulk')
        ->and($lines[0]->handler)->toBe('fake_shipments')
        ->and($lines[0]->targetPointCode)->toBe('WAW01M');
});

it('falls back to the legacy point for a locker handler', function (): void {
    $order = ShipmentTesting::lockerOrder(attributes: ['data' => ['paczkomat' => ['delivery_point' => ['name' => 'KRA02M']]]]);

    expect(shipmentLines($order)[0]->targetPointCode)->toBe('KRA02M');
});

it('never gives a courier line a stale legacy locker point', function (): void {
    $order = ShipmentTesting::lockerOrder('fake_courier', ['data' => ['paczkomat' => ['delivery_point' => ['name' => 'KRA02M']]]]);

    $lines = shipmentLines($order);

    expect($lines)->toHaveCount(1)
        ->and($lines[0]->handler)->toBe('fake_courier')
        ->and($lines[0]->targetPointCode)->toBeNull();
});

it('lists a separate locker line with the shared point and skips ordinary methods', function (): void {
    $order = ShipmentTesting::lockerOrder(separateLocker: true);
    $order->update(['shipping_id' => Shipping::factory()->create(['handler' => null])->id]);

    $lines = shipmentLines($order->fresh());

    expect($lines)->toHaveCount(1)
        ->and($lines[0]->key)->toBe(ShipmentTesting::CART_KEY)
        ->and($lines[0]->handler)->toBe('fake_shipments')
        ->and($lines[0]->targetPointCode)->toBe('WAW01M');
});
