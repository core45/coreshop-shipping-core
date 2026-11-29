<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Core45\Shipping\Pricing\Parcel;
use Core45\Shipping\Pricing\ShippingPriceQuote;
use Core45\Shipping\Pricing\ShippingPriceRequest;

function priceRequest(array $overrides = []): ShippingPriceRequest
{
    return new ShippingPriceRequest(...array_merge([
        'shippingId' => 7,
        'countryCode' => 'PL',
        'postcode' => '00-001',
        'city' => 'Warszawa',
        'pointCode' => 'WAW01M',
        'parcels' => [new Parcel(1000, 300, 200, 100)],
        'goodsValue' => 12000,
        'currency' => 'PLN',
        'cashOnDeliveryAmount' => 12000,
        'selfTest' => false,
    ], $overrides));
}

it('has a stable fingerprint', function (): void {
    expect(priceRequest()->fingerprint())->toBe(priceRequest()->fingerprint())
        ->and(priceRequest()->fingerprint())->toMatch('/^[0-9a-f]{40}$/');
});

it('changes the fingerprint when any field changes', function (string $field, mixed $value): void {
    expect(priceRequest([$field => $value])->fingerprint())->not->toBe(priceRequest()->fingerprint());
})->with([
    'shippingId' => ['shippingId', 8],
    'countryCode' => ['countryCode', 'DE'],
    'postcode' => ['postcode', '00-002'],
    'city' => ['city', 'Krakow'],
    'pointCode' => ['pointCode', 'WAW02M'],
    'parcel weight' => ['parcels', [new Parcel(2000, 300, 200, 100)]],
    'parcel length' => ['parcels', [new Parcel(1000, 301, 200, 100)]],
    'parcel width' => ['parcels', [new Parcel(1000, 300, 201, 100)]],
    'parcel height' => ['parcels', [new Parcel(1000, 300, 200, 101)]],
    'parcel count' => ['parcels', [new Parcel(1000, 300, 200, 100), new Parcel(null, null, null, null)]],
    'goodsValue' => ['goodsValue', 12001],
    'currency' => ['currency', 'EUR'],
    'cashOnDeliveryAmount' => ['cashOnDeliveryAmount', null],
    'selfTest' => ['selfTest', true],
]);

it('refuses an empty parcel list', function (): void {
    priceRequest(['parcels' => []]);
})->throws(InvalidArgumentException::class);

it('refuses a negative quote amount', function (): void {
    new ShippingPriceQuote(-1, 'PLN', CarbonImmutable::now());
})->throws(InvalidArgumentException::class);
