<?php

declare(strict_types=1);

namespace Core45\Shipping\Pricing;

/**
 * One parcel of a price request. Null means unknown: the quoting handler applies its default.
 */
final readonly class Parcel
{
    public function __construct(
        public ?int $weightGrams,
        public ?int $lengthMm,
        public ?int $widthMm,
        public ?int $heightMm,
    ) {}
}
