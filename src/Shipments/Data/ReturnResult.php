<?php

declare(strict_types=1);

namespace Core45\Shipping\Shipments\Data;

use Carbon\CarbonInterface;
use Core45\Shipping\Enums\ShipmentStatus;

/**
 * A return registered with the carrier, stored as a shipments row with is_return = true.
 */
final readonly class ReturnResult
{
    /**
     * @param  string|null  $externalId  The carrier's id of the return.
     * @param  string|null  $returnCode  The code the customer shows or types at drop-off.
     * @param  string|null  $trackingNumber  Tracking number of the return parcel.
     * @param  string|null  $labelUrl  Where the customer gets the return label.
     * @param  array<string, mixed>  $raw  Carrier response body; never credentials.
     * @param  CarbonInterface|null  $expiresAt  When the carrier stops accepting the return (stored in meta['return_expires_at']).
     */
    public function __construct(
        public ?string $externalId,
        public ?string $returnCode = null,
        public ?string $trackingNumber = null,
        public ?string $labelUrl = null,
        public ShipmentStatus $status = ShipmentStatus::Created,
        public array $raw = [],
        public ?CarbonInterface $expiresAt = null,
    ) {}
}
