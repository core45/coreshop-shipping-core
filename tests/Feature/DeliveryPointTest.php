<?php

declare(strict_types=1);

use Core45\Shipping\DeliveryPoint;

/**
 * @return array{handler: string, code: string, label: string, address_lines: list<string>, city: string, postcode: string, country: string}
 */
function deliveryPointSnapshot(): array
{
    return [
        'handler' => 'inpost_locker',
        'code' => 'KRA01M',
        'label' => 'Paczkomat KRA01M',
        'address_lines' => ['ul. Długa 1', 'przy sklepie'],
        'city' => 'Kraków',
        'postcode' => '30-001',
        'country' => 'PL',
    ];
}

it('restores an identical point from its JSON-stored snapshot', function (): void {
    $point = new DeliveryPoint('inpost_locker', 'KRA01M', 'Paczkomat KRA01M', ['ul. Długa 1', 'przy sklepie'], 'Kraków', '30-001', 'PL');

    $restored = DeliveryPoint::fromArray(json_decode(json_encode($point->toArray(), JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR));

    expect($restored)->toEqual($point)
        ->and($restored?->toArray())->toBe(deliveryPointSnapshot() + ['meta' => []]);
});

it('returns null for malformed snapshot data', function (mixed $data): void {
    expect(DeliveryPoint::fromArray($data))->toBeNull();
})->with([
    'missing code' => [array_diff_key(deliveryPointSnapshot(), ['code' => true])],
    'missing country' => [array_diff_key(deliveryPointSnapshot(), ['country' => true])],
    'empty handler' => [['handler' => ''] + deliveryPointSnapshot()],
    'empty code' => [['code' => ''] + deliveryPointSnapshot()],
    'integer code' => [['code' => 123] + deliveryPointSnapshot()],
    'null city' => [['city' => null] + deliveryPointSnapshot()],
    'address lines as a string' => [['address_lines' => 'ul. Długa 1'] + deliveryPointSnapshot()],
    'address lines as a map' => [['address_lines' => ['street' => 'ul. Długa 1']] + deliveryPointSnapshot()],
    'non-string address line' => [['address_lines' => ['ul. Długa 1', 5]] + deliveryPointSnapshot()],
    'non-array data' => ['inpost_locker'],
    'null data' => [null],
    'blank code' => [['code' => "  \t"] + deliveryPointSnapshot()],
    'lowercase country' => [['country' => 'pl'] + deliveryPointSnapshot()],
    'three letter country' => [['country' => 'POL'] + deliveryPointSnapshot()],
    'country with trailing newline' => [['country' => "PL\n"] + deliveryPointSnapshot()],
    'meta not an array' => [['meta' => 'x'] + deliveryPointSnapshot()],
    'meta with integer key' => [['meta' => ['a']] + deliveryPointSnapshot()],
    'meta with array value' => [['meta' => ['hours' => ['24/7']]] + deliveryPointSnapshot()],
    'legacy integer id only' => [['delivery_point_id' => 42]],
]);

it('still restores the legacy seven-key snapshot without meta', function (): void {
    $restored = DeliveryPoint::fromArray(deliveryPointSnapshot());

    expect($restored)->not->toBeNull()
        ->and($restored?->meta)->toBe([]);
});

it('round-trips meta', function (): void {
    $point = new DeliveryPoint('inpost_locker', 'KRA01M', 'L', [], 'Kraków', '30-001', 'PL', ['hours' => '24/7', 'cod' => true, 'note' => null]);

    expect(DeliveryPoint::fromArray($point->toArray()))->toEqual($point);
});
