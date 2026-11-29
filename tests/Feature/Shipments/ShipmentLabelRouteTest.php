<?php

declare(strict_types=1);

use App\Models\User;
use Core45\Shipping\Models\Shipment;
use Core45\Shipping\Tests\Support\ShipmentTesting;

beforeEach(function (): void {
    config(['coreshop-shipping.order_status_sync' => false]);
    $this->carrier = ShipmentTesting::registerFakeCarrier();
    $this->shipment = Shipment::factory()->for(ShipmentTesting::lockerOrder())->confirmed()->create();
});

it('sends a guest to the login page', function (): void {
    $this->get(route('coreshop-shipping.shipments.label', $this->shipment))->assertRedirect();
});

it('denies an authenticated user without the order update permission', function (): void {
    $this->actingAs(User::factory()->create())
        ->get(route('coreshop-shipping.shipments.label', $this->shipment))
        ->assertForbidden();

    $this->actingAs(ShipmentTesting::staff(['ViewAny:Order', 'View:Order']))
        ->get(route('coreshop-shipping.shipments.label', $this->shipment))
        ->assertForbidden();
});

it('streams the label to staff who may update orders, never cached', function (): void {
    $response = $this->actingAs(ShipmentTesting::staff())
        ->get(route('coreshop-shipping.shipments.label', $this->shipment));

    $response->assertOk()
        ->assertHeader('Content-Type', 'application/pdf')
        ->assertHeader('X-Content-Type-Options', 'nosniff');

    expect($response->getContent())->toBe('%PDF-fake-'.$this->shipment->id)
        ->and($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($response->headers->get('Content-Disposition'))->toContain('attachment')->toContain('label-'.$this->shipment->id.'.pdf');
});

it('answers 422 when the carrier has no label yet', function (): void {
    $this->carrier->labelsAvailable = false;

    $this->actingAs(ShipmentTesting::staff())
        ->get(route('coreshop-shipping.shipments.label', $this->shipment))
        ->assertStatus(422);
});

it('prints bulk labels for permitted shipments and caps the request at 100', function (): void {
    $second = Shipment::factory()->for(ShipmentTesting::lockerOrder())->confirmed()->create();
    $staff = ShipmentTesting::staff();

    $response = $this->actingAs($staff)->get(route('coreshop-shipping.labels.bulk', ['shipments' => [$this->shipment->id, $second->id]]));

    $response->assertOk();
    expect($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($this->carrier->bulkLabelCalls)->toBe([[$this->shipment->id, $second->id]]);

    $this->actingAs($staff)
        ->get(route('coreshop-shipping.labels.bulk', ['shipments' => range(1, 101)]))
        ->assertSessionHasErrors('shipments');

    $this->actingAs(User::factory()->create())
        ->get(route('coreshop-shipping.labels.bulk', ['shipments' => [$this->shipment->id]]))
        ->assertForbidden();
});
