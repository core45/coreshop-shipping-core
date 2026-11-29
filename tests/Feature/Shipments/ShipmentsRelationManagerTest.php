<?php

declare(strict_types=1);

use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Resources\Orders\Pages\EditOrder;
use App\Filament\Resources\Orders\Pages\ViewOrder;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use Core45\Shipping\Enums\ShipmentStatus;
use Core45\Shipping\Filament\RelationManagers\ShipmentsRelationManager;
use Core45\Shipping\Models\Shipment;
use Core45\Shipping\Shipments\Data\OrderShipmentLine;
use Core45\Shipping\ShippingHandlerRegistry;
use Core45\Shipping\Tests\Support\FakeShippingHandler;
use Core45\Shipping\Tests\Support\ShipmentTesting;
use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\TextInput;
use Livewire\Livewire;

beforeEach(function (): void {
    config(['coreshop-shipping.order_status_sync' => false]);
    $this->carrier = ShipmentTesting::registerFakeCarrier();
    $this->actingAs(ShipmentTesting::staff());
});

function shipmentsManager(Order $order, string $page = EditOrder::class): mixed
{
    return Livewire::test(ShipmentsRelationManager::class, ['ownerRecord' => $order, 'pageClass' => $page]);
}

it('renders on the order edit page and lists the shipments with their status and error', function (): void {
    $order = ShipmentTesting::lockerOrder();
    $failed = Shipment::factory()->for($order)->failed('receiver phone is invalid')->create();

    shipmentsManager($order)
        ->assertOk()
        ->assertCanSeeTableRecords([$failed])
        ->assertSee('receiver phone is invalid');
});

it('shows a note in grey under the status and keeps the Error column for failures', function (): void {
    $order = ShipmentTesting::lockerOrder();
    $noted = Shipment::factory()->for($order)->cancelled()->create(['note' => 'The return expired unused']);

    shipmentsManager($order)
        ->assertTableColumnHasDescription('status', 'The return expired unused', $noted)
        ->assertTableColumnStateNotSet('error', 'The return expired unused', $noted)
        ->assertSee('The return expired unused');
});

it('is registered on the Order resource', function (): void {
    expect(OrderResource::getRelations())->toContain(ShipmentsRelationManager::class);
});

it('creates a shipment from the header action with the admin options', function (): void {
    ShipmentTesting::plnCurrency();
    config(['coreshop-shipping.payment_rules.on_delivery_by_handler' => ['fake_shipments' => 10]]);
    $order = ShipmentTesting::lockerOrder(attributes: ['paid' => false, 'payment_method_id' => 10]);

    shipmentsManager($order)
        ->callAction(TestAction::make('createShipment')->table(), data: [
            'line_key' => 'bulk',
            'parcel_template' => 'medium',
            'sending_method' => 'dispatch_order',
            'cod_amount' => '12.50',
            'insurance_amount' => '100',
        ])
        ->assertHasNoFormErrors()
        ->assertNotified();

    $shipment = Shipment::query()->sole();
    expect($shipment->status)->toBe(ShipmentStatus::Created)
        ->and($shipment->cod_amount)->toBe(1250)
        ->and($shipment->insurance_amount)->toBe(10000)
        ->and($this->carrier->createRequests[0]->sendingMethod)->toBe('dispatch_order');
});

it('proposes the order total for the first parcel and nothing for the second, so two parcels never both collect it', function (): void {
    ShipmentTesting::plnCurrency();
    config(['coreshop-shipping.payment_rules.on_delivery_by_handler' => ['fake_shipments' => 10]]);
    $order = ShipmentTesting::lockerOrder(attributes: ['paid' => false, 'payment_method_id' => 10, 'total' => 10000], separateLocker: true);

    shipmentsManager($order)
        ->callAction(TestAction::make('createShipment')->table(), data: ['line_key' => 'bulk'])
        ->assertHasNoFormErrors();
    shipmentsManager($order)
        ->callAction(TestAction::make('createShipment')->table(), data: ['line_key' => ShipmentTesting::CART_KEY])
        ->assertHasNoFormErrors();

    expect(Shipment::query()->where('line_key', 'bulk')->sole()->cod_amount)->toBe(10000)
        ->and(Shipment::query()->where('line_key', ShipmentTesting::CART_KEY)->sole()->cod_amount)->toBeNull();
});

it('refuses a cash on delivery amount above what is left to collect on the order', function (): void {
    ShipmentTesting::plnCurrency();
    config(['coreshop-shipping.payment_rules.on_delivery_by_handler' => ['fake_shipments' => 10]]);
    $order = ShipmentTesting::lockerOrder(attributes: ['paid' => false, 'payment_method_id' => 10, 'total' => 10000], separateLocker: true);
    Shipment::factory()->for($order)->create(['line_key' => 'bulk', 'cod_amount' => 6000]);

    shipmentsManager($order)
        ->callAction(TestAction::make('createShipment')->table(), data: ['line_key' => ShipmentTesting::CART_KEY, 'cod_amount' => '40.01'])
        ->assertNotified(__('coreshop-shipping::shipments.notifications.failed'));

    expect(Shipment::query()->where('line_key', ShipmentTesting::CART_KEY)->exists())->toBeFalse();
});

it('hides Create shipment once every line has an active shipment', function (): void {
    $order = ShipmentTesting::lockerOrder();
    Shipment::factory()->for($order)->create();

    shipmentsManager($order)->assertActionHidden(TestAction::make('createShipment')->table());
});

it('shows no shipment actions when the handler implements no capability', function (): void {
    app()->forgetInstance(ShippingHandlerRegistry::class);
    app()->singleton(ShippingHandlerRegistry::class);
    app(ShippingHandlerRegistry::class)->extend(new FakeShippingHandler(key: 'plain_locker'));
    $order = ShipmentTesting::lockerOrder('plain_locker');
    $shipment = Shipment::factory()->for($order)->confirmed()->create(['handler' => 'plain_locker']);

    $manager = shipmentsManager($order)->assertActionHidden(TestAction::make('createShipment')->table());

    foreach (['downloadLabel', 'refreshStatus', 'cancelShipment', 'createReturn', 'retryShipment', 'adoptExistingShipment', 'ignoreExistingShipment'] as $action) {
        $manager->assertActionHidden(TestAction::make($action)->table($shipment));
    }
});

it('shows each record action only when the capability applies', function (): void {
    $order = ShipmentTesting::lockerOrder();
    $created = Shipment::factory()->for($order)->create();

    shipmentsManager($order)
        ->assertActionVisible(TestAction::make('downloadLabel')->table($created))
        ->assertActionVisible(TestAction::make('refreshStatus')->table($created))
        ->assertActionVisible(TestAction::make('cancelShipment')->table($created))
        ->assertActionHidden(TestAction::make('retryShipment')->table($created));

    $this->carrier->cancellable = false;
    $this->carrier->returnsAvailable = false;
    $this->carrier->labelsAvailable = false;

    shipmentsManager($order)
        ->assertActionHidden(TestAction::make('cancelShipment')->table($created))
        ->assertActionHidden(TestAction::make('createReturn')->table($created))
        ->assertActionHidden(TestAction::make('downloadLabel')->table($created));
});

it('shows the carrier error of a failed creation and retries it', function (): void {
    $order = ShipmentTesting::lockerOrder();
    $this->carrier->rejectCreationWith = 'receiver phone is invalid';

    shipmentsManager($order)
        ->callAction(TestAction::make('createShipment')->table(), data: ['line_key' => 'bulk'])
        ->assertNotified();

    $shipment = Shipment::query()->sole();
    expect($shipment->status)->toBe(ShipmentStatus::Failed);

    $this->carrier->rejectCreationWith = null;

    shipmentsManager($order)
        ->assertSee('receiver phone is invalid')
        ->assertActionVisible(TestAction::make('retryShipment')->table($shipment))
        ->callAction(TestAction::make('retryShipment')->table($shipment));

    expect($shipment->fresh()->status)->toBe(ShipmentStatus::Created)
        ->and($shipment->fresh()->error)->toBeNull();
});

it('cancels a shipment from the row action', function (): void {
    $order = ShipmentTesting::lockerOrder();
    $shipment = Shipment::factory()->for($order)->create();

    shipmentsManager($order)->callAction(TestAction::make('cancelShipment')->table($shipment));

    expect($shipment->fresh()->status)->toBe(ShipmentStatus::Cancelled);
});

it('offers only the label download on the read-only view page', function (): void {
    $order = ShipmentTesting::lockerOrder();
    $shipment = Shipment::factory()->for($order)->create();

    shipmentsManager($order, ViewOrder::class)
        ->assertActionVisible(TestAction::make('downloadLabel')->table($shipment))
        ->assertActionHidden(TestAction::make('cancelShipment')->table($shipment))
        ->assertActionHidden(TestAction::make('createShipment')->table());
});

it('hides the actions from staff who may only view orders', function (): void {
    $this->actingAs(ShipmentTesting::staff(['ViewAny:Order', 'View:Order']));
    $order = ShipmentTesting::lockerOrder();
    $shipment = Shipment::factory()->for($order)->create();

    shipmentsManager($order)
        ->assertOk()
        ->assertActionHidden(TestAction::make('createShipment')->table())
        ->assertActionHidden(TestAction::make('downloadLabel')->table($shipment))
        ->assertActionHidden(TestAction::make('cancelShipment')->table($shipment));
});

it('warns, without blocking, when the parcels of a pay-on-delivery order collect less than its total', function (): void {
    ShipmentTesting::plnCurrency();
    config(['coreshop-shipping.payment_rules.on_delivery_by_handler' => ['fake_shipments' => 10]]);
    $order = ShipmentTesting::lockerOrder(attributes: ['paid' => false, 'payment_method_id' => 10, 'total' => 10000], separateLocker: true);

    shipmentsManager($order)->assertDontSee('is not assigned to any parcel yet');

    Shipment::factory()->for($order)->create(['line_key' => 'bulk', 'cod_amount' => 6000]);

    shipmentsManager($order)
        ->assertSee(__('coreshop-shipping::shipments.warnings.cod_under_collected', ['collected' => '60,00 PLN', 'total' => '100,00 PLN', 'missing' => '40,00 PLN']))
        ->assertActionVisible(TestAction::make('createShipment')->table());
});

it('warns on a later collecting parcel that collects nothing', function (): void {
    ShipmentTesting::plnCurrency();
    config(['coreshop-shipping.payment_rules.on_delivery_by_handler' => ['fake_shipments' => 10]]);
    $order = ShipmentTesting::lockerOrder(attributes: ['paid' => false, 'payment_method_id' => 10, 'total' => 10000], separateLocker: true);
    $bulk = Shipment::factory()->for($order)->create(['line_key' => 'bulk', 'cod_amount' => 10000]);
    $separate = Shipment::factory()->for($order)->create(['line_key' => ShipmentTesting::CART_KEY, 'cod_amount' => null]);

    shipmentsManager($order)
        ->assertTableColumnStateSet('cod_amount', '100,00 PLN', $bulk)
        ->assertTableColumnHasDescription('cod_amount', __('coreshop-shipping::shipments.warnings.cod_collects_nothing'), $separate)
        ->assertTableColumnDoesNotHaveDescription('cod_amount', __('coreshop-shipping::shipments.warnings.cod_collects_nothing'), $bulk)
        ->assertDontSee('is not assigned to any parcel yet');
});

it('explains in the Create form that a later collecting parcel collects nothing', function (): void {
    ShipmentTesting::plnCurrency();
    config(['coreshop-shipping.payment_rules.on_delivery_by_handler' => ['fake_shipments' => 10]]);
    $order = ShipmentTesting::lockerOrder(attributes: ['paid' => false, 'payment_method_id' => 10, 'total' => 10000], separateLocker: true);
    $explains = fn (TextInput $field): bool => str_contains($field->toHtml(), e(__('coreshop-shipping::shipments.fields.cod_amount_collects_nothing')));

    shipmentsManager($order)
        ->mountAction(TestAction::make('createShipment')->table())
        ->assertFormFieldExists('cod_amount', fn (TextInput $field): bool => !$explains($field))
        ->fillForm(['line_key' => ShipmentTesting::CART_KEY])
        ->assertFormFieldExists('cod_amount', $explains);
});

it('warns when parcels on their way collect cash on delivery although the order is paid', function (): void {
    ShipmentTesting::plnCurrency();
    config(['coreshop-shipping.payment_rules.on_delivery_by_handler' => ['fake_shipments' => 10]]);
    $order = ShipmentTesting::lockerOrder(attributes: ['paid' => true, 'payment_method_id' => 10, 'total' => 10000], separateLocker: true);
    Shipment::factory()->for($order)->delivered()->create(['line_key' => ShipmentTesting::CART_KEY, 'cod_amount' => 2000]);

    shipmentsManager($order)->assertDontSee('the customer no longer pays on delivery');

    Shipment::factory()->for($order)->create(['line_key' => 'bulk', 'cod_amount' => 5000]);

    shipmentsManager($order)
        ->assertSee(__('coreshop-shipping::shipments.warnings.cod_not_collected', ['amount' => '50,00 PLN']))
        ->assertDontSee('is not assigned to any parcel yet');
});

/**
 * An unpaid order of 100,00 PLN paid at the locker whose items record their line: worth $bulk on
 * the bulk line and $separate on the separate locker line (cash on delivery split per line).
 */
function splitCashOnDeliveryOrder(int $bulk, int $separate): Order
{
    ShipmentTesting::plnCurrency();
    config(['coreshop-shipping.payment_rules.on_delivery_by_handler' => ['fake_shipments' => 10]]);
    $order = ShipmentTesting::lockerOrder(attributes: ['paid' => false, 'payment_method_id' => 10, 'total' => 10000], separateLocker: true);

    foreach ([OrderShipmentLine::BULK => $bulk, ShipmentTesting::CART_KEY => $separate] as $lineKey => $value) {
        $item = new OrderItem;
        $item->order_id = $order->id;
        $item->is_reward = false;
        $item->itemable_type = Product::class;
        $item->item_name = 'Item';
        $item->currency = 'PLN';
        $item->quantity = 1;
        $item->unit_price = $value;
        $item->tax = 0;
        $item->shipment_line_key = (string) $lineKey;
        $item->save();
    }

    return $order;
}

it('proposes each parcel of an order split per line its own share', function (): void {
    $order = splitCashOnDeliveryOrder(bulk: 6000, separate: 4000);

    shipmentsManager($order)
        ->callAction(TestAction::make('createShipment')->table(), data: ['line_key' => ShipmentTesting::CART_KEY])
        ->assertHasNoFormErrors();
    shipmentsManager($order)
        ->callAction(TestAction::make('createShipment')->table(), data: ['line_key' => 'bulk'])
        ->assertHasNoFormErrors();

    expect(Shipment::query()->where('line_key', 'bulk')->sole()->cod_amount)->toBe(6000)
        ->and(Shipment::query()->where('line_key', ShipmentTesting::CART_KEY)->sole()->cod_amount)->toBe(4000);

    shipmentsManager($order)
        ->assertDontSee(__('coreshop-shipping::shipments.warnings.cod_collects_nothing'))
        ->assertDontSee('is not assigned to any parcel yet');
});

it('warns on a parcel of a split order only when it collects nothing although it has a share', function (): void {
    // The separate line's goods and shipping are free: its share is 0, collecting nothing is right.
    $free = splitCashOnDeliveryOrder(bulk: 10000, separate: 0);
    $bulk = Shipment::factory()->for($free)->create(['line_key' => 'bulk', 'cod_amount' => 10000]);
    $separate = Shipment::factory()->for($free)->create(['line_key' => ShipmentTesting::CART_KEY, 'cod_amount' => null]);

    shipmentsManager($free)
        ->assertTableColumnDoesNotHaveDescription('cod_amount', __('coreshop-shipping::shipments.warnings.cod_collects_nothing'), $separate)
        ->assertTableColumnDoesNotHaveDescription('cod_amount', __('coreshop-shipping::shipments.warnings.cod_collects_nothing'), $bulk);

    Shipment::query()->delete();
    $priced = splitCashOnDeliveryOrder(bulk: 6000, separate: 4000);
    Shipment::factory()->for($priced)->create(['line_key' => 'bulk', 'cod_amount' => 6000]);
    $unpaid = Shipment::factory()->for($priced)->create(['line_key' => ShipmentTesting::CART_KEY, 'cod_amount' => null]);

    shipmentsManager($priced)
        ->assertTableColumnHasDescription('cod_amount', __('coreshop-shipping::shipments.warnings.cod_collects_nothing'), $unpaid)
        ->assertSee(__('coreshop-shipping::shipments.warnings.cod_under_collected', ['collected' => '60,00 PLN', 'total' => '100,00 PLN', 'missing' => '40,00 PLN']));
});

it('explains in the Create form of a split order that the other parcels already took this parcel\'s share', function (): void {
    $order = splitCashOnDeliveryOrder(bulk: 6000, separate: 4000);
    Shipment::factory()->for($order)->create(['line_key' => 'bulk', 'cod_amount' => 10000]);
    $html = fn (TextInput $field): string => $field->toHtml();
    $taken = e(__('coreshop-shipping::shipments.fields.cod_amount_share_taken', ['share' => '40,00 PLN']));

    shipmentsManager($order)
        ->mountAction(TestAction::make('createShipment')->table())
        ->fillForm(['line_key' => ShipmentTesting::CART_KEY])
        ->assertFormFieldExists('cod_amount', fn (TextInput $field): bool => str_contains($html($field), $taken)
            && !str_contains($html($field), e(__('coreshop-shipping::shipments.fields.cod_amount_collects_nothing'))));
});

it('warns when every collecting line has a parcel and together they collect less than the total', function (): void {
    // The bulk parcel came back unpaid (Returned still holds its line), so no line is pending.
    $order = splitCashOnDeliveryOrder(bulk: 6000, separate: 4000);
    Shipment::factory()->for($order)->create(['line_key' => 'bulk', 'status' => ShipmentStatus::Returned, 'cod_amount' => 6000]);
    Shipment::factory()->for($order)->create(['line_key' => ShipmentTesting::CART_KEY, 'cod_amount' => 4000]);

    shipmentsManager($order)
        ->assertSee(__('coreshop-shipping::shipments.warnings.cod_under_collected', ['collected' => '40,00 PLN', 'total' => '100,00 PLN', 'missing' => '60,00 PLN']))
        ->assertActionHidden(TestAction::make('createShipment')->table());
});
