<?php

declare(strict_types=1);

use App\Models\Country;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Shipping;
use Core45\Shipping\Enums\ShipmentStatus;
use Core45\Shipping\Exceptions\ShipmentOperationFailed;
use Core45\Shipping\Models\Shipment;
use Core45\Shipping\Shipments\Data\OrderShipmentLine;
use Core45\Shipping\Shipments\Data\ShipmentOptions;
use Core45\Shipping\Shipments\Data\ShipmentResult;
use Core45\Shipping\Shipments\ShipmentService;
use Core45\Shipping\ShippingHandlerRegistry;
use Core45\Shipping\Tests\Support\FakeShipmentHandler;
use Core45\Shipping\Tests\Support\ShipmentTesting;
use Illuminate\Support\Facades\Schema;

/**
 * Cash on delivery is shared across the parcels of one order: the defaults never add up to more
 * than the order total, and no combination of active shipments may collect more than it.
 */
const COD_LOCKER_PAYMENT = 10;
const COD_COURIER_PAYMENT = 2;

beforeEach(function (): void {
    config([
        'coreshop-shipping.order_status_sync' => false,
        'coreshop-shipping.payment_rules.on_delivery_by_handler' => [
            '_no_handler' => COD_COURIER_PAYMENT,
            'fake_courier' => COD_COURIER_PAYMENT,
            'fake_shipments' => COD_LOCKER_PAYMENT,
        ],
    ]);
    ShipmentTesting::plnCurrency();
    $this->carrier = ShipmentTesting::registerFakeCarrier();
    $this->service = app(ShipmentService::class);
});

/**
 * An unpaid order of 100,00 PLN paid at the locker: the bulk line and one separate item both
 * go to a locker.
 */
function twoLockerLinesOrder(): Order
{
    return ShipmentTesting::lockerOrder(attributes: ['paid' => false, 'payment_method_id' => COD_LOCKER_PAYMENT, 'total' => 10000], separateLocker: true);
}

function codLine(Order $order, string $key): OrderShipmentLine
{
    return app(ShipmentService::class)->line($order, $key) ?? throw new LogicException("no line {$key}");
}

// The tests up to "split per line" below use orders without order items, so no item records its
// shipment line (order_items.shipment_line_key): the rule for older orders. The whole remainder
// stays on the first collecting parcel, and the admin panel warns on every later collecting parcel
// that collects nothing. Orders whose items record their line are split per line (further below).
it('defaults the whole total to the bulk parcel and nothing to a second locker parcel', function (): void {
    $order = twoLockerLinesOrder();

    expect($this->service->suggestedCashOnDelivery($order, codLine($order, 'bulk')))->toBe(10000)
        ->and($this->service->suggestedCashOnDelivery($order, codLine($order, ShipmentTesting::CART_KEY)))->toBeNull();

    $bulk = $this->service->create($order, 'bulk', new ShipmentOptions(codAmount: $this->service->suggestedCashOnDelivery($order, codLine($order, 'bulk'))));
    $separateDefault = $this->service->suggestedCashOnDelivery($order, codLine($order, ShipmentTesting::CART_KEY));
    $separate = $this->service->create($order, ShipmentTesting::CART_KEY, new ShipmentOptions(codAmount: $separateDefault));

    expect($separateDefault)->toBeNull()
        ->and($bulk->cod_amount + (int) $separate->cod_amount)->toBe(10000);
});

it('keeps the bulk share when the separate locker parcel is created first', function (): void {
    $order = twoLockerLinesOrder();

    $separate = $this->service->create($order, ShipmentTesting::CART_KEY, new ShipmentOptions(
        codAmount: $this->service->suggestedCashOnDelivery($order, codLine($order, ShipmentTesting::CART_KEY)),
    ));

    expect($separate->cod_amount)->toBeNull()
        ->and($this->service->suggestedCashOnDelivery($order, codLine($order, 'bulk')))->toBe(10000);
});

it('defaults the remainder to the next parcel once the bulk parcel collects part of the total', function (): void {
    $order = twoLockerLinesOrder();
    $this->service->create($order, 'bulk', new ShipmentOptions(codAmount: 6000));

    expect($this->service->suggestedCashOnDelivery($order, codLine($order, ShipmentTesting::CART_KEY)))->toBe(4000);
});

it('refuses a manual amount above what is left to collect, before claiming a row or calling the carrier', function (): void {
    $order = twoLockerLinesOrder();
    $this->service->create($order, 'bulk', new ShipmentOptions(codAmount: 6000));

    expect(fn () => $this->service->create($order, ShipmentTesting::CART_KEY, new ShipmentOptions(codAmount: 4001)))
        ->toThrow(ShipmentOperationFailed::class, __('coreshop-shipping::shipments.errors.cod_exceeds_total', ['total' => '100,00 PLN', 'remaining' => '40,00 PLN']));
    expect($this->carrier->createRequests)->toHaveCount(1)
        ->and(Shipment::query()->count())->toBe(1);

    $separate = $this->service->create($order, ShipmentTesting::CART_KEY, new ShipmentOptions(codAmount: 4000));

    expect($separate->cod_amount)->toBe(4000);
});

it('counts delivered parcels but not cancelled or failed ones', function (): void {
    $order = twoLockerLinesOrder();
    Shipment::factory()->for($order)->delivered()->create(['line_key' => 'bulk', 'cod_amount' => 7000]);
    Shipment::factory()->for($order)->cancelled()->create(['line_key' => ShipmentTesting::CART_KEY, 'cod_amount' => 3000]);
    Shipment::factory()->for($order)->failed()->create(['line_key' => ShipmentTesting::CART_KEY, 'cod_amount' => 3000]);

    expect($this->service->suggestedCashOnDelivery($order, codLine($order, ShipmentTesting::CART_KEY)))->toBe(3000);
    expect(fn () => $this->service->create($order, ShipmentTesting::CART_KEY, new ShipmentOptions(codAmount: 3001)))
        ->toThrow(ShipmentOperationFailed::class);
});

it('refuses to retry a failed parcel whose amount no longer fits next to the active ones', function (): void {
    $order = twoLockerLinesOrder();
    $this->carrier->rejectCreationWith = 'receiver phone is invalid';
    $failed = $this->service->create($order, 'bulk', new ShipmentOptions(codAmount: 6000));
    $this->carrier->rejectCreationWith = null;
    $this->service->create($order, ShipmentTesting::CART_KEY, new ShipmentOptions(codAmount: 5000));

    expect(fn () => $this->service->retry($failed))->toThrow(ShipmentOperationFailed::class);
    expect($failed->fresh()->status)->toBe(ShipmentStatus::Failed)
        ->and($this->carrier->createRequests)->toHaveCount(2);
});

it('defaults the whole amount to a bulk courier parcel and none to the separate locker parcel (C3)', function (): void {
    $courier = new FakeShipmentHandler('fake_courier');
    app(ShippingHandlerRegistry::class)->extend($courier);
    $order = Order::factory()->create([
        'shipping_id' => Shipping::factory()->create(['handler' => 'fake_courier'])->id,
        'paid' => false,
        'payment_method_id' => COD_COURIER_PAYMENT,
        'total' => 10000,
        'currency_code' => 'PLN',
        'country_id' => Country::factory()->create()->id,
        'data' => ['delivery_points' => [ShipmentTesting::CART_KEY => ['handler' => 'fake_shipments', 'code' => 'WAW01M']]],
    ]);
    $locker = codLine($order, ShipmentTesting::CART_KEY);

    expect($this->service->suggestedCashOnDelivery($order, codLine($order, 'bulk')))->toBe(10000)
        ->and($this->service->suggestedCashOnDelivery($order, $locker))->toBeNull();

    // The same in the other creation order: the locker parcel never takes the courier's amount.
    $this->service->create($order, ShipmentTesting::CART_KEY);

    expect($this->service->suggestedCashOnDelivery($order, codLine($order, 'bulk')))->toBe(10000);
});

it('offers no cash on delivery to the locker parcel next to an ordinary courier bulk line without a handler', function (): void {
    $order = Order::factory()->create([
        'shipping_id' => Shipping::factory()->create(['handler' => null])->id,
        'paid' => false,
        'payment_method_id' => COD_COURIER_PAYMENT,
        'total' => 10000,
        'currency_code' => 'PLN',
        'country_id' => Country::factory()->create()->id,
        'data' => ['delivery_points' => [ShipmentTesting::CART_KEY => ['handler' => 'fake_shipments', 'code' => 'WAW01M']]],
    ]);

    expect(array_map(fn (OrderShipmentLine $line): string => $line->key, $this->service->shippableLines($order)))->toBe([ShipmentTesting::CART_KEY])
        ->and($this->service->suggestedCashOnDelivery($order, codLine($order, ShipmentTesting::CART_KEY)))->toBeNull();
});

it('suggests nothing for a paid order', function (): void {
    $order = ShipmentTesting::lockerOrder(attributes: ['paid' => true, 'payment_method_id' => COD_LOCKER_PAYMENT, 'total' => 10000]);

    expect($this->service->suggestedCashOnDelivery($order, codLine($order, 'bulk')))->toBeNull();
});

it('does not count a returned parcel, which collected nothing', function (): void {
    $order = twoLockerLinesOrder();
    Shipment::factory()->for($order)->create(['line_key' => 'bulk', 'status' => ShipmentStatus::Returned, 'cod_amount' => 10000]);

    expect($this->service->remainingCashOnDelivery($order))->toBe(10000);

    $separate = $this->service->create($order, ShipmentTesting::CART_KEY, new ShipmentOptions(codAmount: 10000));

    expect($separate->cod_amount)->toBe(10000);
});

it('counts a failed parcel the carrier may still hold with its cash on delivery until it is adopted or ignored', function (): void {
    $order = twoLockerLinesOrder();
    $failed = Shipment::factory()->for($order)->failed()->create([
        'line_key' => 'bulk',
        'cod_amount' => 6000,
        'meta' => [ShipmentService::CONFLICTING_EXTERNAL_ID => '702'],
    ]);

    expect($this->service->remainingCashOnDelivery($order))->toBe(4000);
    expect(fn () => $this->service->create($order, ShipmentTesting::CART_KEY, new ShipmentOptions(codAmount: 4001)))
        ->toThrow(ShipmentOperationFailed::class);

    $this->service->ignoreExisting($failed);

    expect($this->service->remainingCashOnDelivery($order))->toBe(10000);
});

it('refuses cash on delivery next to a parcel that collects in another currency', function (): void {
    $order = twoLockerLinesOrder();
    Shipment::factory()->for($order)->create(['line_key' => 'bulk', 'currency' => 'EUR', 'cod_amount' => 1000]);

    expect($this->service->suggestedCashOnDelivery($order, codLine($order, ShipmentTesting::CART_KEY)))->toBeNull();
    expect(fn () => $this->service->create($order, ShipmentTesting::CART_KEY, new ShipmentOptions(codAmount: 1000)))
        ->toThrow(ShipmentOperationFailed::class, __('coreshop-shipping::shipments.errors.cod_currency_mismatch', ['currency' => 'PLN']));
    expect($this->carrier->createRequests)->toBeEmpty();
});

it('refuses to adopt a carrier parcel whose amounts are in another currency', function (): void {
    $order = twoLockerLinesOrder();
    $this->carrier->conflictWith = '702';
    $failed = $this->service->create($order, 'bulk', new ShipmentOptions(codAmount: 10000));
    $this->carrier->adoptResult = new ShipmentResult('702', codAmount: 10000, currency: 'EUR');

    expect(fn () => $this->service->adoptExisting($failed))
        ->toThrow(ShipmentOperationFailed::class, __('coreshop-shipping::shipments.errors.cod_currency_mismatch', ['currency' => 'PLN']));
    expect($failed->refresh()->status)->toBe(ShipmentStatus::Failed);
});

it('checks the amount against the order total as it is in the database, not the loaded copy', function (): void {
    $order = twoLockerLinesOrder();
    Order::query()->whereKey($order->getKey())->update(['total' => 5000]);

    expect(fn () => $this->service->create($order, 'bulk', new ShipmentOptions(codAmount: 6000)))
        ->toThrow(ShipmentOperationFailed::class, __('coreshop-shipping::shipments.errors.cod_exceeds_total', ['total' => '50,00 PLN', 'remaining' => '50,00 PLN']));
    expect(Shipment::query()->count())->toBe(0);
});

it('refuses cash on delivery for a line the customer does not pay on delivery, before calling the carrier', function (array $attributes): void {
    $order = twoLockerLinesOrder();
    $order->forceFill($attributes)->save();

    expect(fn () => $this->service->create($order, 'bulk', new ShipmentOptions(codAmount: 1000)))
        ->toThrow(ShipmentOperationFailed::class, __('coreshop-shipping::shipments.errors.cod_not_collected'));
    expect($this->carrier->createRequests)->toBeEmpty()
        ->and(Shipment::query()->count())->toBe(0);

    // Without cash on delivery the parcel is created as usual.
    expect($this->service->create($order, 'bulk')->status)->toBe(ShipmentStatus::Created);
})->with([
    'paid order' => [['paid' => true]],
    'payment method not paid on delivery' => [['payment_method_id' => 1]],
]);

it('refuses cash on delivery once the order was paid in the meantime, reading the locked row', function (): void {
    $order = twoLockerLinesOrder();
    Order::query()->whereKey($order->getKey())->update(['paid' => true]);

    expect(fn () => $this->service->create($order, 'bulk', new ShipmentOptions(codAmount: 1000)))
        ->toThrow(ShipmentOperationFailed::class, __('coreshop-shipping::shipments.errors.cod_not_collected'));
});

it('refuses cash on delivery on the separate locker parcel of an order paid by courier cash on delivery', function (): void {
    app(ShippingHandlerRegistry::class)->extend(new FakeShipmentHandler('fake_courier'));
    $order = Order::factory()->create([
        'shipping_id' => Shipping::factory()->create(['handler' => 'fake_courier'])->id,
        'paid' => false,
        'payment_method_id' => COD_COURIER_PAYMENT,
        'total' => 10000,
        'currency_code' => 'PLN',
        'country_id' => Country::factory()->create()->id,
        'data' => ['delivery_points' => [ShipmentTesting::CART_KEY => ['handler' => 'fake_shipments', 'code' => 'WAW01M']]],
    ]);

    expect(fn () => $this->service->create($order, ShipmentTesting::CART_KEY, new ShipmentOptions(codAmount: 1000)))
        ->toThrow(ShipmentOperationFailed::class, __('coreshop-shipping::shipments.errors.cod_not_collected'));
});

it('refuses to retry a failed parcel with cash on delivery once the order is paid', function (): void {
    $order = twoLockerLinesOrder();
    $this->carrier->rejectCreationWith = 'receiver phone is invalid';
    $failed = $this->service->create($order, 'bulk', new ShipmentOptions(codAmount: 10000));
    $this->carrier->rejectCreationWith = null;
    Order::query()->whereKey($order->getKey())->update(['paid' => true]);

    expect(fn () => $this->service->retry($failed))
        ->toThrow(ShipmentOperationFailed::class, __('coreshop-shipping::shipments.errors.cod_not_collected'));
    expect($failed->fresh()->status)->toBe(ShipmentStatus::Failed)
        ->and($this->carrier->createRequests)->toHaveCount(1);
});

it('refuses to adopt a carrier parcel that collects cash on delivery once the order is paid', function (): void {
    $order = twoLockerLinesOrder();
    $this->carrier->conflictWith = '702';
    $failed = $this->service->create($order, 'bulk');
    $this->carrier->adoptResult = new ShipmentResult('702', codAmount: 10000);
    Order::query()->whereKey($order->getKey())->update(['paid' => true]);

    expect(fn () => $this->service->adoptExisting($failed))
        ->toThrow(ShipmentOperationFailed::class, __('coreshop-shipping::shipments.errors.cod_not_collected'));
    expect($failed->refresh()->status)->toBe(ShipmentStatus::Failed);
});

it('retries an adopted parcel with the amounts it was adopted with, and its columns say what is sent', function (): void {
    $order = twoLockerLinesOrder();
    $this->carrier->conflictWith = '702';
    $failed = $this->service->create($order, 'bulk', new ShipmentOptions(parcelTemplate: 'small', sendingMethod: 'dispatch_order', codAmount: 10000, insuranceAmount: 2000));
    $this->carrier->conflictWith = null;
    $this->carrier->adoptResult = new ShipmentResult('702', parcelTemplate: 'medium', codAmount: 6000);

    $adopted = $this->service->adoptExisting($failed);

    expect($adopted->cod_amount)->toBe(6000)
        ->and($adopted->insurance_amount)->toBeNull()
        ->and($adopted->meta['options'])->toBe(['parcel_template' => 'medium', 'sending_method' => 'dispatch_order', 'cod_amount' => 6000, 'insurance_amount' => null]);

    // The carrier rejects the adopted parcel later (InPost: every offer unavailable).
    $this->service->markFailed($adopted, 'every offer unavailable');
    $retried = $this->service->retry($adopted->fresh());
    $request = $this->carrier->createRequests[array_key_last($this->carrier->createRequests)];

    expect($request->codAmount)->toBe(6000)
        ->and($request->insuranceAmount)->toBeNull()
        ->and($request->parcelTemplate)->toBe('medium')
        ->and($retried->cod_amount)->toBe(6000)
        ->and($retried->insurance_amount)->toBeNull();
});

it('stores the amounts a retry sends in the shipment columns', function (): void {
    $order = twoLockerLinesOrder();
    $failed = Shipment::factory()->for($order)->failed()->create([
        'cod_amount' => 5000,
        'insurance_amount' => 9000,
        'meta' => ['options' => ['cod_amount' => 3000, 'insurance_amount' => 4000]],
    ]);

    $retried = $this->service->retry($failed);

    expect($this->carrier->createRequests[0]->codAmount)->toBe(3000)
        ->and($retried->cod_amount)->toBe(3000)
        ->and($retried->insurance_amount)->toBe(4000)
        ->and($retried->fresh()->cod_amount)->toBe(3000);
});

it('proposes the remainder to the separate parcel once the bulk parcel was cancelled or failed', function (string $state): void {
    $order = twoLockerLinesOrder();
    Shipment::factory()->for($order)->{$state}()->create(['line_key' => 'bulk', 'cod_amount' => 10000]);

    expect($this->service->suggestedCashOnDelivery($order, codLine($order, ShipmentTesting::CART_KEY)))->toBe(10000);
})->with(['cancelled', 'failed']);

it('still defers the separate parcel to a bulk line that was never shipped', function (): void {
    $order = twoLockerLinesOrder();
    Shipment::factory()->for($order)->cancelled()->create(['line_key' => ShipmentTesting::CART_KEY, 'cod_amount' => 10000]);

    expect($this->service->suggestedCashOnDelivery($order, codLine($order, ShipmentTesting::CART_KEY)))->toBeNull();
});

// Split per line: the order's items record the line that carries them (order_items.shipment_line_key).

/**
 * Adds an order item worth $unitPrice x $quantity (gross, tax 0) on shipment line $lineKey.
 */
function codSplitItem(Order $order, ?string $lineKey, int $unitPrice, int $quantity = 1, bool $virtual = false): OrderItem
{
    $item = new OrderItem;
    $item->order_id = $order->id;
    $item->is_reward = false;
    $item->is_virtual = $virtual;
    $item->itemable_type = Product::class;
    $item->item_name = 'Item';
    $item->currency = 'PLN';
    $item->quantity = $quantity;
    $item->unit = '';
    $item->unit_price = $unitPrice;
    $item->tax = 0;
    $item->shipment_line_key = $lineKey;
    $item->save();

    return $item;
}

/**
 * An unpaid locker order of $total paid at the locker whose items are worth $bulk on the bulk line
 * and $separate on the separate locker line (ShipmentTesting::CART_KEY).
 */
function splitLockerOrder(int $total, int $bulk, int $separate): Order
{
    $order = twoLockerLinesOrder();
    $order->forceFill(['total' => $total])->save();
    codSplitItem($order, OrderShipmentLine::BULK, $bulk);
    codSplitItem($order, ShipmentTesting::CART_KEY, $separate);

    return $order;
}

/**
 * @return array<string, int|null> line key => suggested cash on delivery
 */
function suggestedPerLine(Order $order): array
{
    $service = app(ShipmentService::class);
    $suggested = [];

    foreach ($service->shippableLines($order) as $line) {
        $suggested[$line->key] = $service->suggestedCashOnDelivery($order, $line);
    }

    return $suggested;
}

it('proposes each collecting parcel its own share, and the shares add up to the order total', function (): void {
    // Bulk: goods 5000 + shipping 1000; separate: goods 3500 + shipping 500.
    $order = twoLockerLinesOrder();
    codSplitItem($order, OrderShipmentLine::BULK, 2500, 2);
    codSplitItem($order, OrderShipmentLine::BULK, 1000);
    codSplitItem($order, ShipmentTesting::CART_KEY, 3500);
    codSplitItem($order, ShipmentTesting::CART_KEY, 500);

    expect($this->service->splitsCashOnDeliveryByLine($order))->toBeTrue()
        ->and($this->service->cashOnDeliveryShare($order, codLine($order, 'bulk')))->toBe(6000)
        ->and($this->service->cashOnDeliveryShare($order, codLine($order, ShipmentTesting::CART_KEY)))->toBe(4000)
        ->and(suggestedPerLine($order))->toBe(['bulk' => 6000, ShipmentTesting::CART_KEY => 4000]);

    $bulk = $this->service->create($order, 'bulk', new ShipmentOptions(codAmount: suggestedPerLine($order)['bulk']));
    $separate = $this->service->create($order, ShipmentTesting::CART_KEY, new ShipmentOptions(codAmount: suggestedPerLine($order)[ShipmentTesting::CART_KEY]));

    expect($bulk->cod_amount)->toBe(6000)
        ->and($separate->cod_amount)->toBe(4000)
        ->and($this->service->remainingCashOnDelivery($order))->toBe(0);
});

it('proposes the separate parcel its own share when it is created first', function (): void {
    $order = splitLockerOrder(total: 10000, bulk: 6000, separate: 4000);

    $separate = $this->service->create($order, ShipmentTesting::CART_KEY, new ShipmentOptions(
        codAmount: $this->service->suggestedCashOnDelivery($order, codLine($order, ShipmentTesting::CART_KEY)),
    ));

    expect($separate->cod_amount)->toBe(4000)
        ->and($this->service->suggestedCashOnDelivery($order, codLine($order, 'bulk')))->toBe(6000);
});

it('spreads a voucher or points discount over the lines in proportion', function (): void {
    // Items worth 12 000, the customer pays 9 000 after the discounts.
    $order = splitLockerOrder(total: 9000, bulk: 8000, separate: 4000);

    expect(suggestedPerLine($order))->toBe(['bulk' => 6000, ShipmentTesting::CART_KEY => 3000]);
});

it('splits odd minor units by the largest remainder, ties to the bulk line, so nothing is lost', function (int $total, int $bulk, int $separate, int $bulkShare, int $separateShare): void {
    $order = splitLockerOrder($total, $bulk, $separate);

    expect($this->service->cashOnDeliveryShare($order, codLine($order, 'bulk')))->toBe($bulkShare)
        ->and($this->service->cashOnDeliveryShare($order, codLine($order, ShipmentTesting::CART_KEY)))->toBe($separateShare)
        ->and($bulkShare + $separateShare)->toBe($total);
})->with([
    'tie: 1001 in halves' => [1001, 100, 100, 501, 500],
    'larger fraction wins: 100 in thirds' => [100, 1, 2, 33, 67],
    'discounted odd total' => [9999, 3333, 6667, 3333, 6666],
    'one minor unit' => [1, 1, 1, 1, 0],
]);

it('adds the value of items that ship on no line to the bulk parcel', function (): void {
    $order = splitLockerOrder(total: 10000, bulk: 4000, separate: 4000);
    codSplitItem($order, null, 2000, virtual: true);

    expect(suggestedPerLine($order))->toBe(['bulk' => 6000, ShipmentTesting::CART_KEY => 4000]);
});

it('adds the value of a line that does not collect to the collecting bulk line', function (): void {
    // Courier bulk paid by courier cash on delivery; the separate locker line does not collect.
    app(ShippingHandlerRegistry::class)->extend(new FakeShipmentHandler('fake_courier'));
    $order = Order::factory()->create([
        'shipping_id' => Shipping::factory()->create(['handler' => 'fake_courier'])->id,
        'paid' => false,
        'payment_method_id' => COD_COURIER_PAYMENT,
        'total' => 10000,
        'currency_code' => 'PLN',
        'country_id' => Country::factory()->create()->id,
        'data' => ['delivery_points' => [ShipmentTesting::CART_KEY => ['handler' => 'fake_shipments', 'code' => 'WAW01M']]],
    ]);
    codSplitItem($order, OrderShipmentLine::BULK, 7000);
    codSplitItem($order, ShipmentTesting::CART_KEY, 3000);

    expect($this->service->cashOnDeliveryShare($order, codLine($order, 'bulk')))->toBe(10000)
        ->and($this->service->cashOnDeliveryShare($order, codLine($order, ShipmentTesting::CART_KEY)))->toBeNull()
        ->and(suggestedPerLine($order))->toBe(['bulk' => 10000, ShipmentTesting::CART_KEY => null]);
});

it('adds the value of a bulk line without a shipment handler to the first collecting line', function (): void {
    $order = Order::factory()->create([
        'shipping_id' => Shipping::factory()->create(['handler' => null])->id,
        'paid' => false,
        'payment_method_id' => COD_LOCKER_PAYMENT,
        'total' => 10000,
        'currency_code' => 'PLN',
        'country_id' => Country::factory()->create()->id,
        'data' => ['delivery_points' => [ShipmentTesting::CART_KEY => ['handler' => 'fake_shipments', 'code' => 'WAW01M']]],
    ]);
    codSplitItem($order, OrderShipmentLine::BULK, 7000);
    codSplitItem($order, ShipmentTesting::CART_KEY, 3000);

    expect(suggestedPerLine($order))->toBe([ShipmentTesting::CART_KEY => 10000]);
});

it('gives the whole total to the bulk parcel when every item is free', function (): void {
    $order = splitLockerOrder(total: 10000, bulk: 0, separate: 0);

    expect(suggestedPerLine($order))->toBe(['bulk' => 10000, ShipmentTesting::CART_KEY => null]);
});

it('proposes the last collecting parcel its share plus what the others collect below theirs', function (int $bulkAmount, int $separateDefault): void {
    $order = splitLockerOrder(total: 10000, bulk: 6000, separate: 4000);
    $this->service->create($order, 'bulk', new ShipmentOptions(codAmount: $bulkAmount));

    expect($this->service->suggestedCashOnDelivery($order, codLine($order, ShipmentTesting::CART_KEY)))->toBe($separateDefault);
})->with([
    'the bulk parcel collects less than its share' => [5000, 5000],
    'the bulk parcel collects more than its share' => [8000, 2000],
]);

it('never proposes more than is left while another collecting parcel is still to be created', function (): void {
    $order = splitLockerOrder(total: 10000, bulk: 6000, separate: 4000);
    $this->service->create($order, ShipmentTesting::CART_KEY, new ShipmentOptions(codAmount: 9000));

    expect($this->service->suggestedCashOnDelivery($order, codLine($order, 'bulk')))->toBe(1000);
    expect(fn () => $this->service->create($order, 'bulk', new ShipmentOptions(codAmount: 6000)))
        ->toThrow(ShipmentOperationFailed::class, __('coreshop-shipping::shipments.errors.cod_exceeds_total', ['total' => '100,00 PLN', 'remaining' => '10,00 PLN']));
});

it('proposes a cancelled parcel its share again', function (): void {
    $order = splitLockerOrder(total: 10000, bulk: 6000, separate: 4000);
    Shipment::factory()->for($order)->create(['line_key' => 'bulk', 'cod_amount' => 6000]);
    Shipment::factory()->for($order)->cancelled()->create(['line_key' => ShipmentTesting::CART_KEY, 'cod_amount' => 4000]);

    expect($this->service->suggestedCashOnDelivery($order, codLine($order, ShipmentTesting::CART_KEY)))->toBe(4000);
});

it('keeps a pending line\'s share free while a cancelled parcel waits to be created again', function (): void {
    $order = splitLockerOrder(total: 10000, bulk: 6000, separate: 4000);
    Shipment::factory()->for($order)->cancelled()->create(['line_key' => 'bulk', 'cod_amount' => 6000]);

    expect(suggestedPerLine($order))->toBe(['bulk' => 6000, ShipmentTesting::CART_KEY => 4000]);
});

it('keeps the old rule for an order whose items record no line', function (): void {
    $order = twoLockerLinesOrder();
    codSplitItem($order, null, 6000);
    codSplitItem($order, null, 4000);

    expect($this->service->splitsCashOnDeliveryByLine($order))->toBeFalse()
        ->and($this->service->cashOnDeliveryShare($order, codLine($order, 'bulk')))->toBeNull()
        ->and(suggestedPerLine($order))->toBe(['bulk' => 10000, ShipmentTesting::CART_KEY => null]);
});

it('splits per line in the order currency, capped at the order total', function (): void {
    $order = splitLockerOrder(total: 10000, bulk: 6000, separate: 4000);
    $order->forceFill(['total_in_currency' => 2500])->save();

    expect(suggestedPerLine($order))->toBe(['bulk' => 1500, ShipmentTesting::CART_KEY => 1000]);
});

it('keeps the old rule on a shop without the order_items.shipment_line_key column', function (): void {
    $order = splitLockerOrder(total: 10000, bulk: 6000, separate: 4000);
    Schema::table('order_items', function ($table): void {
        $table->dropColumn('shipment_line_key');
    });

    expect($this->service->splitsCashOnDeliveryByLine($order))->toBeFalse()
        ->and(suggestedPerLine($order))->toBe(['bulk' => 10000, ShipmentTesting::CART_KEY => null]);
});

it('covers the shortfall of a parcel created below its share on the last collecting line', function (): void {
    $order = splitLockerOrder(total: 1000, bulk: 600, separate: 400);
    $this->service->create($order, 'bulk', new ShipmentOptions(codAmount: 500));

    expect($this->service->suggestedCashOnDelivery($order, codLine($order, ShipmentTesting::CART_KEY)))->toBe(500);
});

it('forfeits the share of a returned parcel instead of moving it to the last collecting line', function (): void {
    $order = splitLockerOrder(total: 300, bulk: 200, separate: 100);
    Shipment::factory()->for($order)->create(['line_key' => 'bulk', 'status' => ShipmentStatus::Returned, 'cod_amount' => 200]);

    expect($this->service->remainingCashOnDelivery($order))->toBe(300)
        ->and($this->service->suggestedCashOnDelivery($order, codLine($order, ShipmentTesting::CART_KEY)))->toBe(100);
});
