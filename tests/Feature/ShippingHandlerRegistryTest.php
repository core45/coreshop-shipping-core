<?php

declare(strict_types=1);

use Core45\Shipping\Exceptions\InvalidShippingHandlerKey;
use Core45\Shipping\ShippingHandlerRegistry;
use Core45\Shipping\Tests\Support\FakeShippingHandler;

it('keeps a handler registered through the container for later resolutions', function (): void {
    $handler = new FakeShippingHandler('fake_locker');

    app(ShippingHandlerRegistry::class)->extend($handler);

    expect(app(ShippingHandlerRegistry::class)->get('fake_locker'))->toBe($handler);
});

it('rejects a second handler with the same key', function (): void {
    $registry = new ShippingHandlerRegistry;
    $registry->extend(new FakeShippingHandler('fake_locker'));

    $registry->extend(new FakeShippingHandler('fake_locker'));
})->throws(InvalidShippingHandlerKey::class, "A shipping handler with the key 'fake_locker' is already registered.");

it('rejects a key that cannot be stored in shippings.handler', function (string $key): void {
    $registry = new ShippingHandlerRegistry;

    $registry->extend(new FakeShippingHandler($key));
})->throws(InvalidShippingHandlerKey::class)->with([
    'empty' => '',
    'reserved no-handler key' => ShippingHandlerRegistry::NO_HANDLER_KEY,
    'uppercase' => 'InPost',
    'longer than the column' => str_repeat('a', 51),
    'trailing newline' => "inpost_locker\n",
    'leading digit' => '1locker',
    'hyphen' => 'in-post',
]);

it('accepts a key of exactly 50 characters', function (): void {
    $registry = new ShippingHandlerRegistry;
    $registry->extend(new FakeShippingHandler(str_repeat('a', 50)));

    expect($registry->has(str_repeat('a', 50)))->toBeTrue();
});

it('returns null and reports absence for an unknown or null key', function (?string $key): void {
    $registry = new ShippingHandlerRegistry;
    $registry->extend(new FakeShippingHandler('fake_locker'));

    expect($registry->get($key))->toBeNull()
        ->and($registry->has($key))->toBeFalse();
})->with([
    'unknown' => 'apaczka_courier',
    'null' => null,
]);

it('lists every registered handler by key', function (): void {
    $registry = new ShippingHandlerRegistry;
    $locker = new FakeShippingHandler('fake_locker');
    $courier = new FakeShippingHandler('fake_courier');

    $registry->extend($locker);
    $registry->extend($courier);

    expect($registry->all())->toBe(['fake_locker' => $locker, 'fake_courier' => $courier]);
});
