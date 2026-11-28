<?php

declare(strict_types=1);

namespace Core45\Shipping\Shipments\Data;

/**
 * The choices a handler offers in the Create shipment form. An empty list hides the field.
 */
final readonly class ShipmentCreationOptions
{
    /**
     * @param  array<string, string>  $parcelTemplates  Template key => translated label, e.g. ['small' => 'Size A'].
     * @param  string|null  $defaultParcelTemplate  Preselected template key.
     * @param  array<string, string>  $sendingMethods  How the parcel reaches the carrier (D7), key => translated label.
     * @param  string|null  $defaultSendingMethod  Preselected sending method (the shop's daily default).
     * @param  bool  $supportsInsurance  Whether an insurance amount may be declared.
     * @param  int|null  $defaultInsuranceAmount  Preset insurance, minor units of the order currency.
     */
    public function __construct(
        public array $parcelTemplates = [],
        public ?string $defaultParcelTemplate = null,
        public array $sendingMethods = [],
        public ?string $defaultSendingMethod = null,
        public bool $supportsInsurance = false,
        public ?int $defaultInsuranceAmount = null,
    ) {}
}
