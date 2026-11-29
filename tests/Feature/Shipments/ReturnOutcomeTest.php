<?php

declare(strict_types=1);

use Core45\Shipping\Enums\ShipmentStatus;
use Core45\Shipping\Exceptions\ShipmentOperationFailed;
use Core45\Shipping\Models\Shipment;
use Core45\Shipping\Shipments\ShipmentService;
use Core45\Shipping\Tests\Feature\Shipments\FakeReturnsCarrier;
use Core45\Shipping\Tests\Support\ShipmentTesting;
use Illuminate\Http\Client\ConnectionException;

beforeEach(function (): void {
    config(['coreshop-shipping.order_status_sync' => false]);
    $this->carrier = FakeReturnsCarrier::register();
    $this->service = app(ShipmentService::class);
    $this->original = Shipment::factory()
        ->for(ShipmentTesting::lockerOrder(FakeReturnsCarrier::KEY))
        ->delivered()
        ->create(['handler' => FakeReturnsCarrier::KEY]);
});

function openReturnOf(Shipment $original): ?Shipment
{
    return Shipment::query()->where('is_return', true)->where('meta->return_of', $original->id)->latest('id')->first();
}

it('keeps a return whose carrier call ended without an answer open, so no second return can be created', function (): void {
    $this->carrier->failWith = new ConnectionException('cURL error 28: Operation timed out');

    expect(fn () => $this->service->createReturn($this->original))
        ->toThrow(ShipmentOperationFailed::class, __('coreshop-shipping::shipments.errors.return_outcome_unknown', ['minutes' => ShipmentService::STUCK_AFTER_MINUTES]));

    $return = openReturnOf($this->original);
    expect($return->status)->toBe(ShipmentStatus::Created)
        ->and($return->external_id)->toBeNull()
        ->and($return->error)->not->toContain('cURL')
        ->and($this->service->hasOpenReturn($this->original))->toBeTrue()
        ->and($this->service->isRetryable($return))->toBeFalse();

    expect(fn () => $this->service->createReturn($this->original))
        ->toThrow(ShipmentOperationFailed::class, __('coreshop-shipping::shipments.errors.return_exists'));
    expect($this->carrier->calls)->toBe(1)
        ->and(Shipment::query()->where('is_return', true)->count())->toBe(1);
});

it('marks a refused return Failed with the carrier message, which frees a new return', function (): void {
    $this->carrier->rejectWith = 'Sender phone is invalid';

    expect(fn () => $this->service->createReturn($this->original))->toThrow(ShipmentOperationFailed::class, 'Sender phone is invalid');

    expect(openReturnOf($this->original)->status)->toBe(ShipmentStatus::Failed)
        ->and(openReturnOf($this->original)->error)->toBe('Sender phone is invalid')
        ->and($this->service->hasOpenReturn($this->original))->toBeFalse()
        ->and($this->service->isRetryable(openReturnOf($this->original)))->toBeFalse();
});

it('retries a stuck return on the same row after STUCK_AFTER_MINUTES, never through the shipment path', function (): void {
    $this->carrier->failWith = new RuntimeException('HTTP 503');
    rescue(fn () => $this->service->createReturn($this->original), report: false);
    $return = openReturnOf($this->original);

    expect(fn () => $this->service->retry($return))->toThrow(ShipmentOperationFailed::class);

    $this->travel(ShipmentService::STUCK_AFTER_MINUTES + 1)->minutes();
    expect($this->service->isRetryable($return->fresh()))->toBeTrue();

    $this->carrier->failWith = null;
    $retried = $this->service->retry($return->fresh());

    expect($retried->id)->toBe($return->id)
        ->and($retried->is_return)->toBeTrue()
        ->and($retried->external_id)->toBe('RET-'.$this->original->id.'-2')
        ->and($retried->error)->toBeNull()
        ->and($retried->meta['return_code'])->toBe('CODE2')
        ->and($retried->meta['return_expires_at'])->toBe('2026-12-13T10:00:00+00:00')
        ->and($this->carrier->calls)->toBe(2)
        ->and(Shipment::query()->count())->toBe(2);
});

it('lets only one of two Retry clicks on a stuck return reach the carrier', function (): void {
    $this->carrier->failWith = new RuntimeException('HTTP 503');
    rescue(fn () => $this->service->createReturn($this->original), report: false);
    $return = openReturnOf($this->original);
    $this->travel(ShipmentService::STUCK_AFTER_MINUTES + 1)->minutes();
    $this->carrier->failWith = null;
    $secondClick = null;

    $this->carrier->during = function () use ($return, &$secondClick): void {
        $this->carrier->during = null;

        try {
            app(ShipmentService::class)->retry(Shipment::query()->findOrFail($return->id)->setAttribute('updated_at', now()->subHour()));
        } catch (ShipmentOperationFailed $exception) {
            $secondClick = $exception;
        }
    };

    $this->service->retry($return->fresh());

    expect($secondClick)->toBeInstanceOf(ShipmentOperationFailed::class)
        ->and($this->carrier->calls)->toBe(2);
});

it('stores the return expiry next to the return code', function (): void {
    $return = $this->service->createReturn($this->original);

    expect($return->meta)->toMatchArray(['return_of' => $this->original->id, 'return_code' => 'CODE1', 'return_expires_at' => '2026-12-13T10:00:00+00:00'])
        ->and($return->active_key)->toBeNull();
});
