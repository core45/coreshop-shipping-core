<?php

declare(strict_types=1);

namespace Core45\Shipping\Tests\Support;

use App\Models\Currency;
use App\Models\Order;
use Closure;
use Core45\Shipping\Contracts\Capabilities\AdoptsExistingShipments;
use Core45\Shipping\Contracts\Capabilities\CancelsShipments;
use Core45\Shipping\Contracts\Capabilities\CreatesReturns;
use Core45\Shipping\Contracts\Capabilities\CreatesShipments;
use Core45\Shipping\Contracts\Capabilities\ProvidesBulkLabels;
use Core45\Shipping\Contracts\Capabilities\TracksShipments;
use Core45\Shipping\Contracts\ShippingHandler;
use Core45\Shipping\DeliveryPoint;
use Core45\Shipping\Enums\ShipmentStatus;
use Core45\Shipping\Exceptions\ShipmentOperationFailed;
use Core45\Shipping\Models\Shipment;
use Core45\Shipping\Shipments\Data\ReturnResult;
use Core45\Shipping\Shipments\Data\ShipmentCreationOptions;
use Core45\Shipping\Shipments\Data\ShipmentLabel;
use Core45\Shipping\Shipments\Data\ShipmentRequest;
use Core45\Shipping\Shipments\Data\ShipmentResult;
use Core45\Shipping\Shipments\Data\TrackingResult;
use Throwable;

/**
 * A carrier that implements every shipment capability, for testing shipping-core's lifecycle,
 * order sync and admin actions without a real carrier. Configure it through its public
 * properties; it records what it was asked.
 */
final class FakeShipmentHandler implements AdoptsExistingShipments, CancelsShipments, CreatesReturns, CreatesShipments, ProvidesBulkLabels, ShippingHandler, TracksShipments
{
    /** When set, createShipment() throws ShipmentOperationFailed with this message. */
    public ?string $rejectCreationWith = null;

    /** When set, createShipment() refuses a parcel it "found" under this carrier id (ShipmentOperationFailed::conflict()). */
    public ?string $conflictWith = null;

    /** What adoptExistingShipment() returns; null adopts the id with no amounts. */
    public ?ShipmentResult $adoptResult = null;

    /** When set, createShipment() throws it (a timeout or crash: outcome unknown). */
    public ?Throwable $failCreationWith = null;

    /** Runs inside createShipment(), e.g. to simulate a webhook landing during the call. */
    public ?Closure $duringCreate = null;

    public ShipmentStatus $createdStatus = ShipmentStatus::Created;

    public ?string $createdTrackingNumber = null;

    /** @var list<string> passed on as ShipmentResult::$forgetMetaKeys of the create result */
    public array $forgetMetaKeys = [];

    public TrackingResult $tracking;

    public bool $cancellable = true;

    public bool $cancelAccepted = true;

    public bool $returnsAvailable = true;

    public bool $labelsAvailable = true;

    public bool $supportsCod = true;

    public ?int $maxCod = 500000;

    /** @var list<ShipmentRequest> */
    public array $createRequests = [];

    /** @var list<list<int>> shipment ids per bulk label call */
    public array $bulkLabelCalls = [];

    public int $trackCalls = 0;

    public function __construct(
        private readonly string $key = 'fake_shipments',
    ) {
        $this->tracking = new TrackingResult([]);
    }

    public function key(): string
    {
        return $this->key;
    }

    public function label(): string
    {
        return 'Fake carrier';
    }

    public function requiresDeliveryPoint(): bool
    {
        return true;
    }

    public function pickerComponent(): ?string
    {
        return null;
    }

    public function resolvePoint(string $code): ?DeliveryPoint
    {
        return null;
    }

    public function supportsCashOnDelivery(): bool
    {
        return $this->supportsCod;
    }

    public function maxCashOnDeliveryAmount(Currency $currency): ?int
    {
        return $this->maxCod;
    }

    public function diagnose(): array
    {
        return [];
    }

    public function shipmentOptions(Order $order): ShipmentCreationOptions
    {
        return new ShipmentCreationOptions(
            parcelTemplates: ['small' => 'Small', 'medium' => 'Medium'],
            defaultParcelTemplate: 'small',
            sendingMethods: ['parcel_locker' => 'Drop at a locker', 'dispatch_order' => 'Courier pickup'],
            defaultSendingMethod: 'parcel_locker',
            supportsInsurance: true,
        );
    }

    public function createShipment(ShipmentRequest $request): ShipmentResult
    {
        $this->createRequests[] = $request;

        if ($this->rejectCreationWith !== null) {
            throw ShipmentOperationFailed::carrier($this->rejectCreationWith);
        }

        if ($this->conflictWith !== null) {
            throw ShipmentOperationFailed::conflict('the carrier has parcel '.$this->conflictWith.' with other data', $this->conflictWith);
        }

        if ($this->failCreationWith instanceof Throwable) {
            throw $this->failCreationWith;
        }

        if ($this->duringCreate instanceof Closure) {
            ($this->duringCreate)($request);
        }

        return new ShipmentResult(
            externalId: 'EXT-'.$request->shipment->id,
            status: $this->createdStatus,
            carrierStatus: $this->createdStatus === ShipmentStatus::Created ? 'created' : $this->createdStatus->value,
            trackingNumber: $this->createdTrackingNumber,
            raw: ['id' => 'EXT-'.$request->shipment->id],
            forgetMetaKeys: $this->forgetMetaKeys,
        );
    }

    public function hasLabel(Shipment $shipment): bool
    {
        return $this->labelsAvailable && $shipment->external_id !== null;
    }

    public function shipmentLabel(Shipment $shipment): ShipmentLabel
    {
        return new ShipmentLabel('%PDF-fake-'.$shipment->id, 'application/pdf', 'label-'.$shipment->id.'.pdf');
    }

    public function shipmentLabels(array $shipments): ShipmentLabel
    {
        $this->bulkLabelCalls[] = array_map(static fn (Shipment $shipment): int => $shipment->id, $shipments);

        return new ShipmentLabel('%PDF-fake-bulk-'.count($shipments), 'application/pdf', 'labels.pdf');
    }

    public function track(Shipment $shipment): TrackingResult
    {
        $this->trackCalls++;

        return $this->tracking;
    }

    public function trackingUrl(Shipment $shipment): ?string
    {
        return $shipment->tracking_number === null ? null : 'https://tracking.example/'.$shipment->tracking_number;
    }

    public function canCancel(Shipment $shipment): bool
    {
        return $this->cancellable;
    }

    public function cancel(Shipment $shipment): bool
    {
        return $this->cancelAccepted;
    }

    public function canCreateReturn(Shipment $shipment): bool
    {
        return $this->returnsAvailable;
    }

    public function createReturn(Shipment $original): ReturnResult
    {
        return new ReturnResult(
            externalId: 'RET-'.$original->id,
            returnCode: 'CODE'.$original->id,
            trackingNumber: 'RT'.$original->id,
            labelUrl: 'https://returns.example/'.$original->id,
        );
    }

    public function carrierName(): string
    {
        return 'Fake carrier';
    }

    public function adoptExistingShipment(Shipment $shipment, string $externalId): ShipmentResult
    {
        return $this->adoptResult ?? new ShipmentResult($externalId);
    }
}
