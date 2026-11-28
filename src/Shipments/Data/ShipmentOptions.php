<?php

declare(strict_types=1);

namespace Core45\Shipping\Shipments\Data;

/**
 * What the admin chose in the Create shipment form. Stored in shipments.meta['options'] so a
 * failed shipment is retried with the same choices.
 */
final readonly class ShipmentOptions
{
    /**
     * @param  string|null  $parcelTemplate  A key of ShipmentCreationOptions::$parcelTemplates; null = the handler default.
     * @param  string|null  $sendingMethod  A key of ShipmentCreationOptions::$sendingMethods; null = the handler default (D7).
     * @param  int|null  $codAmount  Cash on delivery in minor units of the order currency; null or 0 = prepaid.
     * @param  int|null  $insuranceAmount  Insurance in minor units of the order currency; null = none.
     */
    public function __construct(
        public ?string $parcelTemplate = null,
        public ?string $sendingMethod = null,
        public ?int $codAmount = null,
        public ?int $insuranceAmount = null,
    ) {}

    /**
     * @param  array<array-key, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $string = static fn (mixed $value): ?string => is_string($value) && trim($value) !== '' ? trim($value) : null;
        $amount = static fn (mixed $value): ?int => is_int($value) && $value > 0 ? $value : null;

        return new self(
            parcelTemplate: $string($data['parcel_template'] ?? null),
            sendingMethod: $string($data['sending_method'] ?? null),
            codAmount: $amount($data['cod_amount'] ?? null),
            insuranceAmount: $amount($data['insurance_amount'] ?? null),
        );
    }

    /**
     * @return array{parcel_template: string|null, sending_method: string|null, cod_amount: int|null, insurance_amount: int|null}
     */
    public function toArray(): array
    {
        return [
            'parcel_template' => $this->parcelTemplate,
            'sending_method' => $this->sendingMethod,
            'cod_amount' => $this->codAmount,
            'insurance_amount' => $this->insuranceAmount,
        ];
    }
}
