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
 *
 * $transient marks a failure that may pass on its own (the carrier could not be reached, timed
 * out or answered 5xx), as opposed to a refusal: a queued job may retry a transient one later.
 */
final class ShipmentOperationFailed extends RuntimeException
{
    /**
     * @param  string|null  $conflictingExternalId  see conflict()
     */
    public function __construct(
        string $message = '',
        public readonly bool $transient = false,
        public readonly ?string $conflictingExternalId = null,
    ) {
        parent::__construct($message);
    }

    /**
     * The carrier already has a shipment for this row's reference, with other data, so it
     * created nothing. ShipmentService keeps $externalId on the Failed row, where the admin
     * may adopt or ignore it (AdoptsExistingShipments).
     */
    public static function conflict(string $message, string $externalId): self
    {
        return new self(mb_substr(trim($message), 0, 1000), conflictingExternalId: $externalId);
    }

    /**
     * @param  bool  $transient  true when the carrier was unreachable or failed (timeout, 5xx), not when it refused
     */
    public static function carrier(string $message, bool $transient = false): self
    {
        return new self(mb_substr(trim($message), 0, 1000), $transient);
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

    /**
     * The parcels of one order would together collect more cash on delivery than the order
     * total. Both amounts are formatted for the admin ("100,00 PLN").
     */
    public static function cashOnDeliveryExceedsTotal(string $total, string $remaining): self
    {
        return new self(__('coreshop-shipping::shipments.errors.cod_exceeds_total', ['total' => $total, 'remaining' => $remaining]));
    }

    /**
     * Cash on delivery for a parcel the customer does not pay on delivery: the order is paid,
     * or its payment method is not the on-delivery method of the parcel's handler
     * (ShipmentService::collectsOnDelivery()).
     */
    public static function cashOnDeliveryNotCollected(): self
    {
        return new self(__('coreshop-shipping::shipments.errors.cod_not_collected'));
    }

    /**
     * A parcel of the order collects cash on delivery (or a carrier parcel to adopt carries its
     * amounts) in another currency than the order's $currency, so the amounts cannot be added up
     * against the order total.
     */
    public static function cashOnDeliveryCurrencyMismatch(string $currency): self
    {
        return new self(__('coreshop-shipping::shipments.errors.cod_currency_mismatch', ['currency' => $currency]));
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

    /**
     * The carrier id entered for a return already belongs to another return row.
     */
    public static function returnIdTaken(string $externalId): self
    {
        return new self(__('coreshop-shipping::shipments.errors.return_id_taken', ['id' => mb_substr($externalId, 0, 100)]));
    }

    public static function returnExists(): self
    {
        return new self(__('coreshop-shipping::shipments.errors.return_exists'));
    }

    /**
     * Anything else that went wrong in the carrier call (logged by ShipmentService): transient.
     */
    public static function unexpected(): self
    {
        return new self(__('coreshop-shipping::shipments.errors.unexpected'), transient: true);
    }
}
