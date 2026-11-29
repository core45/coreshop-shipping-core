<?php

declare(strict_types=1);

use Core45\Shipping\Enums\ShipmentStatus;
use Core45\Shipping\Events\ShipmentCreated;
use Core45\Shipping\Events\ShipmentStatusChanged;
use Core45\Shipping\Exceptions\ShipmentOperationFailed;
use Core45\Shipping\Models\Shipment;
use Core45\Shipping\Models\ShipmentEvent;
use Core45\Shipping\Shipments\Data\ShipmentOptions;
use Core45\Shipping\Shipments\Data\TrackingEvent;
use Core45\Shipping\Shipments\Data\TrackingResult;
use Core45\Shipping\Shipments\ShipmentService;
use Core45\Shipping\ShippingHandlerRegistry;
use Core45\Shipping\Tests\Support\FakeShippingHandler;
use Core45\Shipping\Tests\Support\ShipmentTesting;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

beforeEach(function (): void {
    config(['coreshop-shipping.order_status_sync' => false]);
    $this->carrier = ShipmentTesting::registerFakeCarrier();
    $this->service = app(ShipmentService::class);
});

function trackingAt(string $carrierStatus, string $time, ?ShipmentStatus $status): TrackingEvent
{
    return new TrackingEvent($carrierStatus, Carbon::parse($time, 'UTC'), $status);
}

it('creates a shipment for the bulk locker line with the claimed row, reference and options', function (): void {
    Event::fake([ShipmentCreated::class]);
    $order = ShipmentTesting::lockerOrder();

    $shipment = $this->service->create($order, 'bulk', new ShipmentOptions(parcelTemplate: 'medium', sendingMethod: 'dispatch_order'));

    $request = $this->carrier->createRequests[0];
    expect($shipment->status)->toBe(ShipmentStatus::Created)
        ->and($shipment->external_id)->toBe('EXT-'.$shipment->id)
        ->and($shipment->target_point_code)->toBe('WAW01M')
        ->and($shipment->reference)->toBe($order->uuid)
        ->and($request->shipment->id)->toBe($shipment->id)
        ->and($request->parcelTemplate)->toBe('medium')
        ->and($request->sendingMethod)->toBe('dispatch_order')
        ->and($shipment->meta['options']['parcel_template'])->toBe('medium');
    Event::assertDispatched(ShipmentCreated::class, fn (ShipmentCreated $event): bool => $event->shipment->is($shipment));
});

it('uses the handler defaults when the admin picks nothing', function (): void {
    $this->service->create(ShipmentTesting::lockerOrder(), 'bulk');

    expect($this->carrier->createRequests[0]->parcelTemplate)->toBe('small')
        ->and($this->carrier->createRequests[0]->sendingMethod)->toBe('parcel_locker');
});

it('gives every locker line its own shipment and a distinct reference', function (): void {
    $order = ShipmentTesting::lockerOrder(separateLocker: true);

    expect(array_map(fn ($line) => $line->key, $this->service->creatableLines($order)))->toBe(['bulk', ShipmentTesting::CART_KEY]);

    $bulk = $this->service->create($order, 'bulk');
    $separate = $this->service->create($order, ShipmentTesting::CART_KEY);

    expect($separate->reference)->toBe($order->uuid.'-aaaabbbb')
        ->and($bulk->reference)->not->toBe($separate->reference)
        ->and($this->service->creatableLines($order))->toBe([]);
});

it('refuses a second shipment for the same line without calling the carrier again', function (): void {
    $order = ShipmentTesting::lockerOrder();
    $this->service->create($order, 'bulk');

    expect(fn () => $this->service->create($order, 'bulk'))->toThrow(ShipmentOperationFailed::class);
    expect($this->carrier->createRequests)->toHaveCount(1)
        ->and(Shipment::query()->count())->toBe(1);
});

it('refuses a line whose handler cannot create shipments', function (): void {
    app(ShippingHandlerRegistry::class)->extend(new FakeShippingHandler(key: 'plain_locker'));
    $order = ShipmentTesting::lockerOrder('plain_locker');

    expect($this->service->creatableLines($order))->toBe([]);
    expect(fn () => $this->service->create($order, 'bulk'))->toThrow(ShipmentOperationFailed::class);
});

it('rejects an option the handler does not offer and cash on delivery above its limit', function (): void {
    ShipmentTesting::plnCurrency();
    // Cash on delivery needs an unpaid order paid on delivery with this handler.
    config(['coreshop-shipping.payment_rules.on_delivery_by_handler' => ['fake_shipments' => 10]]);
    $order = ShipmentTesting::lockerOrder(attributes: ['paid' => false, 'payment_method_id' => 10, 'total' => 50000]);
    $this->carrier->maxCod = 10000;

    expect(fn () => $this->service->create($order, 'bulk', new ShipmentOptions(parcelTemplate: 'huge')))->toThrow(ShipmentOperationFailed::class);
    expect(fn () => $this->service->create($order, 'bulk', new ShipmentOptions(codAmount: 10001)))->toThrow(ShipmentOperationFailed::class);
    expect($this->carrier->createRequests)->toBe([]);

    $shipment = $this->service->create($order, 'bulk', new ShipmentOptions(codAmount: 10000));

    expect($shipment->cod_amount)->toBe(10000)
        ->and($this->carrier->createRequests[0]->codAmount)->toBe(10000);
});

it('collects on delivery for a wildcard-mapped handler', function (): void {
    ShipmentTesting::plnCurrency();
    config(['coreshop-shipping.payment_rules.on_delivery_by_handler' => ['fake_*' => ['door' => 2, 'point' => 10]]]);
    $order = ShipmentTesting::lockerOrder(attributes: ['paid' => false, 'payment_method_id' => 10, 'total' => 50000]);
    $line = $this->service->shippableLines($order)[0];

    expect($this->service->collectsOnDelivery($order, $line))->toBeTrue();

    $order->payment_method_id = 2;

    expect($this->service->collectsOnDelivery($order, $line))->toBeFalse();
});

it('stores a carrier rejection as a failed shipment that retry sends again', function (): void {
    $order = ShipmentTesting::lockerOrder();
    $this->carrier->rejectCreationWith = 'receiver phone is invalid';

    $failed = $this->service->create($order, 'bulk', new ShipmentOptions(parcelTemplate: 'medium'));

    expect($failed->status)->toBe(ShipmentStatus::Failed)
        ->and($failed->error)->toBe('receiver phone is invalid')
        ->and($failed->active_key)->toBeNull();

    $this->carrier->rejectCreationWith = null;
    $retried = $this->service->retry($failed);

    expect($retried->id)->toBe($failed->id)
        ->and($retried->status)->toBe(ShipmentStatus::Created)
        ->and($retried->error)->toBeNull()
        ->and($retried->external_id)->toBe('EXT-'.$failed->id)
        ->and($this->carrier->createRequests)->toHaveCount(2)
        ->and($this->carrier->createRequests[1]->parcelTemplate)->toBe('medium');
});

it('does not retry a failed shipment when the line got another active one', function (): void {
    $order = ShipmentTesting::lockerOrder();
    $failed = Shipment::factory()->for($order)->failed()->create(['handler' => 'fake_shipments', 'line_key' => 'bulk']);
    Shipment::factory()->for($order)->create(['handler' => 'fake_shipments', 'line_key' => 'bulk']);

    expect(fn () => $this->service->retry($failed))->toThrow(ShipmentOperationFailed::class);
    expect($failed->fresh()->status)->toBe(ShipmentStatus::Failed);
});

it('applies a repeated status update once', function (): void {
    $shipment = Shipment::factory()->for(ShipmentTesting::lockerOrder())->create();
    $update = new TrackingResult([trackingAt('confirmed', '2026-11-28 10:00:00', ShipmentStatus::Confirmed)], trackingNumber: '600000000000000000000001');
    Event::fake([ShipmentStatusChanged::class]);

    $this->service->applyTracking($shipment, $update);
    $this->service->applyTracking($shipment, $update);

    expect(ShipmentEvent::query()->where('shipment_id', $shipment->id)->count())->toBe(1)
        ->and($shipment->fresh()->status)->toBe(ShipmentStatus::Confirmed)
        ->and($shipment->fresh()->tracking_number)->toBe('600000000000000000000001')
        ->and($shipment->fresh()->confirmed_at?->toDateTimeString())->toBe('2026-11-28 10:00:00');
    Event::assertDispatchedTimes(ShipmentStatusChanged::class, 1);
});

it('stores event times in whole seconds, so a fractional carrier time is one event however often it comes', function (): void {
    $shipment = Shipment::factory()->for(ShipmentTesting::lockerOrder())->create();
    $update = new TrackingResult([trackingAt('confirmed', '2026-11-28 10:00:00.600', ShipmentStatus::Confirmed)]);

    $this->service->applyTracking($shipment, $update);
    $this->service->applyTracking($shipment, new TrackingResult([trackingAt('confirmed', '2026-11-28 10:00:00.200', ShipmentStatus::Confirmed)]));

    // Truncated, never rounded up to 10:00:01 as a MySQL DATETIME(0) does with a fractional value.
    expect(DB::table('shipment_events')->where('shipment_id', $shipment->id)->pluck('occurred_at')->all())->toBe(['2026-11-28 10:00:00'])
        ->and($shipment->fresh()->confirmed_at?->format('Y-m-d H:i:s.u'))->toBe('2026-11-28 10:00:00.000000');
});

it('keeps an unknown carrier status raw and leaves the status unchanged', function (): void {
    $shipment = Shipment::factory()->for(ShipmentTesting::lockerOrder())->confirmed()->create();
    Event::fake([ShipmentStatusChanged::class]);

    $this->service->applyTracking($shipment, new TrackingResult([trackingAt('sorting_in_hub_42', '2026-11-28 11:00:00', null)]));

    expect($shipment->fresh()->status)->toBe(ShipmentStatus::Confirmed)
        ->and($shipment->fresh()->carrier_status)->toBe('sorting_in_hub_42')
        ->and(ShipmentEvent::query()->where('carrier_status', 'sorting_in_hub_42')->sole()->status)->toBeNull();
    Event::assertNotDispatched(ShipmentStatusChanged::class);
});

it('records a late older event without moving the status back', function (): void {
    $shipment = Shipment::factory()->for(ShipmentTesting::lockerOrder())->create();

    $this->service->applyTracking($shipment, new TrackingResult([trackingAt('ready_to_pickup', '2026-11-28 12:00:00', ShipmentStatus::ReadyForPickup)]));
    $this->service->applyTracking($shipment, new TrackingResult([trackingAt('adopted_at_sorting_center', '2026-11-28 09:00:00', ShipmentStatus::InTransit)]));

    expect($shipment->fresh()->status)->toBe(ShipmentStatus::ReadyForPickup)
        ->and(ShipmentEvent::query()->where('shipment_id', $shipment->id)->count())->toBe(2);
});

it('sets delivered_at and never leaves a final status', function (): void {
    $shipment = Shipment::factory()->for(ShipmentTesting::lockerOrder())->create();

    $this->service->applyTracking($shipment, new TrackingResult([
        trackingAt('delivered', '2026-11-28 15:00:00', ShipmentStatus::Delivered),
        trackingAt('confirmed', '2026-11-28 10:00:00', ShipmentStatus::Confirmed),
    ]));
    $this->service->applyTracking($shipment, new TrackingResult([trackingAt('out_for_delivery', '2026-11-28 16:00:00', ShipmentStatus::InTransit)]));

    $fresh = $shipment->fresh();
    expect($fresh->status)->toBe(ShipmentStatus::Delivered)
        ->and($fresh->confirmed_at?->toDateTimeString())->toBe('2026-11-28 10:00:00')
        ->and($fresh->delivered_at?->toDateTimeString())->toBe('2026-11-28 15:00:00')
        ->and($fresh->carrier_status)->toBe('out_for_delivery');
});

it('refreshes the status through the tracking capability', function (): void {
    $shipment = Shipment::factory()->for(ShipmentTesting::lockerOrder())->create();
    $this->carrier->tracking = new TrackingResult([trackingAt('confirmed', '2026-11-28 10:00:00', ShipmentStatus::Confirmed)]);

    $this->service->refresh($shipment);

    expect($this->carrier->trackCalls)->toBe(1)
        ->and($shipment->fresh()->status)->toBe(ShipmentStatus::Confirmed);
});

it('cancels at the carrier and frees the line', function (): void {
    $order = ShipmentTesting::lockerOrder();
    $shipment = $this->service->create($order, 'bulk');

    $this->service->cancel($shipment);

    expect($shipment->fresh()->status)->toBe(ShipmentStatus::Cancelled)
        ->and($shipment->fresh()->active_key)->toBeNull()
        ->and($this->service->creatableLines($order))->toHaveCount(1);
});

it('does not cancel when the carrier refuses or the shipment is past cancelling', function (): void {
    $shipment = Shipment::factory()->for(ShipmentTesting::lockerOrder())->create();
    $this->carrier->cancelAccepted = false;

    expect(fn () => $this->service->cancel($shipment))->toThrow(ShipmentOperationFailed::class);

    $this->carrier->cancellable = false;
    $this->carrier->cancelAccepted = true;

    expect(fn () => $this->service->cancel($shipment))->toThrow(ShipmentOperationFailed::class);
    expect($shipment->fresh()->status)->toBe(ShipmentStatus::Created);
});

it('stores a return as its own shipment row', function (): void {
    Event::fake([ShipmentCreated::class]);
    $original = Shipment::factory()->for(ShipmentTesting::lockerOrder())->delivered()->create();

    $return = $this->service->createReturn($original);

    expect($return->is_return)->toBeTrue()
        ->and($return->external_id)->toBe('RET-'.$original->id)
        ->and($return->tracking_number)->toBe('RT'.$original->id)
        ->and($return->meta['return_code'])->toBe('CODE'.$original->id)
        ->and($return->meta['label_url'])->toBe('https://returns.example/'.$original->id)
        ->and($return->active_key)->toBeNull();
    Event::assertDispatched(ShipmentCreated::class);
});

it('prints bulk labels only for one bulk-capable handler and at most 100 shipments', function (): void {
    $order = ShipmentTesting::lockerOrder(separateLocker: true);
    $first = Shipment::factory()->for($order)->confirmed()->create(['line_key' => 'bulk']);
    $second = Shipment::factory()->for($order)->confirmed()->create(['line_key' => ShipmentTesting::CART_KEY]);

    $label = $this->service->bulkLabels([$first, $second]);

    expect($label->content)->toBe('%PDF-fake-bulk-2')
        ->and($this->carrier->bulkLabelCalls)->toBe([[$first->id, $second->id]]);

    $tooMany = array_fill(0, 101, $first);
    expect(fn () => $this->service->bulkLabels($tooMany))->toThrow(ShipmentOperationFailed::class);

    $other = Shipment::factory()->for($order)->confirmed()->create(['handler' => 'other_carrier', 'line_key' => 'x']);
    expect(fn () => $this->service->bulkLabels([$first, $other]))->toThrow(ShipmentOperationFailed::class);
});

it('marks a shipment Failed once, keeps the message short and never fails a final one', function (): void {
    Event::fake([ShipmentStatusChanged::class]);
    $order = ShipmentTesting::lockerOrder();
    $open = Shipment::factory()->for($order)->create(['line_key' => 'bulk', 'external_id' => 'EXT-1']);
    $delivered = Shipment::factory()->for($order)->delivered()->create(['line_key' => 'other']);

    $failed = $this->service->markFailed($open, str_repeat('x', 1200));

    expect($failed->status)->toBe(ShipmentStatus::Failed)
        ->and(mb_strlen((string) $open->fresh()->error))->toBe(1000)
        ->and($open->fresh()->active_key)->toBeNull();

    $this->service->markFailed($open, 'again');
    $this->service->markFailed($delivered, 'too late');

    expect($open->fresh()->error)->toBe('again')
        ->and($delivered->fresh()->status)->toBe(ShipmentStatus::Delivered)
        ->and($delivered->fresh()->error)->toBeNull();
    Event::assertDispatchedTimes(ShipmentStatusChanged::class, 1);
});
