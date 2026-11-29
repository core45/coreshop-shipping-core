<?php

declare(strict_types=1);

use Core45\Shipping\Doctor\ShippingDoctor;
use Core45\Shipping\Enums\ShipmentStatus;
use Core45\Shipping\Models\Shipment;
use Core45\Shipping\Models\ShipmentEvent;
use Core45\Shipping\ShippingHandlerRegistry;
use Core45\Shipping\Tests\Support\ShipmentTesting;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Schema;

it('allows only one active outbound shipment per order line', function (): void {
    $order = ShipmentTesting::lockerOrder();
    Shipment::factory()->for($order)->forLine('bulk')->create();

    expect(fn () => Shipment::factory()->for($order)->forLine('bulk')->create())
        ->toThrow(UniqueConstraintViolationException::class);
});

it('frees the line once the shipment is cancelled or failed, and ignores returns', function (): void {
    $order = ShipmentTesting::lockerOrder();
    $first = Shipment::factory()->for($order)->forLine('bulk')->create();

    $first->update(['status' => ShipmentStatus::Cancelled]);
    Shipment::factory()->for($order)->forLine('bulk')->failed()->create();
    $active = Shipment::factory()->for($order)->forLine('bulk')->create();
    $return = Shipment::factory()->for($order)->forLine('bulk')->asReturn()->create();

    expect($first->fresh()->active_key)->toBeNull()
        ->and($active->active_key)->toBe($order->id.':bulk')
        ->and($return->active_key)->toBeNull();
});

it('keeps separate lines of one order independent', function (): void {
    $order = ShipmentTesting::lockerOrder(separateLocker: true);

    Shipment::factory()->for($order)->forLine('bulk')->create();
    Shipment::factory()->for($order)->forLine(ShipmentTesting::CART_KEY)->create();

    expect(Shipment::query()->where('order_id', $order->id)->whereNotNull('active_key')->count())->toBe(2);
});

it('records a carrier event only once', function (): void {
    $shipment = Shipment::factory()->for(ShipmentTesting::lockerOrder())->create();
    $at = now()->utc()->startOfSecond();
    ShipmentEvent::factory()->for($shipment)->create(['carrier_status' => 'confirmed', 'occurred_at' => $at]);

    expect(fn () => ShipmentEvent::factory()->for($shipment)->create(['carrier_status' => 'confirmed', 'occurred_at' => $at]))
        ->toThrow(UniqueConstraintViolationException::class);
});

it('casts the status to the enum and keeps it as a plain string column', function (): void {
    $shipment = Shipment::factory()->for(ShipmentTesting::lockerOrder())->confirmed()->create();

    expect($shipment->fresh()->status)->toBe(ShipmentStatus::Confirmed)
        ->and(Schema::getColumnType('shipments', 'status'))->not->toBe('enum');
});

it('reports the shipment tables in shipping:doctor', function (): void {
    $this->app->singleton(ShippingHandlerRegistry::class);
    $check = fn () => collect(app(ShippingDoctor::class)->run())->firstWhere('id', 'core.shipments_tables');

    expect($check()->passed)->toBeTrue();

    Schema::drop('shipment_events');

    expect($check()->passed)->toBeFalse()
        ->and($check()->message)->toContain('shipment_events');
});

it('gives the host orders fixture the structured shipping address columns', function (): void {
    expect(Schema::hasColumns('orders', ['shipping_street', 'shipping_postal_code', 'shipping_city']))->toBeTrue();
});
