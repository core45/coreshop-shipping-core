<?php

declare(strict_types=1);

use Core45\Shipping\Console\ExpireReturnsCommand;
use Core45\Shipping\Enums\ShipmentStatus;
use Core45\Shipping\Models\Shipment;
use Core45\Shipping\Models\ShipmentEvent;
use Core45\Shipping\Shipments\ShipmentService;
use Core45\Shipping\Tests\Feature\Shipments\FakeReturnsCarrier;
use Core45\Shipping\Tests\Support\ShipmentTesting;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;

beforeEach(function (): void {
    config(['coreshop-shipping.order_status_sync' => false]);
    $this->travelTo('2026-11-29 10:00:00');
    $this->carrier = FakeReturnsCarrier::register();
    $this->service = app(ShipmentService::class);
    $this->original = Shipment::factory()
        ->for(ShipmentTesting::lockerOrder(FakeReturnsCarrier::KEY))
        ->delivered()
        ->create(['handler' => FakeReturnsCarrier::KEY]);
});

/**
 * @param  array<string, mixed>  $attributes
 */
function returnRowFor(Shipment $original, array $attributes = [], ?string $expiresAt = '2026-11-20T10:00:00+00:00'): Shipment
{
    return Shipment::factory()->for($original->order)->create([
        'handler' => $original->handler,
        'line_key' => $original->line_key,
        'is_return' => true,
        'status' => ShipmentStatus::Created,
        'external_id' => 'RET-OLD',
        'tracking_number' => 'RT-OLD',
        'meta' => array_filter(['return_of' => $original->id, 'return_code' => 'OLD', ShipmentService::RETURN_EXPIRES_AT => $expiresAt]),
        ...$attributes,
    ]);
}

it('does not count a registered return that expired unused as open, so a new return can be created', function (): void {
    $expired = returnRowFor($this->original);

    expect($this->service->isExpiredUnusedReturn($expired))->toBeTrue()
        ->and($this->service->hasOpenReturn($this->original))->toBeFalse();

    $new = $this->service->createReturn($this->original);

    expect($new->id)->not->toBe($expired->id)
        ->and($new->external_id)->toBe('RET-'.$this->original->id.'-1')
        ->and($this->carrier->calls)->toBe(1);
});

it('keeps counting a return as open while it is valid, on its way, or of unknown outcome', function (array $attributes, ?string $expiresAt): void {
    returnRowFor($this->original, $attributes, $expiresAt);

    expect($this->service->hasOpenReturn($this->original))->toBeTrue();
})->with([
    'not expired yet' => [[], '2026-12-13T10:00:00+00:00'],
    'dropped off (in transit)' => [['status' => ShipmentStatus::InTransit], '2026-11-20T10:00:00+00:00'],
    'outcome unknown (no carrier id)' => [['external_id' => null, 'tracking_number' => null], null],
    'no expiry known' => [[], null],
]);

it('cancels expired unused returns with a local event and a note, and leaves the others alone', function (): void {
    $expired = returnRowFor($this->original);
    $valid = returnRowFor($this->original, ['external_id' => 'RET-VALID'], '2026-12-13T10:00:00+00:00');
    $onItsWay = returnRowFor($this->original, ['external_id' => 'RET-MOVING', 'status' => ShipmentStatus::InTransit]);

    $this->artisan(ExpireReturnsCommand::NAME)->assertSuccessful();

    $expired->refresh();
    $event = ShipmentEvent::query()->where('shipment_id', $expired->id)->sole();

    expect($expired->status)->toBe(ShipmentStatus::Cancelled)
        // A neutral note, not an error: nothing failed.
        ->and($expired->note)->toBe(__('coreshop-shipping::shipments.notes.return_expired', ['date' => '20.11.2026 10:00']))
        ->and($expired->error)->toBeNull()
        ->and($event->is_local)->toBeTrue()
        ->and($event->status)->toBe(ShipmentStatus::Cancelled)
        ->and($event->payload)->toMatchArray(['source' => 'expired'])
        ->and($valid->fresh()->status)->toBe(ShipmentStatus::Created)
        ->and($onItsWay->fresh()->status)->toBe(ShipmentStatus::InTransit);

    // A second run changes nothing more.
    $this->artisan(ExpireReturnsCommand::NAME)->assertSuccessful();
    expect(ShipmentEvent::query()->where('shipment_id', $expired->id)->count())->toBe(1);
});

it('schedules the sweep daily on one server', function (): void {
    $events = collect(app(Schedule::class)->events())
        ->filter(fn (ScheduledEvent $event): bool => str_contains((string) $event->command, ExpireReturnsCommand::NAME));

    expect($events)->toHaveCount(1)
        ->and($events->first()->onOneServer)->toBeTrue()
        ->and($events->first()->expression)->toBe('40 4 * * *');
});
