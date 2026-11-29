<?php

declare(strict_types=1);

namespace Core45\Shipping\Shipments\Data;

use Core45\Shipping\Enums\ShipmentStatus;

/**
 * The carrier's answer to a create call. Creation may be asynchronous (ShipX: created, then
 * offers_prepared, then confirmed); a handler returns what it knows now and later updates
 * arrive through TracksShipments.
 */
final readonly class ShipmentResult
{
    /**
     * @param  string|null  $externalId  The carrier's shipment id. Return it from the create call itself: null means the outcome is unknown and the row becomes retryable.
     * @param  ShipmentStatus  $status  Mapped status right after creation.
     * @param  string|null  $carrierStatus  Raw carrier status, e.g. 'offers_prepared'.
     * @param  string|null  $trackingNumber  Known only once the carrier confirms, for most carriers.
     * @param  array<string, mixed>  $raw  Carrier response body, kept in shipments.meta['carrier_response']. Never put credentials or request headers here.
     * @param  string|null  $targetPointCode  Adoption only (AdoptsExistingShipments): the carrier's pickup point; null keeps the row's.
     * @param  string|null  $parcelTemplate  Adoption only: the carrier's parcel size; null keeps the row's.
     * @param  int|null  $codAmount  Adoption only: the carrier's cash on delivery, minor units; null for none.
     * @param  int|null  $insuranceAmount  Adoption only: the carrier's insurance, minor units; null for none.
     * @param  string|null  $currency  Adoption only: ISO code of $codAmount and $insuranceAmount; null = the shipment's own currency. ShipmentService refuses to adopt amounts in another currency.
     * @param  list<string>  $forgetMetaKeys  Create only: the carrier package's own shipments.meta keys to remove in the same locked write that stores $externalId, e.g. a marker that guarded the create call until the id was stored. shipping-core's own keys (ShipmentService::CORE_META_KEYS) are never removed.
     */
    public function __construct(
        public ?string $externalId,
        public ShipmentStatus $status = ShipmentStatus::Created,
        public ?string $carrierStatus = null,
        public ?string $trackingNumber = null,
        public array $raw = [],
        public ?string $targetPointCode = null,
        public ?string $parcelTemplate = null,
        public ?int $codAmount = null,
        public ?int $insuranceAmount = null,
        public ?string $currency = null,
        public array $forgetMetaKeys = [],
    ) {}
}
