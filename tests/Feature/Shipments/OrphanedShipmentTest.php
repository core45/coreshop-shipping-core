<?php

declare(strict_types=1);

use Core45\Shipping\Enums\ShipmentStatus;
use Core45\Shipping\Models\Shipment;
use Core45\Shipping\Models\ShipmentEvent;
use Core45\Shipping\Shipments\Data\TrackingEvent;
use Core45\Shipping\Shipments\Data\TrackingResult;
use Core45\Shipping\Shipments\ShipmentService;
use Core45\Shipping\Tests\Support\ShipmentTesting;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;

/**
 * Force-deleting an order keeps its shipments and their events (the carrier audit trail and
 * any cash on delivery): shipments.order_id is set to NULL instead of cascading.
 */
beforeEach(function (): void {
    // Order status sync and the tracking mail stay on: they must cope with a missing order.
    config(['coreshop-shipping.order_status_sync' => true]);
    $this->carrier = ShipmentTesting::registerFakeCarrier();
    $this->service = app(ShipmentService::class);
});

it('sets shipments.order_id to NULL when the order is deleted', function (): void {
    $foreignKey = collect(Schema::getForeignKeys('shipments'))
        ->first(fn (array $key): bool => $key['columns'] === ['order_id']);

    expect($foreignKey)->not->toBeNull()
        ->and(strtolower((string) $foreignKey['on_delete']))->toBe('set null')
        ->and(collect(Schema::getColumns('shipments'))->firstWhere('name', 'order_id')['nullable'])->toBeTrue();
});

it('keeps the shipment and its events when the order is force-deleted, and tracking still applies', function (): void {
    $order = ShipmentTesting::lockerOrder();
    $shipment = Shipment::factory()->for($order)->create(['cod_amount' => 1250]);
    ShipmentEvent::factory()->for($shipment)->create(['carrier_status' => 'created', 'occurred_at' => Carbon::parse('2026-11-28 09:00:00', 'UTC')]);

    $order->forceDelete();

    $orphan = $shipment->fresh();
    expect($orphan)->not->toBeNull()
        ->and($orphan->order_id)->toBeNull()
        ->and($orphan->cod_amount)->toBe(1250)
        ->and(ShipmentEvent::query()->where('shipment_id', $shipment->id)->count())->toBe(1);

    $this->carrier->tracking = new TrackingResult([
        new TrackingEvent('delivered', Carbon::parse('2026-11-28 12:00:00', 'UTC'), ShipmentStatus::Delivered),
    ], trackingNumber: '600000000000000000000099');

    $refreshed = $this->service->refresh($orphan);

    expect($refreshed->status)->toBe(ShipmentStatus::Delivered)
        ->and($refreshed->tracking_number)->toBe('600000000000000000000099')
        ->and($refreshed->active_key)->toBeNull()
        ->and(ShipmentEvent::query()->where('shipment_id', $shipment->id)->count())->toBe(2);
});

it('gives a shipment without an order no active key', function (): void {
    $first = Shipment::factory()->create(['order_id' => null]);
    $second = Shipment::factory()->create(['order_id' => null]);

    expect($first->active_key)->toBeNull()
        ->and($second->active_key)->toBeNull();
});
