<?php

declare(strict_types=1);

use Core45\Shipping\OnDeliveryPaymentMap;
use Core45\Shipping\ShippingHandlerRegistry;
use Core45\Shipping\Tests\Support\FakeShippingHandler;

beforeEach(function (): void {
    $this->registry = new ShippingHandlerRegistry;
    $this->map = new OnDeliveryPaymentMap($this->registry);
});

it('prefers an exact key over a wildcard', function (): void {
    config(['coreshop-shipping.payment_rules.on_delivery_by_handler' => ['apaczka_*' => 2, 'apaczka_7' => 10, 'apaczka_long_*' => 5]]);

    expect($this->map->paymentIdFor('apaczka_7'))->toBe(10)
        ->and($this->map->paymentIdFor('apaczka_21'))->toBe(2)
        ->and($this->map->paymentIdFor('apaczka_long_1'))->toBe(5)
        ->and($this->map->paymentIdFor('other_1'))->toBeNull()
        ->and($this->map->paymentIdFor('_no_handler'))->toBeNull();
});

it('picks door or point by requiresDeliveryPoint()', function (): void {
    $this->registry->extend(new FakeShippingHandler(key: 'apaczka_1', requiresDeliveryPoint: false));
    $this->registry->extend(new FakeShippingHandler(key: 'apaczka_2', requiresDeliveryPoint: true));
    config(['coreshop-shipping.payment_rules.on_delivery_by_handler' => ['apaczka_*' => ['door' => 2, 'point' => 10]]]);

    expect($this->map->paymentIdFor('apaczka_1'))->toBe(2)
        ->and($this->map->paymentIdFor('apaczka_2'))->toBe(10);
});

it('returns null for an unregistered key with a door/point value', function (): void {
    config(['coreshop-shipping.payment_rules.on_delivery_by_handler' => ['apaczka_*' => ['door' => 2, 'point' => 10]]]);

    expect($this->map->paymentIdFor('apaczka_9'))->toBeNull();
});

it('lists every named id once', function (): void {
    config(['coreshop-shipping.payment_rules.on_delivery_by_handler' => [
        '_no_handler' => 2,
        'inpost_locker' => 10,
        'apaczka_*' => ['door' => 2, 'point' => 10],
    ]]);

    expect($this->map->paymentIds())->toBe([2, 10]);
});
