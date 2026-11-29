<?php

declare(strict_types=1);

use App\Filament\Resources\Orders\Pages\EditOrder;
use Core45\Shipping\Enums\ShipmentStatus;
use Core45\Shipping\Exceptions\ShipmentOperationFailed;
use Core45\Shipping\Filament\RelationManagers\ShipmentsRelationManager;
use Core45\Shipping\Models\Shipment;
use Core45\Shipping\Shipments\ShipmentService;
use Core45\Shipping\Tests\Feature\Shipments\FakeReturnsCarrier;
use Core45\Shipping\Tests\Support\ShipmentTesting;
use Filament\Actions\Testing\TestAction;
use Livewire\Livewire;

beforeEach(function (): void {
    config(['coreshop-shipping.order_status_sync' => false]);
    $this->carrier = FakeReturnsCarrier::register();
    $this->actingAs(ShipmentTesting::staff());
    $this->order = ShipmentTesting::lockerOrder(FakeReturnsCarrier::KEY);
    $this->original = Shipment::factory()->for($this->order)->delivered()->create(['handler' => FakeReturnsCarrier::KEY]);
});

it('shows the return code, tracking number and expiry on the return row', function (): void {
    $return = app(ShipmentService::class)->createReturn($this->original);

    Livewire::test(ShipmentsRelationManager::class, ['ownerRecord' => $this->order, 'pageClass' => EditOrder::class])
        ->assertCanSeeTableRecords([$return])
        ->assertTableColumnStateSet('return_code', 'CODE1', $return)
        ->assertTableColumnStateSet('tracking_number', 'RT'.$this->original->id, $return)
        ->assertSee('CODE1')
        ->assertSee(ShipmentsRelationManager::returnExpiresAt($return)?->format('Y'));

    expect(ShipmentsRelationManager::returnExpiresAt($return)?->toIso8601String())->toBe('2026-12-13T10:00:00+00:00')
        ->and(ShipmentsRelationManager::returnCode($this->original))->toBeNull();
});

it('offers Retry on a return stuck without an answer and resends it as a return', function (): void {
    $this->carrier->failWith = new RuntimeException('HTTP 504');
    rescue(fn () => app(ShipmentService::class)->createReturn($this->original), report: false);
    $return = Shipment::query()->where('is_return', true)->sole();
    $this->carrier->failWith = null;

    Livewire::test(ShipmentsRelationManager::class, ['ownerRecord' => $this->order, 'pageClass' => EditOrder::class])
        ->assertActionHidden(TestAction::make('retryShipment')->table($return))
        ->assertActionHidden(TestAction::make('createReturn')->table($this->original));

    $this->travel(ShipmentService::STUCK_AFTER_MINUTES + 1)->minutes();

    Livewire::test(ShipmentsRelationManager::class, ['ownerRecord' => $this->order, 'pageClass' => EditOrder::class])
        ->assertActionVisible(TestAction::make('retryShipment')->table($return))
        ->callAction(TestAction::make('retryShipment')->table($return), ['checked_no_existing_return' => true])
        ->assertNotified(__('coreshop-shipping::shipments.notifications.return_created'));

    expect($return->fresh()->external_id)->toBe('RET-'.$this->original->id.'-2')
        ->and($return->fresh()->status)->toBe(ShipmentStatus::Created)
        ->and(Shipment::query()->where('is_return', false)->count())->toBe(1);
});

/**
 * A return whose create call ended without an answer, past the Retry window.
 */
function stuckReturn(object $test): Shipment
{
    $test->carrier->failWith = new RuntimeException('HTTP 504');
    rescue(fn () => app(ShipmentService::class)->createReturn($test->original), report: false);
    $test->carrier->failWith = null;
    $test->travel(ShipmentService::STUCK_AFTER_MINUTES + 1)->minutes();

    return Shipment::query()->where('is_return', true)->sole();
}

it('makes Retry of a return confirm that the carrier panel was checked, with what to look for', function (): void {
    $return = stuckReturn($this);

    Livewire::test(ShipmentsRelationManager::class, ['ownerRecord' => $this->order, 'pageClass' => EditOrder::class])
        ->mountAction(TestAction::make('retryShipment')->table($return))
        ->assertMountedActionModalSee('reference fake-'.$return->id.'.')
        ->assertMountedActionModalSee(__('coreshop-shipping::shipments.fields.checked_no_existing_return', ['carrier' => 'FakeCarrier Returns']))
        ->callMountedAction()
        ->assertHasFormErrors(['checked_no_existing_return' => 'accepted']);

    expect($this->carrier->calls)->toBe(1)
        ->and($return->fresh()->external_id)->toBeNull();
});

it('closes "Enter existing return id" while a Retry is running, so the two never both store a return', function (): void {
    $return = stuckReturn($this);
    $duringRetry = [];
    $this->carrier->during = function () use ($return, &$duringRetry): void {
        $this->carrier->during = null;
        $current = Shipment::query()->findOrFail($return->id);
        $duringRetry['visible'] = app(ShipmentService::class)->canAdoptExistingReturn($current);

        try {
            app(ShipmentService::class)->adoptExistingReturn($current, 'RET-RACE');
        } catch (ShipmentOperationFailed $exception) {
            $duringRetry['refused'] = $exception->getMessage();
        }
    };

    app(ShipmentService::class)->retry($return->fresh());

    expect($duringRetry)->toBe(['visible' => false, 'refused' => __('coreshop-shipping::shipments.errors.not_in_state.adopt_return')])
        ->and($this->carrier->adopted)->toBe([])
        ->and($return->fresh()->external_id)->toBe('RET-'.$this->original->id.'-2');
});

it('offers "Enter existing return id" only once the create call has ended, like Retry', function (): void {
    $this->carrier->failWith = new RuntimeException('HTTP 504');
    rescue(fn () => app(ShipmentService::class)->createReturn($this->original), report: false);
    $return = Shipment::query()->where('is_return', true)->sole();

    expect(app(ShipmentService::class)->canAdoptExistingReturn($return))->toBeFalse();

    $this->travel(ShipmentService::STUCK_AFTER_MINUTES + 1)->minutes();

    expect(app(ShipmentService::class)->canAdoptExistingReturn($return->fresh()))->toBeTrue();
});

it('keeps the outcome-unknown warning on the row while a Retry is running', function (): void {
    $return = stuckReturn($this);
    $errorDuringCall = 'not read';
    $this->carrier->during = function () use ($return, &$errorDuringCall): void {
        $errorDuringCall = Shipment::query()->findOrFail($return->id)->error;
    };

    app(ShipmentService::class)->retry($return->fresh());

    expect($errorDuringCall)->toBe(__('coreshop-shipping::shipments.errors.return_outcome_unknown', ['minutes' => ShipmentService::STUCK_AFTER_MINUTES]))
        ->and($return->fresh()->error)->toBeNull();
});

it('links a return found in the carrier panel by its id, without registering another one', function (): void {
    $return = stuckReturn($this);

    Livewire::test(ShipmentsRelationManager::class, ['ownerRecord' => $this->order, 'pageClass' => EditOrder::class])
        ->assertActionVisible(TestAction::make('adoptExistingReturn')->table($return))
        ->callAction(TestAction::make('adoptExistingReturn')->table($return), ['existing_return_id' => 'RET-FOUND-1'])
        ->assertNotified(__('coreshop-shipping::shipments.notifications.return_adopted', ['id' => 'RET-FOUND-1']));

    $return->refresh();
    expect($return->external_id)->toBe('RET-FOUND-1')
        ->and($return->tracking_number)->toBe('RT-FOUND')
        ->and($return->meta['return_code'])->toBe('FOUND')
        ->and($return->error)->toBeNull()
        ->and($this->carrier->calls)->toBe(1)
        ->and($this->carrier->adopted)->toBe(['RET-FOUND-1']);

    Livewire::test(ShipmentsRelationManager::class, ['ownerRecord' => $this->order, 'pageClass' => EditOrder::class])
        ->assertActionHidden(TestAction::make('adoptExistingReturn')->table($return))
        ->assertActionHidden(TestAction::make('retryShipment')->table($return));
});

it('refuses an id the carrier does not know or that another return row already has', function (): void {
    $return = stuckReturn($this);
    Shipment::factory()->for($this->order)->create(['handler' => FakeReturnsCarrier::KEY, 'is_return' => true, 'status' => ShipmentStatus::Cancelled, 'external_id' => 'RET-TAKEN']);

    expect(fn () => app(ShipmentService::class)->adoptExistingReturn($return, 'UNKNOWN'))->toThrow(ShipmentOperationFailed::class, 'No such return')
        ->and(fn () => app(ShipmentService::class)->adoptExistingReturn($return, 'RET-TAKEN'))->toThrow(ShipmentOperationFailed::class, __('coreshop-shipping::shipments.errors.return_id_taken', ['id' => 'RET-TAKEN']));

    expect($return->fresh()->external_id)->toBeNull()
        ->and($return->fresh()->error)->not->toBeNull();
});
