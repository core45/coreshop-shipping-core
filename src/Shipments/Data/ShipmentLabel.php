<?php

declare(strict_types=1);

namespace Core45\Shipping\Shipments\Data;

/**
 * A label file streamed to the admin and never stored.
 */
final readonly class ShipmentLabel
{
    /**
     * @param  string  $content  The file bytes.
     * @param  string  $mimeType  e.g. 'application/pdf', or 'text/plain' for ZPL/EPL.
     * @param  string  $filename  Download name without a path, e.g. 'label-123.pdf'.
     */
    public function __construct(
        public string $content,
        public string $mimeType,
        public string $filename,
    ) {}
}
