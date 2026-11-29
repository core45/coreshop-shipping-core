<?php

declare(strict_types=1);

namespace Core45\Shipping\Exceptions;

use Core45\Shipping\Contracts\Capabilities\ProvidesBulkLabels;
use Core45\Shipping\Shipments\ShipmentService;
use RuntimeException;

/**
 * A shipment operation that cannot be done. The message is shown to the admin as is, so it is
 * translated and never carries credentials or request data.
 *
 * Carrier handlers throw it through carrier() with the carrier's own error text.
 */
final class ShipmentOperationFailed extends RuntimeException
{
    public static function carrier(string $message): self
    {
        return new self(mb_substr(trim($message), 0, 1000));
    }

    public static function alreadyExists(): self
    {
        return new self(__('coreshop-shipping::shipments.errors.already_exists'));
    }

    public static function unknownLine(string $lineKey): self
    {
        return new self(__('coreshop-shipping::shipments.errors.unknown_line', ['line' => $lineKey]));
    }

    public static function capabilityMissing(string $handler, string $capability): self
    {
        return new self(__('coreshop-shipping::shipments.errors.capability_missing', ['handler' => $handler, 'capability' => class_basename($capability)]));
    }

    public static function invalidOption(string $option): self
    {
        return new self(__('coreshop-shipping::shipments.errors.invalid_option', ['option' => $option]));
    }

    public static function cashOnDeliveryNotAllowed(): self
    {
        return new self(__('coreshop-shipping::shipments.errors.cod_not_allowed'));
    }

    public static function notInState(string $operation): self
    {
        return new self(__('coreshop-shipping::shipments.errors.not_in_state.'.$operation));
    }

    public static function refused(): self
    {
        return new self(__('coreshop-shipping::shipments.errors.refused'));
    }

    public static function labels(string $reason): self
    {
        return new self(__('coreshop-shipping::shipments.errors.labels.'.$reason, ['max' => ProvidesBulkLabels::MAX_LABELS]));
    }

    public static function outcomeUnknown(): self
    {
        return new self(__('coreshop-shipping::shipments.errors.outcome_unknown', ['minutes' => ShipmentService::STUCK_AFTER_MINUTES]));
    }

    /**
     * A return whose carrier call ended without an answer: it may exist at the carrier.
     */
    public static function returnOutcomeUnknown(): self
    {
        return new self(__('coreshop-shipping::shipments.errors.return_outcome_unknown', ['minutes' => ShipmentService::STUCK_AFTER_MINUTES]));
    }

    public static function returnExists(): self
    {
        return new self(__('coreshop-shipping::shipments.errors.return_exists'));
    }

    public static function unexpected(): self
    {
        return new self(__('coreshop-shipping::shipments.errors.unexpected'));
    }
}
