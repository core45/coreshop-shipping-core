<?php

declare(strict_types=1);

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * Test fixture: the Coreshop host's order status enum (same cases and values).
 */
enum OrderStatus: int implements HasLabel
{
    case PENDING = 1;
    case PROCESSING = 2;
    case SHIPPED = 3;
    case DELIVERED = 4;
    case CANCELLED = 5;
    case REFUNDED = 6;
    case COMPLETED = 7;

    public function label(): string
    {
        return match ($this) {
            self::PENDING => __('Pending'),
            self::PROCESSING => __('Processing'),
            self::SHIPPED => __('Shipped'),
            self::DELIVERED => __('Delivered'),
            self::CANCELLED => __('Cancelled'),
            self::REFUNDED => __('Refunded'),
            self::COMPLETED => __('Completed'),
        };
    }

    public function getLabel(): string
    {
        return $this->label();
    }
}
