<?php

declare(strict_types=1);

namespace Core45\Shipping\Shipments\Data;

/**
 * What a tracking refresh (or a webhook re-fetch) learned about one shipment: its status
 * events, plus the tracking number when the carrier assigned it after creation.
 */
final readonly class TrackingResult
{
    /**
     * @param  list<TrackingEvent>  $events  In any order; ShipmentService sorts them by time.
     * @param  string|null  $trackingNumber  Set when the carrier now reports one.
     */
    public function __construct(
        public array $events,
        public ?string $trackingNumber = null,
    ) {}
}
