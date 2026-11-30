<?php

declare(strict_types=1);

namespace Core45\Shipping\Shipments\Data;

use App\Models\Order;
use Core45\Shipping\Models\Shipment;

/**
 * Everything a carrier needs to register one parcel. Built by ShipmentService from the order,
 * the order line and the admin's options; the receiver's name, email, phone and address are
 * read from $order.
 */
final readonly class ShipmentRequest
{
    /**
     * @param  Shipment  $shipment  The row already claimed for this line (status Created, no external id yet). Its id is a stable idempotency key for the carrier call.
     * @param  Order  $order  The order being shipped.
     * @param  OrderShipmentLine  $line  Which part of the order this parcel carries.
     * @param  string|null  $targetPointCode  Pickup point code (e.g. an InPost locker name); null for address delivery.
     * @param  string|null  $parcelTemplate  Parcel template key, or null for the handler default.
     * @param  string|null  $sendingMethod  Sending method key (per-shipment override), or null for the handler default.
     * @param  int|null  $codAmount  Cash to collect, minor units of $currency; null = prepaid.
     * @param  int|null  $insuranceAmount  Declared value, minor units of $currency; null = none.
     * @param  string  $currency  ISO 4217 code of the amounts.
     * @param  string  $reference  Shop reference printed on the label: order number plus line.
     */
    public function __construct(
        public Shipment $shipment,
        public Order $order,
        public OrderShipmentLine $line,
        public ?string $targetPointCode,
        public ?string $parcelTemplate,
        public ?string $sendingMethod,
        public ?int $codAmount,
        public ?int $insuranceAmount,
        public string $currency,
        public string $reference,
    ) {}
}
