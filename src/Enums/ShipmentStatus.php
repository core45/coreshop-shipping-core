<?php

declare(strict_types=1);

namespace Core45\Shipping\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * Carrier-neutral shipment status. Each handler maps its own carrier statuses onto these;
 * a carrier status with no mapping is stored raw in shipments.carrier_status and leaves
 * this status unchanged.
 *
 * Stored as a string column (never a database enum), so a case can be added without a
 * migration.
 */
enum ShipmentStatus: string implements HasColor, HasLabel
{
    /** Registered with the carrier (or being registered), not yet confirmed. */
    case Created = 'created';

    /** Confirmed by the carrier: the tracking number and the label exist. */
    case Confirmed = 'confirmed';

    case InTransit = 'in_transit';

    case ReadyForPickup = 'ready_for_pickup';

    case Delivered = 'delivered';

    /** The parcel went back to the sender. */
    case Returned = 'returned';

    case Cancelled = 'cancelled';

    /** The carrier rejected the shipment; shipments.error says why. It can be retried. */
    case Failed = 'failed';

    public function label(): string
    {
        return __('coreshop-shipping::shipments.status.'.$this->value);
    }

    public function getLabel(): string
    {
        return $this->label();
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Created => 'gray',
            self::Confirmed, self::InTransit => 'info',
            self::ReadyForPickup => 'warning',
            self::Delivered => 'success',
            self::Returned, self::Cancelled, self::Failed => 'danger',
        };
    }

    /**
     * Whether no carrier event can move the shipment on any more. A failed shipment is final
     * for tracking; only the Retry action takes it back to Created.
     */
    public function isFinal(): bool
    {
        return in_array($this, [self::Delivered, self::Returned, self::Cancelled, self::Failed], true);
    }

    /**
     * Whether the shipment still occupies its order line: a cancelled or failed shipment
     * frees the line for a new one.
     */
    public function isActive(): bool
    {
        return !in_array($this, [self::Cancelled, self::Failed], true);
    }

    /**
     * Whether the parcel has left the shop: confirmed or any later delivery stage. Carriers
     * may skip straight from Created to InTransit, so "shipped" means reaching this set.
     */
    public function isDispatched(): bool
    {
        return in_array($this, [self::Confirmed, self::InTransit, self::ReadyForPickup, self::Delivered], true);
    }
}
