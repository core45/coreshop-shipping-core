<?php

declare(strict_types=1);

namespace Core45\Shipping\Shipments;

use App\Models\Currency;
use App\Models\Order;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Core45\Shipping\Contracts\Capabilities\CancelsShipments;
use Core45\Shipping\Contracts\Capabilities\CreatesReturns;
use Core45\Shipping\Contracts\Capabilities\CreatesShipments;
use Core45\Shipping\Contracts\Capabilities\ProvidesBulkLabels;
use Core45\Shipping\Contracts\Capabilities\ProvidesLabels;
use Core45\Shipping\Contracts\Capabilities\TracksShipments;
use Core45\Shipping\Contracts\ResolvesOrderShipmentLines;
use Core45\Shipping\Contracts\ShippingHandler;
use Core45\Shipping\Enums\ShipmentStatus;
use Core45\Shipping\Events\ShipmentCreated;
use Core45\Shipping\Events\ShipmentStatusChanged;
use Core45\Shipping\Exceptions\ShipmentOperationFailed;
use Core45\Shipping\Models\Shipment;
use Core45\Shipping\Models\ShipmentEvent;
use Core45\Shipping\Shipments\Data\OrderShipmentLine;
use Core45\Shipping\Shipments\Data\ShipmentLabel;
use Core45\Shipping\Shipments\Data\ShipmentOptions;
use Core45\Shipping\Shipments\Data\ShipmentRequest;
use Core45\Shipping\Shipments\Data\TrackingEvent;
use Core45\Shipping\Shipments\Data\TrackingResult;
use Core45\Shipping\ShippingHandlerRegistry;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The carrier-neutral shipment lifecycle. Every admin action and every carrier package goes
 * through here; carrier code lives only behind the capability interfaces.
 *
 * Double shipments are prevented twice: an action guard (an active shipment for the line
 * already exists) under a lock on the order row, and the unique shipments.active_key index
 * for anything that slips past it. The row is claimed and committed BEFORE the carrier is
 * called, so two clicks can never register two parcels at the carrier.
 */
final readonly class ShipmentService
{
    public function __construct(
        private ShippingHandlerRegistry $registry,
        private ResolvesOrderShipmentLines $lines,
    ) {}

    /**
     * The order's lines whose handler can create shipments.
     *
     * @return list<OrderShipmentLine>
     */
    public function shippableLines(Order $order): array
    {
        return array_values(array_filter(
            $this->lines->lines($order),
            fn (OrderShipmentLine $line): bool => $this->registry->get($line->handler) instanceof CreatesShipments,
        ));
    }

    /**
     * Shippable lines that have no active shipment yet.
     *
     * @return list<OrderShipmentLine>
     */
    public function creatableLines(Order $order): array
    {
        return array_values(array_filter(
            $this->shippableLines($order),
            fn (OrderShipmentLine $line): bool => !$this->hasActiveShipment($order, $line->key),
        ));
    }

    public function line(Order $order, string $lineKey): ?OrderShipmentLine
    {
        foreach ($this->lines->lines($order) as $line) {
            if ($line->key === $lineKey) {
                return $line;
            }
        }

        return null;
    }

    public function hasActiveShipment(Order $order, string $lineKey): bool
    {
        return Shipment::query()
            ->where('order_id', $order->getKey())
            ->where('line_key', $lineKey)
            ->whereNotNull('active_key')
            ->exists();
    }

    /**
     * Cash on delivery the Create form proposes: the order total when the order is unpaid and
     * its payment method is the on-delivery method configured for this handler
     * (coreshop-shipping.payment_rules.on_delivery_by_handler).
     */
    public function suggestedCashOnDelivery(Order $order, string $handlerKey): ?int
    {
        $byHandler = config('coreshop-shipping.payment_rules.on_delivery_by_handler');
        $paymentId = is_array($byHandler) ? ($byHandler[$handlerKey] ?? null) : null;

        if ($order->paid || !is_int($paymentId) || (int) $order->payment_method_id !== $paymentId) {
            return null;
        }

        $total = $order->total_in_currency ?? $order->total;

        return $total > 0 ? $total : null;
    }

    /**
     * Highest cash-on-delivery amount for this order and handler, minor units; null = not allowed.
     */
    public function maxCashOnDelivery(Order $order, ShippingHandler $handler): ?int
    {
        if (!$handler->supportsCashOnDelivery()) {
            return null;
        }

        $currency = Currency::query()->where('code', $this->currency($order))->first();

        return $currency instanceof Currency ? $handler->maxCashOnDeliveryAmount($currency) : null;
    }

    /**
     * Claims the line, then registers the parcel with the carrier. A carrier rejection does not
     * throw: the returned shipment is Failed with the reason in `error`, ready for retry().
     *
     * @throws ShipmentOperationFailed when the line is unknown, its handler cannot create
     *                                 shipments, an option is invalid, or the line already has an active shipment
     */
    public function create(Order $order, string $lineKey, ShipmentOptions $options = new ShipmentOptions): Shipment
    {
        $line = $this->line($order, $lineKey) ?? throw ShipmentOperationFailed::unknownLine($lineKey);
        $handler = $this->handlerWith($line->handler, CreatesShipments::class);
        $this->validateOptions($order, $handler, $options);

        try {
            $shipment = DB::transaction(function () use ($order, $line, $options): Shipment {
                Order::query()->whereKey($order->getKey())->lockForUpdate()->first();

                if ($this->hasActiveShipment($order, $line->key)) {
                    throw ShipmentOperationFailed::alreadyExists();
                }

                return Shipment::query()->create([
                    'order_id' => $order->getKey(),
                    'handler' => $line->handler,
                    'line_key' => $line->key,
                    'status' => ShipmentStatus::Created,
                    'currency' => $this->currency($order),
                    'reference' => $this->reference($order, $line),
                    'target_point_code' => $line->targetPointCode,
                    'cod_amount' => $options->codAmount,
                    'insurance_amount' => $options->insuranceAmount,
                    'parcel' => $options->parcelTemplate !== null ? ['template' => $options->parcelTemplate] : null,
                    'meta' => ['options' => $options->toArray()],
                ]);
            });
        } catch (UniqueConstraintViolationException) {
            throw ShipmentOperationFailed::alreadyExists();
        }

        return $this->register($shipment, $order, $line, $handler, $options);
    }

    /**
     * Sends a Failed shipment to the carrier again with the options it was created with.
     *
     * @throws ShipmentOperationFailed when it is not Failed, or another active shipment took its line meanwhile
     */
    public function retry(Shipment $shipment): Shipment
    {
        if ($shipment->status !== ShipmentStatus::Failed || $shipment->is_return) {
            throw ShipmentOperationFailed::notInState('retry');
        }

        $order = $this->orderOf($shipment);
        $line = $this->line($order, (string) $shipment->line_key) ?? throw ShipmentOperationFailed::unknownLine((string) $shipment->line_key);
        $handler = $this->handlerWith($line->handler, CreatesShipments::class);
        $stored = $shipment->meta['options'] ?? [];
        $options = ShipmentOptions::fromArray(is_array($stored) ? $stored : []);

        try {
            DB::transaction(function () use ($shipment, $order): void {
                Order::query()->whereKey($order->getKey())->lockForUpdate()->first();

                if ($this->hasActiveShipment($order, (string) $shipment->line_key)) {
                    throw ShipmentOperationFailed::alreadyExists();
                }

                $shipment->forceFill(['status' => ShipmentStatus::Created, 'error' => null])->save();
            });
        } catch (UniqueConstraintViolationException) {
            $shipment->refresh();

            throw ShipmentOperationFailed::alreadyExists();
        } catch (ShipmentOperationFailed $exception) {
            $shipment->refresh();

            throw $exception;
        }

        return $this->register($shipment, $order, $line, $handler, $options);
    }

    /**
     * Re-reads the shipment from the carrier and applies what changed.
     *
     * @throws ShipmentOperationFailed
     */
    public function refresh(Shipment $shipment): Shipment
    {
        $handler = $this->handlerWith($shipment->handler, TracksShipments::class);

        return $this->applyTracking($shipment, $this->carrierCall(static fn (): TrackingResult => $handler->track($shipment)));
    }

    /**
     * Applies a tracking update idempotently: each event is recorded once; a repeated event is
     * a no-op; an event older than one already recorded only joins the history; an unknown
     * carrier status is kept raw in carrier_status while status stays unchanged; a final
     * status is never left. confirmed_at and delivered_at are set on first reaching those
     * stages, and ShipmentStatusChanged fires after commit for every real change.
     */
    public function applyTracking(Shipment $shipment, TrackingResult $result): Shipment
    {
        $updated = DB::transaction(function () use ($shipment, $result): Shipment {
            $locked = Shipment::query()->whereKey($shipment->getKey())->lockForUpdate()->firstOrFail();

            if ($result->trackingNumber !== null && $result->trackingNumber !== '') {
                $locked->tracking_number = $result->trackingNumber;
            }

            $this->applyEvents($locked, $result->events);

            return $locked;
        });

        $shipment->setRawAttributes($updated->getAttributes(), true);

        return $updated;
    }

    /**
     * @throws ShipmentOperationFailed when the handler cannot cancel it now or the carrier refuses
     */
    public function cancel(Shipment $shipment): Shipment
    {
        $handler = $this->handlerWith($shipment->handler, CancelsShipments::class);

        if ($shipment->status->isFinal() || !$handler->canCancel($shipment)) {
            throw ShipmentOperationFailed::notInState('cancel');
        }

        if (!$this->carrierCall(static fn (): bool => $handler->cancel($shipment))) {
            throw ShipmentOperationFailed::refused();
        }

        return $this->applyTracking($shipment, new TrackingResult([
            new TrackingEvent(ShipmentStatus::Cancelled->value, CarbonImmutable::now(), ShipmentStatus::Cancelled, ['source' => 'admin']),
        ]));
    }

    /**
     * Registers a customer return and stores it as a shipments row with is_return = true.
     *
     * @throws ShipmentOperationFailed
     */
    public function createReturn(Shipment $original): Shipment
    {
        $handler = $this->handlerWith($original->handler, CreatesReturns::class);

        if ($original->is_return || !$handler->canCreateReturn($original)) {
            throw ShipmentOperationFailed::notInState('return');
        }

        $result = $this->carrierCall(static fn () => $handler->createReturn($original));

        return DB::transaction(function () use ($original, $result): Shipment {
            $return = Shipment::query()->create([
                'order_id' => $original->order_id,
                'handler' => $original->handler,
                'line_key' => $original->line_key,
                'is_return' => true,
                'external_id' => $result->externalId,
                'tracking_number' => $result->trackingNumber,
                'status' => ShipmentStatus::Created,
                'currency' => $original->currency,
                'reference' => $original->reference,
                'meta' => array_filter([
                    'return_of' => $original->id,
                    'return_code' => $result->returnCode,
                    'label_url' => $result->labelUrl,
                    'carrier_response' => $result->raw !== [] ? $result->raw : null,
                ], static fn (mixed $value): bool => $value !== null),
            ]);

            ShipmentCreated::dispatch($return);
            $this->applyEvents($return, [new TrackingEvent($result->status->value, CarbonImmutable::now(), $result->status)]);

            return $return;
        });
    }

    /**
     * @throws ShipmentOperationFailed when the handler has no label for it
     */
    public function label(Shipment $shipment): ShipmentLabel
    {
        $handler = $this->handlerWith($shipment->handler, ProvidesLabels::class);

        if (!$handler->hasLabel($shipment)) {
            throw ShipmentOperationFailed::labels('unavailable');
        }

        return $this->carrierCall(static fn (): ShipmentLabel => $handler->shipmentLabel($shipment));
    }

    /**
     * One file with every label, for shipments of one handler that supports bulk labels.
     *
     * @param  list<Shipment>  $shipments
     *
     * @throws ShipmentOperationFailed
     */
    public function bulkLabels(array $shipments): ShipmentLabel
    {
        $handler = $this->bulkLabelHandler($shipments);

        if ($shipments === []) {
            throw ShipmentOperationFailed::labels('none');
        }

        return $this->carrierCall(static fn (): ShipmentLabel => $handler->shipmentLabels($shipments));
    }

    /**
     * The handler that prints these shipments in one file, after checking they can be:
     * 1 to MAX_LABELS shipments, one handler, bulk-capable, every label available.
     *
     * @param  list<Shipment>  $shipments
     * @return ShippingHandler&ProvidesBulkLabels
     *
     * @throws ShipmentOperationFailed
     */
    public function bulkLabelHandler(array $shipments): ShippingHandler
    {
        if ($shipments === []) {
            throw ShipmentOperationFailed::labels('none');
        }

        if (count($shipments) > ProvidesBulkLabels::MAX_LABELS) {
            throw ShipmentOperationFailed::labels('too_many');
        }

        $handlerKeys = array_values(array_unique(array_map(static fn (Shipment $shipment): string => $shipment->handler, $shipments)));

        if (count($handlerKeys) > 1) {
            throw ShipmentOperationFailed::labels('mixed_handlers');
        }

        if (!$this->registry->get($handlerKeys[0]) instanceof ProvidesBulkLabels) {
            throw ShipmentOperationFailed::labels('unsupported');
        }

        $handler = $this->handlerWith($handlerKeys[0], ProvidesBulkLabels::class);

        foreach ($shipments as $shipment) {
            if (!$handler->hasLabel($shipment)) {
                throw ShipmentOperationFailed::labels('unavailable');
            }
        }

        return $handler;
    }

    /**
     * The outbound shipments of these orders that have a label now, for the bulk Print labels action.
     *
     * @param  list<int>  $orderIds
     * @return list<Shipment>
     */
    public function printableShipments(array $orderIds): array
    {
        $shipments = Shipment::query()
            ->whereIn('order_id', $orderIds)
            ->where('is_return', false)
            ->whereNotNull('active_key')
            ->whereNotNull('external_id')
            ->orderBy('id')
            ->get();

        return array_values($shipments->filter(function (Shipment $shipment): bool {
            $handler = $this->registry->get($shipment->handler);

            return $handler instanceof ProvidesLabels && $handler->hasLabel($shipment);
        })->all());
    }

    /**
     * @template TCapability of object
     *
     * @param  class-string<TCapability>  $capability
     * @return ShippingHandler&TCapability
     *
     * @throws ShipmentOperationFailed when the handler is not registered or lacks the capability
     */
    public function handlerWith(string $handlerKey, string $capability): ShippingHandler
    {
        $handler = $this->registry->get($handlerKey);

        if (!$handler instanceof $capability) {
            throw ShipmentOperationFailed::capabilityMissing($handlerKey, $capability);
        }

        return $handler;
    }

    private function register(Shipment $shipment, Order $order, OrderShipmentLine $line, CreatesShipments&ShippingHandler $handler, ShipmentOptions $options): Shipment
    {
        $creation = $handler->shipmentOptions($order);
        $request = new ShipmentRequest(
            shipment: $shipment,
            order: $order,
            line: $line,
            targetPointCode: $line->targetPointCode,
            parcelTemplate: $options->parcelTemplate ?? $creation->defaultParcelTemplate,
            sendingMethod: $options->sendingMethod ?? $creation->defaultSendingMethod,
            codAmount: $options->codAmount,
            insuranceAmount: $options->insuranceAmount,
            currency: $shipment->currency,
            reference: (string) $shipment->reference,
        );

        try {
            $result = $this->carrierCall(static fn () => $handler->createShipment($request));
        } catch (ShipmentOperationFailed $exception) {
            return $this->markFailed($shipment, $exception->getMessage());
        }

        return DB::transaction(function () use ($shipment, $result): Shipment {
            $meta = $shipment->meta ?? [];

            if ($result->raw !== []) {
                $meta['carrier_response'] = $result->raw;
            }

            $shipment->forceFill([
                'external_id' => $result->externalId,
                'tracking_number' => $result->trackingNumber ?? $shipment->tracking_number,
                'error' => null,
                'meta' => $meta,
            ])->save();

            ShipmentCreated::dispatch($shipment);

            $this->applyEvents($shipment, [
                new TrackingEvent($result->carrierStatus ?? $result->status->value, CarbonImmutable::now(), $result->status),
            ]);

            return $shipment;
        });
    }

    private function markFailed(Shipment $shipment, string $message): Shipment
    {
        $from = $shipment->status;

        DB::transaction(function () use ($shipment, $message, $from): void {
            $shipment->forceFill(['status' => ShipmentStatus::Failed, 'error' => $message])->save();

            if ($from !== ShipmentStatus::Failed) {
                ShipmentStatusChanged::dispatch($shipment, $from, ShipmentStatus::Failed);
            }
        });

        return $shipment;
    }

    /**
     * Records the events and moves the status; saves the shipment. Must run inside a transaction.
     *
     * @param  list<TrackingEvent>  $events
     */
    private function applyEvents(Shipment $shipment, array $events): void
    {
        usort($events, static fn (TrackingEvent $a, TrackingEvent $b): int => $a->occurredAt <=> $b->occurredAt);

        foreach ($events as $event) {
            // Stored in the application time zone, as Eloquent stores every datetime.
            $occurredAt = $event->occurredAt->setTimezone(date_default_timezone_get());

            $record = ShipmentEvent::query()->createOrFirst(
                ['shipment_id' => $shipment->getKey(), 'carrier_status' => $event->carrierStatus, 'occurred_at' => $occurredAt],
                ['status' => $event->status, 'payload' => $event->payload],
            );

            if (!$record->wasRecentlyCreated) {
                continue;
            }

            $hasNewerEvent = ShipmentEvent::query()
                ->where('shipment_id', $shipment->getKey())
                ->where('occurred_at', '>', $occurredAt)
                ->exists();

            if ($hasNewerEvent) {
                continue;
            }

            $shipment->carrier_status = $event->carrierStatus;

            if ($event->status instanceof ShipmentStatus) {
                $this->transition($shipment, $event->status, $occurredAt);
            }
        }

        $shipment->save();
    }

    private function transition(Shipment $shipment, ShipmentStatus $to, CarbonInterface $at): void
    {
        $from = $shipment->status;

        if ($from === $to || $from->isFinal()) {
            return;
        }

        $shipment->status = $to;

        if ($to->isDispatched() && $shipment->confirmed_at === null) {
            $shipment->confirmed_at = $at;
        }

        if ($to === ShipmentStatus::Delivered && $shipment->delivered_at === null) {
            $shipment->delivered_at = $at;
        }

        ShipmentStatusChanged::dispatch($shipment, $from, $to);
    }

    /**
     * Runs a carrier call; anything but ShipmentOperationFailed is logged (class and message
     * only, never the request) and replaced by a generic message for the admin.
     *
     * @template TResult
     *
     * @param  callable(): TResult  $call
     * @return TResult
     */
    private function carrierCall(callable $call): mixed
    {
        try {
            return $call();
        } catch (ShipmentOperationFailed $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            Log::error('coreshop-shipping: carrier call failed', [
                'exception' => $exception::class,
                'message' => mb_substr($exception->getMessage(), 0, 500),
            ]);

            throw ShipmentOperationFailed::unexpected();
        }
    }

    /**
     * @throws ShipmentOperationFailed
     */
    private function validateOptions(Order $order, CreatesShipments&ShippingHandler $handler, ShipmentOptions $options): void
    {
        $creation = $handler->shipmentOptions($order);

        if ($options->parcelTemplate !== null && !array_key_exists($options->parcelTemplate, $creation->parcelTemplates)) {
            throw ShipmentOperationFailed::invalidOption('parcel_template');
        }

        if ($options->sendingMethod !== null && !array_key_exists($options->sendingMethod, $creation->sendingMethods)) {
            throw ShipmentOperationFailed::invalidOption('sending_method');
        }

        if ($options->insuranceAmount !== null && !$creation->supportsInsurance) {
            throw ShipmentOperationFailed::invalidOption('insurance_amount');
        }

        if ($options->codAmount !== null) {
            $max = $this->maxCashOnDelivery($order, $handler);

            if ($max === null || $options->codAmount > $max) {
                throw ShipmentOperationFailed::cashOnDeliveryNotAllowed();
            }
        }
    }

    private function orderOf(Shipment $shipment): Order
    {
        $order = Order::withTrashed()->find($shipment->order_id);

        return $order instanceof Order ? $order : throw ShipmentOperationFailed::unknownLine((string) $shipment->line_key);
    }

    private function currency(Order $order): string
    {
        $code = $order->currency_code ?? null;

        return strtoupper(is_string($code) && strlen($code) === 3 ? $code : (string) config('money.defaultCurrency', 'PLN'));
    }

    /**
     * Order number, plus a short line suffix for separately shipped lines, so every parcel of
     * one order carries a distinct reference.
     */
    private function reference(Order $order, OrderShipmentLine $line): string
    {
        $number = (string) $order->uuid;

        return $line->isBulk() ? $number : $number.'-'.substr($line->key, 0, 8);
    }
}
