<?php

declare(strict_types=1);

use Core45\Shipping\Models\Shipment;
use Core45\Shipping\ShippingHandlerRegistry;
use Core45\Shipping\Tests\Support\FakeShippingHandler;
use Core45\Shipping\Tests\Support\OrdersWithLabelsTable;
use Core45\Shipping\Tests\Support\ShipmentTesting;
use Filament\Actions\Testing\TestAction;
use Livewire\Livewire;

beforeEach(function (): void {
    config(['coreshop-shipping.order_status_sync' => false]);
    $this->actingAs(ShipmentTesting::staff());
});

it('sends the labels of the selected orders to the bulk label route', function (): void {
    ShipmentTesting::registerFakeCarrier();
    $first = ShipmentTesting::lockerOrder();
    $second = ShipmentTesting::lockerOrder();
    $a = Shipment::factory()->for($first)->confirmed()->create();
    $b = Shipment::factory()->for($second)->confirmed()->create();
    Shipment::factory()->for($second)->failed()->create(['line_key' => 'other']);

    Livewire::test(OrdersWithLabelsTable::class)
        ->selectTableRecords([$first, $second])
        ->callAction(TestAction::make('printShipmentLabels')->table()->bulk())
        ->assertRedirect(route('coreshop-shipping.labels.bulk', ['shipments' => [$a->id, $b->id]]));
});

it('warns instead of redirecting when the selection has nothing to print', function (): void {
    ShipmentTesting::registerFakeCarrier();
    $order = ShipmentTesting::lockerOrder();

    Livewire::test(OrdersWithLabelsTable::class)
        ->selectTableRecords([$order])
        ->callAction(TestAction::make('printShipmentLabels')->table()->bulk())
        ->assertNotified()
        ->assertNoRedirect();
});

it('is hidden when no registered handler prints labels in bulk', function (): void {
    app()->forgetInstance(ShippingHandlerRegistry::class);
    app()->singleton(ShippingHandlerRegistry::class);
    app(ShippingHandlerRegistry::class)->extend(new FakeShippingHandler(key: 'plain_locker'));

    Livewire::test(OrdersWithLabelsTable::class)
        ->assertActionHidden(TestAction::make('printShipmentLabels')->table()->bulk());
});
