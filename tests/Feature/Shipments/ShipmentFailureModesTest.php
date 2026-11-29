<?php

declare(strict_types=1);

use App\Enums\OrderStatus;
use Core45\Shipping\Contracts\ProvidesOperatorMessage;
use Core45\Shipping\Enums\ShipmentStatus;
use Core45\Shipping\Events\ShipmentCreated;
use Core45\Shipping\Exceptions\ShipmentOperationFailed;
use Core45\Shipping\Models\Shipment;
use Core45\Shipping\Notifications\ShipmentTrackingNotification;
use Core45\Shipping\Shipments\Data\ShipmentOptions;
use Core45\Shipping\Shipments\Data\ShipmentRequest;
use Core45\Shipping\Shipments\Data\ShipmentResult;
use Core45\Shipping\Shipments\Data\TrackingEvent;
use Core45\Shipping\Shipments\Data\TrackingResult;
use Core45\Shipping\Shipments\ShipmentService;
use Core45\Shipping\Tests\Support\ShipmentTesting;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;

beforeEach(function (): void {
    Notification::fake();
    $this->carrier = ShipmentTesting::registerFakeCarrier();
    $this->service = app(ShipmentService::class);
});

it('keeps the line claimed when the carrier call ends without an answer, and retries the same row', function (): void {
    $order = ShipmentTesting::lockerOrder();
    $this->carrier->failCreationWith = new RuntimeException('cURL error 28: Operation timed out');

    $shipment = $this->service->create($order, 'bulk');

    expect($shipment->status)->toBe(ShipmentStatus::Created)
        ->and($shipment->active_key)->not->toBeNull()
        ->and($shipment->error)->not->toBeNull()->not->toContain('cURL')
        ->and($this->service->isRetryable($shipment))->toBeFalse();
    expect(fn () => $this->service->create($order, 'bulk'))->toThrow(ShipmentOperationFailed::class)
        ->and(fn () => $this->service->retry($shipment))->toThrow(ShipmentOperationFailed::class);

    // The answer may still be on its way: Retry opens only STUCK_AFTER_MINUTES after the error.
    $this->travel(ShipmentService::STUCK_AFTER_MINUTES + 1)->minutes();
    expect($this->service->isRetryable($shipment->fresh()))->toBeTrue();

    $this->carrier->failCreationWith = null;
    $retried = $this->service->retry($shipment);

    expect($retried->id)->toBe($shipment->id)
        ->and($retried->external_id)->toBe('EXT-'.$shipment->id)
        ->and($retried->error)->toBeNull()
        ->and(array_map(fn (ShipmentRequest $request): int => $request->shipment->id, $this->carrier->createRequests))->toBe([$shipment->id, $shipment->id])
        ->and(Shipment::query()->count())->toBe(1);
});

it('records the parcel a carrier registered for a lost create call, once', function (): void {
    Event::fake([ShipmentCreated::class]);
    $this->carrier->failCreationWith = new RuntimeException('cURL error 28: Operation timed out');
    $shipment = $this->service->create(ShipmentTesting::lockerOrder(), 'bulk');
    $shipment->forceFill(['meta' => [...$shipment->meta, 'carrier_package' => ['attempt' => 'x'], 'kept' => true]])->save();

    $recorded = $this->service->recordLostCreate($shipment, new ShipmentResult('EXT-FOUND', ShipmentStatus::Created, 'NEW', 'WB-1', ['id' => 'EXT-FOUND'], forgetMetaKeys: ['carrier_package']));

    expect($recorded->external_id)->toBe('EXT-FOUND')
        ->and($recorded->tracking_number)->toBe('WB-1')
        ->and($recorded->error)->toBeNull()
        ->and($recorded->active_key)->not->toBeNull()
        ->and($recorded->meta)->not->toHaveKey('carrier_package')
        ->and($recorded->meta['kept'])->toBeTrue()
        ->and($recorded->meta['carrier_response'])->toBe(['id' => 'EXT-FOUND'])
        ->and($recorded->events()->pluck('carrier_status')->all())->toBe(['NEW'])
        ->and($recorded->events()->first()->payload)->toBe(['source' => 'lost_create'])
        ->and($shipment->external_id)->toBe('EXT-FOUND');
    Event::assertDispatchedTimes(ShipmentCreated::class, 1);

    // The row has its parcel now: a second record, or one without an id, changes nothing.
    expect(fn () => $this->service->recordLostCreate($recorded, new ShipmentResult('EXT-OTHER')))->toThrow(ShipmentOperationFailed::class)
        ->and(fn () => $this->service->recordLostCreate(Shipment::factory()->for(ShipmentTesting::lockerOrder())->create(['external_id' => null]), new ShipmentResult(null)))->toThrow(ShipmentOperationFailed::class)
        ->and($recorded->fresh()->external_id)->toBe('EXT-FOUND');
    Event::assertDispatchedTimes(ShipmentCreated::class, 1);
});

it('drops the handler\'s own meta keys in the write that stores the external id', function (): void {
    $order = ShipmentTesting::lockerOrder();
    $this->carrier->forgetMetaKeys = ['carrier_package'];
    $this->carrier->duringCreate = function (ShipmentRequest $request): void {
        // The handler guarded its call with a marker of its own.
        $request->shipment->forceFill(['meta' => [...$request->shipment->meta, 'carrier_package' => ['sent' => 'EXT']]])->save();
    };

    $shipment = $this->service->create($order, 'bulk');

    expect($shipment->external_id)->toBe('EXT-'.$shipment->id)
        ->and($shipment->fresh()->meta)->not->toHaveKey('carrier_package')
        ->and($shipment->fresh()->meta)->toHaveKey('options');
});

it('never lets a handler forget shipping-core\'s own meta keys', function (): void {
    $shipment = Shipment::factory()->for(ShipmentTesting::lockerOrder())->failed('rejected')->create(['external_id' => 'EXT-OLD', 'meta' => ['options' => (new ShipmentOptions)->toArray()]]);
    $this->carrier->forgetMetaKeys = ['carrier_package', 'options', ShipmentService::PREVIOUS_EXTERNAL_IDS];
    $this->carrier->duringCreate = function (ShipmentRequest $request): void {
        $request->shipment->forceFill(['meta' => [...$request->shipment->meta, 'carrier_package' => ['sent' => 'EXT']]])->save();
    };

    $retried = $this->service->retry($shipment);
    $meta = $retried->fresh()->meta;

    expect($retried->external_id)->toBe('EXT-'.$shipment->id)
        ->and($meta)->not->toHaveKey('carrier_package')
        ->and($meta['options'])->toBe((new ShipmentOptions)->toArray())
        ->and($meta[ShipmentService::PREVIOUS_EXTERNAL_IDS])->toBe(['EXT-OLD']);
});

it('stores the handler\'s own message for a create call with an unknown outcome', function (): void {
    $this->carrier->failCreationWith = new class('timed out') extends RuntimeException implements ProvidesOperatorMessage
    {
        public function operatorMessage(): string
        {
            return 'Check the carrier panel, then resolve the shipment.';
        }
    };

    $shipment = $this->service->create(ShipmentTesting::lockerOrder(), 'bulk');

    expect($shipment->status)->toBe(ShipmentStatus::Created)
        ->and($shipment->active_key)->not->toBeNull()
        ->and($shipment->fresh()->error)->toBe('Check the carrier panel, then resolve the shipment.');
});

it('treats a Created row left without an external id as retryable only after a while', function (): void {
    $shipment = Shipment::factory()->for(ShipmentTesting::lockerOrder())->create(['external_id' => null]);

    expect($this->service->isRetryable($shipment))->toBeFalse();

    $this->travel(ShipmentService::STUCK_AFTER_MINUTES + 1)->minutes();

    expect($this->service->isRetryable($shipment->fresh()))->toBeTrue();
    expect($this->service->isRetryable(Shipment::factory()->for(ShipmentTesting::lockerOrder())->create()))->toBeFalse();
});

it('lets only one of two Retry clicks on a stuck shipment reach the carrier', function (): void {
    $shipment = Shipment::factory()->for(ShipmentTesting::lockerOrder())->create(['external_id' => null]);
    $this->travel(ShipmentService::STUCK_AFTER_MINUTES + 1)->minutes();
    $secondClick = null;

    $this->carrier->duringCreate = function () use ($shipment, &$secondClick): void {
        $this->carrier->duringCreate = null;

        try {
            // A second admin, with its own stale copy of the still-retryable row.
            app(ShipmentService::class)->retry(Shipment::query()->findOrFail($shipment->id)->setAttribute('updated_at', now()->subHour()));
        } catch (ShipmentOperationFailed $exception) {
            $secondClick = $exception;
        }
    };

    $this->service->retry($shipment->fresh());

    expect($secondClick)->toBeInstanceOf(ShipmentOperationFailed::class)
        ->and($this->carrier->createRequests)->toHaveCount(1);
});

it('retries a rejected shipment without its old carrier id, kept in meta for the carrier package', function (): void {
    $shipment = Shipment::factory()->for(ShipmentTesting::lockerOrder())->failed('rejected')->create(['external_id' => 'EXT-OLD', 'tracking_number' => 'T-OLD', 'carrier_status' => 'rejected']);
    $seen = null;
    $this->carrier->duringCreate = function (ShipmentRequest $request) use (&$seen): void {
        $seen = Shipment::query()->findOrFail($request->shipment->id);
    };

    $retried = $this->service->retry($shipment);

    expect($seen->external_id)->toBeNull()
        ->and($seen->tracking_number)->toBeNull()
        ->and($seen->carrier_status)->toBeNull()
        ->and($retried->external_id)->toBe('EXT-'.$shipment->id)
        ->and($retried->meta[ShipmentService::PREVIOUS_EXTERNAL_IDS])->toBe(['EXT-OLD']);
});

it('cancels even when a carrier event carries a clock ahead of the shop', function (): void {
    $shipment = Shipment::factory()->for(ShipmentTesting::lockerOrder())->create();
    $this->service->applyTracking($shipment, new TrackingResult([
        new TrackingEvent('offers_prepared', now()->addMinutes(5), null),
    ]));

    $this->service->cancel($shipment);

    expect($shipment->fresh()->status)->toBe(ShipmentStatus::Cancelled)
        ->and($shipment->fresh()->active_key)->toBeNull();
});

it('applies a carrier confirmation stamped before the create result', function (): void {
    $shipment = $this->service->create(ShipmentTesting::lockerOrder(), 'bulk');

    $this->service->applyTracking($shipment, new TrackingResult([
        new TrackingEvent('confirmed', now()->subMinute(), ShipmentStatus::Confirmed),
    ]));

    expect($shipment->fresh()->status)->toBe(ShipmentStatus::Confirmed);
});

it('never lets the create result undo a webhook that landed during the call', function (): void {
    $this->carrier->duringCreate = function (ShipmentRequest $request): void {
        // Another process: its own copy of the row.
        app(ShipmentService::class)->applyTracking(Shipment::query()->findOrFail($request->shipment->id), new TrackingResult(
            [new TrackingEvent('confirmed', Carbon::now()->subSecond(), ShipmentStatus::Confirmed)],
            trackingNumber: '600000000000000000000077',
        ));
    };

    $shipment = $this->service->create(ShipmentTesting::lockerOrder(), 'bulk');

    $fresh = $shipment->fresh();
    expect($fresh->status)->toBe(ShipmentStatus::Confirmed)
        ->and($fresh->tracking_number)->toBe('600000000000000000000077')
        ->and($fresh->external_id)->toBe('EXT-'.$shipment->id)
        ->and($fresh->meta)->toHaveKeys(['tracking_notified_at', 'options', 'carrier_response']);
    Notification::assertSentTimes(ShipmentTrackingNotification::class, 1);
});

it('lets a later carrier event apply over a local event stamped after it', function (): void {
    $shipment = $this->service->create(ShipmentTesting::lockerOrder(), 'bulk');

    // A status read without a carrier time of its own, stamped with the poll time.
    $this->service->applyTracking($shipment, new TrackingResult([
        new TrackingEvent('POSTED', now(), ShipmentStatus::InTransit, ['source' => 'order'], local: true),
    ]));
    // A local event never moves a status back.
    $this->service->applyTracking($shipment, new TrackingResult([
        new TrackingEvent('NEW', now()->addSecond(), ShipmentStatus::Created, local: true),
    ]));

    expect($shipment->fresh()->status)->toBe(ShipmentStatus::InTransit);

    $this->service->applyTracking($shipment, new TrackingResult([
        new TrackingEvent('DELIVERED', now()->subMinutes(5), ShipmentStatus::Delivered),
    ]));

    expect($shipment->fresh()->status)->toBe(ShipmentStatus::Delivered)
        ->and($shipment->fresh()->events()->where('carrier_status', 'POSTED')->sole()->is_local)->toBeTrue();
});

it('never writes an unknown-outcome error onto a row another worker completed meanwhile', function (): void {
    $this->carrier->duringCreate = function (ShipmentRequest $request): never {
        // Another worker stored its parcel on the row while this call hung.
        Shipment::query()->whereKey($request->shipment->id)->update(['external_id' => 'EXT-OTHER', 'tracking_number' => 'WB-OTHER']);

        throw new RuntimeException('cURL error 28: Operation timed out');
    };

    $shipment = $this->service->create(ShipmentTesting::lockerOrder(), 'bulk');
    $stored = $shipment->fresh();

    expect($stored->external_id)->toBe('EXT-OTHER')
        ->and($stored->tracking_number)->toBe('WB-OTHER')
        ->and($stored->error)->toBeNull()
        ->and($stored->status)->toBe(ShipmentStatus::Created)
        ->and($shipment->external_id)->toBe('EXT-OTHER');
});

it('refuses a second return while one is open', function (): void {
    $original = Shipment::factory()->for(ShipmentTesting::lockerOrder())->delivered()->create();

    $this->service->createReturn($original);

    expect($this->service->hasOpenReturn($original))->toBeTrue();
    expect(fn () => $this->service->createReturn($original))->toThrow(ShipmentOperationFailed::class);
    expect(Shipment::query()->where('is_return', true)->count())->toBe(1);
});

it('keeps the order SHIPPED while a separate locker line has no shipment yet', function (): void {
    $order = ShipmentTesting::lockerOrder(separateLocker: true);
    $bulk = Shipment::factory()->for($order)->create(['line_key' => 'bulk']);

    $this->service->applyTracking($bulk, new TrackingResult(
        [new TrackingEvent('delivered', Carbon::parse('2026-11-28 10:00:00', 'UTC'), ShipmentStatus::Delivered)],
        trackingNumber: '600000000000000000000088',
    ));

    expect($order->fresh()->status_id)->toBe(OrderStatus::SHIPPED);
});

it('applies a tracking result or a rejection only to the carrier id it was read for', function (): void {
    $shipment = Shipment::factory()->for(ShipmentTesting::lockerOrder())->create(['external_id' => 'EXT-NEW']);

    $this->service->applyTracking($shipment, new TrackingResult([new TrackingEvent('confirmed', now(), ShipmentStatus::Confirmed)], 'T-OLD'), expectedExternalId: 'EXT-OLD');
    $this->service->markFailed($shipment, 'rejected', expectedExternalId: 'EXT-OLD');

    $row = $shipment->fresh();
    expect($row->status)->toBe(ShipmentStatus::Created)
        ->and($row->tracking_number)->toBeNull()
        ->and($row->error)->toBeNull()
        ->and($row->events()->count())->toBe(0);

    $this->service->markFailed($shipment, 'rejected', expectedExternalId: 'EXT-NEW');

    expect($shipment->fresh()->status)->toBe(ShipmentStatus::Failed);
});
