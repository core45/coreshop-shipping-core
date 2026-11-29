<?php

declare(strict_types=1);

namespace Core45\Shipping\Shipments;

use App\Models\Currency;
use App\Models\Order;
use App\Models\OrderItem;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Core45\Shipping\Contracts\Capabilities\AdoptsExistingShipments;
use Core45\Shipping\Contracts\Capabilities\CancelsShipments;
use Core45\Shipping\Contracts\Capabilities\CreatesReturns;
use Core45\Shipping\Contracts\Capabilities\CreatesShipments;
use Core45\Shipping\Contracts\Capabilities\ProvidesBulkLabels;
use Core45\Shipping\Contracts\Capabilities\ProvidesLabels;
use Core45\Shipping\Contracts\Capabilities\ReconcilesReturns;
use Core45\Shipping\Contracts\Capabilities\TracksShipments;
use Core45\Shipping\Contracts\ProvidesOperatorMessage;
use Core45\Shipping\Contracts\ResolvesOrderShipmentLines;
use Core45\Shipping\Contracts\ShippingHandler;
use Core45\Shipping\Enums\ShipmentStatus;
use Core45\Shipping\Events\ShipmentCreated;
use Core45\Shipping\Events\ShipmentStatusChanged;
use Core45\Shipping\Exceptions\ShipmentOperationFailed;
use Core45\Shipping\Models\Shipment;
use Core45\Shipping\Models\ShipmentEvent;
use Core45\Shipping\OnDeliveryPaymentMap;
use Core45\Shipping\Shipments\Data\OrderShipmentLine;
use Core45\Shipping\Shipments\Data\ReturnResult;
use Core45\Shipping\Shipments\Data\ShipmentLabel;
use Core45\Shipping\Shipments\Data\ShipmentOptions;
use Core45\Shipping\Shipments\Data\ShipmentRequest;
use Core45\Shipping\Shipments\Data\ShipmentResult;
use Core45\Shipping\Shipments\Data\TrackingEvent;
use Core45\Shipping\Shipments\Data\TrackingResult;
use Core45\Shipping\ShippingHandlerRegistry;
use Illuminate\Database\Eloquent\Collection;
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
    /** A Created row with no external id and no progress for this long counts as a lost create call. */
    public const int STUCK_AFTER_MINUTES = 10;

    /** Longest carrier error kept in shipments.error. */
    public const int MAX_ERROR_LENGTH = 1000;

    /**
     * meta key: carrier ids a Failed row had before it was retried (the rejected parcels).
     * Carrier packages must never adopt one of them again (InPost's reference lookup reads it).
     */
    public const string PREVIOUS_EXTERNAL_IDS = 'previous_external_ids';

    /**
     * meta key of a Failed row: the carrier id of a shipment the carrier already had for its
     * reference, refused because its data differs (ShipmentOperationFailed::conflict()). Read by
     * the Adopt and Ignore actions; cleared by any later attempt.
     */
    public const string CONFLICTING_EXTERNAL_ID = 'conflicting_external_id';

    /** meta key of a return: when the carrier's return expires (ISO 8601), from ReturnResult::$expiresAt. */
    public const string RETURN_EXPIRES_AT = 'return_expires_at';

    /**
     * meta keys shipping-core writes and reads itself. ShipmentResult::$forgetMetaKeys never
     * removes them: a carrier package forgets only its own keys.
     */
    public const array CORE_META_KEYS = [
        'options',
        'carrier_response',
        'return_of',
        'tracking_notified_at',
        self::PREVIOUS_EXTERNAL_IDS,
        self::CONFLICTING_EXTERNAL_ID,
        self::RETURN_EXPIRES_AT,
    ];

    /**
     * Pseudo line key of the order items that ship on no line (virtual products, order items
     * without a shipment_line_key) in the cash on delivery split; their value goes to the
     * carrier line (cashOnDeliveryShare()).
     */
    public const string UNASSIGNED_LINE_KEY = '_unassigned';

    public function __construct(
        private ShippingHandlerRegistry $registry,
        private ResolvesOrderShipmentLines $lines,
        private OnDeliveryPaymentMap $onDeliveryPayments,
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
     * Cash on delivery the Create form proposes for $line, minor units; null = none.
     *
     * Only for a line that collects on delivery (collectsOnDelivery()), and none while a parcel
     * collects in another currency (hasCashOnDeliveryInOtherCurrency()). The order total is
     * shared by all its parcels, so two parcels never both default to the full price.
     *
     * An order whose items record their shipment line (order_items.shipment_line_key, written by
     * the host OrderCreator) is split per line (cashOnDeliveryShare()): each collecting parcel
     * proposes its own share, capped at what is left to collect (remainingCashOnDelivery()), and
     * the last collecting parcel still to be created proposes its share plus what the other
     * parcels collect below their own shares (an admin lowered an earlier amount), capped at what
     * is left, so the parcels together collect the order total. A Returned parcel still holds its
     * line but collected nothing: its share is forfeited, never moved to another parcel. A
     * cancelled or failed parcel no longer holds its line, so its share is proposed again.
     *
     * An older order (no item has a line key) keeps the rule from before the split: the whole
     * remainder goes to the first collecting parcel. A separate line gets nothing while the bulk
     * line collects on delivery, can be shipped and has never had a shipment (the bulk parcel
     * will carry the order's cash); once the bulk line was shipped, even if that parcel was
     * cancelled or failed since, it gets what is left. A later parcel therefore usually gets
     * null, and the admin panel warns that it collects nothing.
     */
    public function suggestedCashOnDelivery(Order $order, OrderShipmentLine $line): ?int
    {
        if (!$this->collectsOnDelivery($order, $line) || $this->hasCashOnDeliveryInOtherCurrency($order)) {
            return null;
        }

        $shares = $this->cashOnDeliveryShares($order);

        if ($shares === null) {
            return $this->unsplitSuggestedCashOnDelivery($order, $line);
        }

        $remaining = $this->remainingCashOnDelivery($order);
        $share = $shares[$line->key] ?? 0;
        $active = Shipment::query()
            ->where('order_id', $order->getKey())
            ->where('is_return', false)
            ->whereNotNull('active_key')
            ->get()
            ->keyBy(static fn (Shipment $shipment): string => (string) $shipment->line_key);
        $others = array_values(array_filter(
            $this->collectingLines($order),
            static fn (OrderShipmentLine $other): bool => $other->key !== $line->key,
        ));

        if (array_any($others, static fn (OrderShipmentLine $other): bool => !$active->has($other->key))) {
            $amount = min($share, $remaining);
        } else {
            // The last collecting line to be created also covers what the other parcels collect
            // below their own share (an admin lowered an amount). A Returned parcel still holds
            // its line but collects nothing: its share is forfeited, not proposed here.
            $shortfall = 0;

            foreach ($others as $other) {
                if ($active->get($other->key)?->status === ShipmentStatus::Returned) {
                    continue;
                }

                $shortfall += max(0, ($shares[$other->key] ?? 0) - $this->reservedCashOnDeliveryForLine($order, $other->key));
            }

            $amount = min($remaining, $share + $shortfall);
        }

        return $amount > 0 ? $amount : null;
    }

    /**
     * Cash on delivery the reserving parcels of one line collect or may still collect, minor
     * units of the order currency (see reservedCashOnDelivery()).
     */
    private function reservedCashOnDeliveryForLine(Order $order, string $lineKey): int
    {
        $currency = $this->currency($order);

        return (int) $this->reservingShipments($order, null)
            ->filter(static fn (Shipment $shipment): bool => (string) $shipment->line_key === $lineKey && strtoupper((string) $shipment->currency) === $currency)
            ->sum('cod_amount');
    }

    /**
     * Whether the order's cash on delivery is split per shipment line: at least one of its
     * items records the line that carries it (order_items.shipment_line_key). False for orders
     * placed before the host wrote the key, and on a shop without the column.
     */
    public function splitsCashOnDeliveryByLine(Order $order): bool
    {
        return $this->lineWeights($order) !== null;
    }

    /**
     * $line's own share of the order's cash on delivery, minor units of the order currency; null
     * when the order is not split per line (splitsCashOnDeliveryByLine()) or the line does not
     * collect on delivery.
     *
     * The payable total (payableCashOnDelivery(), after the voucher and points discounts) is
     * split by the gross value of the items (goods and shipping) each line carries, largest
     * remainder first, so the shares add up to the total to the minor unit. Ties in the leftover
     * minor units go to the bulk line, then in line order. The value of items no collecting line
     * carries (virtual products, a line that does not collect, a line without a shipment
     * handler) goes to the carrier line: the bulk line when it collects, else the first
     * collecting line. No goods ship unpaid.
     */
    public function cashOnDeliveryShare(Order $order, OrderShipmentLine $line): ?int
    {
        return $this->cashOnDeliveryShares($order)[$line->key] ?? null;
    }

    /**
     * The rule for orders that are not split per line (see suggestedCashOnDelivery()).
     */
    private function unsplitSuggestedCashOnDelivery(Order $order, OrderShipmentLine $line): ?int
    {
        if (!$line->isBulk()) {
            foreach ($this->lines->lines($order) as $other) {
                if ($other->isBulk()
                    && $this->registry->get($other->handler) instanceof CreatesShipments
                    && $this->collectsOnDelivery($order, $other)
                    && !$this->hasEverShipped($order, $other->key)) {
                    return null;
                }
            }
        }

        $remaining = $this->remainingCashOnDelivery($order);

        return $remaining > 0 ? $remaining : null;
    }

    /**
     * Shippable lines that collect on delivery, in line order.
     *
     * @return list<OrderShipmentLine>
     */
    private function collectingLines(Order $order): array
    {
        return array_values(array_filter(
            $this->shippableLines($order),
            fn (OrderShipmentLine $line): bool => $this->collectsOnDelivery($order, $line),
        ));
    }

    /**
     * Each collecting line's share (cashOnDeliveryShare()); null when the order is not split.
     *
     * @return array<string, int>|null line key => minor units
     */
    private function cashOnDeliveryShares(Order $order): ?array
    {
        $weights = $this->lineWeights($order);

        if ($weights === null) {
            return null;
        }

        $collecting = $this->collectingLines($order);

        if ($collecting === []) {
            return [];
        }

        $lineOrder = array_map(static fn (OrderShipmentLine $line): string => $line->key, $this->lines->lines($order));
        $split = self::largestRemainder($this->payableCashOnDelivery($order), $weights, $lineOrder);
        $carrier = array_any($collecting, static fn (OrderShipmentLine $line): bool => $line->isBulk())
            ? OrderShipmentLine::BULK
            : $collecting[0]->key;

        $shares = [];

        foreach ($collecting as $line) {
            $shares[$line->key] = $split[$line->key] ?? 0;
        }

        foreach ($split as $key => $amount) {
            if (!array_key_exists($key, $shares)) {
                $shares[$carrier] += $amount;
            }
        }

        return $shares;
    }

    /**
     * Gross value (unit gross price times quantity, main currency minor units) of the order's
     * items per shipment line key; items without a key are summed under UNASSIGNED_LINE_KEY.
     * Null when no item has a key (an order placed before the key was written) or the shop has
     * no order_items.shipment_line_key column: the attribute is read raw, so a missing column is
     * a null key, never an error.
     *
     * @return array<string, int>|null
     */
    private function lineWeights(Order $order): ?array
    {
        $weights = [];
        $keyed = false;

        foreach (OrderItem::query()->where('order_id', $order->getKey())->orderBy('id')->get() as $item) {
            $key = $item->getAttributes()['shipment_line_key'] ?? null;
            $key = is_string($key) && $key !== '' ? $key : null;
            $keyed = $keyed || $key !== null;
            $key ??= self::UNASSIGNED_LINE_KEY;
            $weights[$key] = ($weights[$key] ?? 0) + max(0, $item->gross_price * (int) $item->quantity);
        }

        return $keyed ? $weights : null;
    }

    /**
     * Splits $total over $weights in proportion, in whole minor units that add up to $total:
     * each key gets the floor of its exact share, and the minor units left over go one each to
     * the keys with the largest fractional part. Ties: the bulk line first, then the order of
     * $lineOrder, then the key. With no weight at all, everything is under UNASSIGNED_LINE_KEY.
     *
     * @param  array<string, int>  $weights
     * @param  list<string>  $lineOrder
     * @return array<string, int>
     */
    private static function largestRemainder(int $total, array $weights, array $lineOrder): array
    {
        $sum = array_sum($weights);

        if ($total <= 0 || $sum <= 0) {
            return [self::UNASSIGNED_LINE_KEY => max(0, $total)];
        }

        // Keep $total * $weight inside an int: scale the weights down for a huge order (the
        // split stays proportional to within one part in $total).
        if ($sum > intdiv(PHP_INT_MAX, $total)) {
            $factor = intdiv($sum, intdiv(PHP_INT_MAX, $total)) + 1;
            $weights = array_map(static fn (int $weight): int => intdiv($weight, $factor), $weights);
            $sum = array_sum($weights);

            if ($sum <= 0) {
                return [self::UNASSIGNED_LINE_KEY => $total];
            }
        }

        $shares = [];
        $fractions = [];

        foreach ($weights as $key => $weight) {
            $key = (string) $key;
            $shares[$key] = intdiv($total * $weight, $sum);
            $fractions[$key] = ($total * $weight) % $sum;
        }

        $rank = array_flip($lineOrder);
        $keys = array_map(strval(...), array_keys($fractions));
        usort($keys, static fn (string $a, string $b): int => ($fractions[$b] <=> $fractions[$a])
            ?: (($a === OrderShipmentLine::BULK ? 0 : 1) <=> ($b === OrderShipmentLine::BULK ? 0 : 1))
            ?: (($rank[$a] ?? PHP_INT_MAX) <=> ($rank[$b] ?? PHP_INT_MAX))
            ?: strcmp($a, $b));

        $left = $total - array_sum($shares);

        foreach (array_slice($keys, 0, $left) as $key) {
            $shares[$key]++;
        }

        return $shares;
    }

    /**
     * Whether the line ever had an outbound shipment, in any status (a cancelled or failed one
     * included).
     */
    public function hasEverShipped(Order $order, string $lineKey): bool
    {
        return Shipment::query()
            ->where('order_id', $order->getKey())
            ->where('line_key', $lineKey)
            ->where('is_return', false)
            ->exists();
    }

    /**
     * Whether the order has an active outbound shipment (one holding its line).
     */
    public function hasActiveOutboundShipment(Order $order): bool
    {
        return Shipment::query()
            ->where('order_id', $order->getKey())
            ->where('is_return', false)
            ->whereNotNull('active_key')
            ->exists();
    }

    /**
     * Whether the customer pays $line's parcel on delivery: the order is unpaid, its payment
     * method is the on-delivery method configured for the line's handler
     * (coreshop-shipping.payment_rules.on_delivery_by_handler) and the handler supports cash on
     * delivery. A courier bulk line paid by courier cash on delivery next to a separate locker
     * line: only the courier line collects.
     */
    public function collectsOnDelivery(Order $order, OrderShipmentLine $line): bool
    {
        $paymentId = $this->onDeliveryPayments->paymentIdFor($line->handler);

        if ($order->paid || $paymentId === null || (int) $order->payment_method_id !== $paymentId) {
            return false;
        }

        return $this->registry->get($line->handler)?->supportsCashOnDelivery() ?? false;
    }

    /**
     * The most all parcels of the order may collect together, minor units: the order total.
     */
    public function payableCashOnDelivery(Order $order): int
    {
        return max(0, (int) ($order->total_in_currency ?? $order->total));
    }

    /**
     * Cash on delivery still to be assigned to a parcel of the order, minor units: the order
     * total minus reservedCashOnDelivery(). $exceptShipmentId leaves one shipment out of the sum.
     */
    public function remainingCashOnDelivery(Order $order, ?int $exceptShipmentId = null): int
    {
        return max(0, $this->payableCashOnDelivery($order) - $this->reservedCashOnDelivery($order, $exceptShipmentId));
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
                $locked = $this->lockOrder($order, $line->key);

                if ($this->hasActiveShipment($order, $line->key)) {
                    throw ShipmentOperationFailed::alreadyExists();
                }

                $this->assertCashOnDeliveryFits($locked, $line, $options->codAmount);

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
     * Sends a Failed shipment to the carrier again with its stored options (meta['options']: the
     * ones it was created with, or what an adopted parcel had at the carrier), read under the
     * row lock; cod_amount and insurance_amount are set to what is sent. A return whose outcome
     * is unknown is sent through CreatesReturns again instead.
     *
     * @throws ShipmentOperationFailed when it is not Failed, or another active shipment took its line meanwhile
     */
    public function retry(Shipment $shipment): Shipment
    {
        if (!$this->isRetryable($shipment)) {
            throw ShipmentOperationFailed::notInState('retry');
        }

        if ($shipment->is_return) {
            return $this->retryReturn($shipment);
        }

        $order = $this->orderOf($shipment);
        $line = $this->line($order, (string) $shipment->line_key) ?? throw ShipmentOperationFailed::unknownLine((string) $shipment->line_key);
        $handler = $this->handlerWith($line->handler, CreatesShipments::class);
        $options = new ShipmentOptions;

        try {
            DB::transaction(function () use ($shipment, $order, $line, &$options): void {
                $locked = $this->lockOrder($order, $line->key);
                $current = Shipment::query()->whereKey($shipment->getKey())->lockForUpdate()->firstOrFail();

                if (!$this->isRetryable($current)) {
                    throw ShipmentOperationFailed::notInState('retry');
                }

                // The options are read from the locked row: an adopt that landed since rewrote them.
                $stored = $current->meta['options'] ?? [];
                $options = ShipmentOptions::fromArray(is_array($stored) ? $stored : []);

                // A Failed row must win its line back; an unknown-outcome row still holds it.
                if ($current->status === ShipmentStatus::Failed && $this->hasActiveShipment($order, (string) $shipment->line_key)) {
                    throw ShipmentOperationFailed::alreadyExists();
                }

                // A Failed row's cash on delivery stopped counting; it must still fit next to
                // the parcels created since. Any row may only collect while the customer still
                // pays on delivery (the order may have been paid since).
                if ($current->status === ShipmentStatus::Failed) {
                    $this->assertCashOnDeliveryFits($locked, $line, $options->codAmount, (int) $shipment->getKey());
                } else {
                    $this->assertCollectsOnDelivery($locked, $line, $options->codAmount);
                }

                // A Failed row drops the carrier id of its rejected parcel (kept in meta), so a
                // poll, refresh or webhook during the new call cannot read that parcel and fail
                // the row again while the new one is being registered.
                if ($current->status === ShipmentStatus::Failed && $current->external_id !== null) {
                    $meta = $current->meta ?? [];
                    $previous = is_array($meta[self::PREVIOUS_EXTERNAL_IDS] ?? null) ? $meta[self::PREVIOUS_EXTERNAL_IDS] : [];
                    $meta[self::PREVIOUS_EXTERNAL_IDS] = array_values(array_unique([...$previous, $current->external_id]));
                    $current->forceFill(['external_id' => null, 'tracking_number' => null, 'carrier_status' => null, 'meta' => $meta]);
                }

                // The claim: a fresh updated_at (even when nothing else changes, as on a row
                // stuck without an error) makes the row not retryable for STUCK_AFTER_MINUTES,
                // so a second click that waited on this lock stops at the check above.
                // The columns say what this attempt sends, so the amounts shown and reserved are the
                // ones the carrier gets.
                $meta = $current->meta ?? [];
                unset($meta[self::CONFLICTING_EXTERNAL_ID]);
                $current->forceFill([
                    'status' => ShipmentStatus::Created,
                    'error' => null,
                    'cod_amount' => $options->codAmount,
                    'insurance_amount' => $options->insuranceAmount,
                    'meta' => $meta,
                    'updated_at' => now(),
                ])->save();
                $shipment->setRawAttributes($current->getAttributes(), true);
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
     * Whether Retry may send this shipment to the carrier again: a rejected (Failed) one, or one
     * whose create call ended without an answer (still Created, no external id, and no change
     * for STUCK_AFTER_MINUTES since the "outcome unknown" error or the last attempt, e.g. the
     * PHP process died mid-call). The wait lets a slow answer or webhook land first; the
     * carrier call is idempotent per shipment row (see CreatesShipments), so a retry of an
     * unknown outcome does not register a second parcel.
     *
     * A return follows the same rule for an unknown outcome only. A carrier that cannot look a
     * return up by reference (InPost Returns can look one up by id only) may then register a
     * second, unused return, so the admin first checks the carrier panel and, when the return
     * is there, enters its id instead (adoptExistingReturn()).
     */
    public function isRetryable(Shipment $shipment): bool
    {
        // A Failed return is not retried: it no longer counts as open, so Create return is offered again.
        if ($shipment->status === ShipmentStatus::Failed) {
            return !$shipment->is_return;
        }

        if ($shipment->status !== ShipmentStatus::Created || $shipment->external_id !== null) {
            return false;
        }

        return $shipment->updated_at !== null && $shipment->updated_at->lt(now()->subMinutes(self::STUCK_AFTER_MINUTES));
    }

    /**
     * Whether an open return already exists for this shipment: not cancelled, not failed, and
     * not a registered return that expired before the customer used it
     * (isExpiredUnusedReturn()), which the daily shipping:expire-returns sweep cancels anyway.
     */
    public function hasOpenReturn(Shipment $original): bool
    {
        return Shipment::query()
            ->where('order_id', $original->order_id)
            ->where('is_return', true)
            ->whereNotIn('status', [ShipmentStatus::Cancelled->value, ShipmentStatus::Failed->value])
            ->where('meta->return_of', $original->id)
            ->get()
            ->contains(fn (Shipment $return): bool => !$this->isExpiredUnusedReturn($return));
    }

    /**
     * A return the carrier registered (it has an external id) whose expiry
     * (meta[RETURN_EXPIRES_AT]) has passed while it is still Created, i.e. the customer never
     * dropped it off. Compared in PHP: the stored offset depends on the carrier's answer.
     * A return of unknown outcome (no external id) or without a known expiry never expires here.
     */
    public function isExpiredUnusedReturn(Shipment $return): bool
    {
        if (!$return->is_return || $return->status !== ShipmentStatus::Created || $return->external_id === null) {
            return false;
        }

        $expiresAt = self::returnExpiry($return);

        return $expiresAt instanceof CarbonImmutable && $expiresAt->isPast();
    }

    /**
     * Cancels every return that expired unused (isExpiredUnusedReturn()), each under a row lock
     * and re-checked there: a local Cancelled event (payload source 'expired') and a note in the
     * row's note column (not error: nothing failed). Returns how many were cancelled.
     */
    public function expireUnusedReturns(): int
    {
        $expired = 0;

        Shipment::query()
            ->where('is_return', true)
            ->where('status', ShipmentStatus::Created->value)
            ->whereNotNull('external_id')
            ->whereNotNull('meta->'.self::RETURN_EXPIRES_AT)
            ->chunkById(100, function (Collection $chunk) use (&$expired): void {
                foreach ($chunk as $return) {
                    if ($this->isExpiredUnusedReturn($return) && $this->expireReturn($return)) {
                        $expired++;
                    }
                }
            });

        return $expired;
    }

    /**
     * Re-reads the shipment from the carrier and applies what changed. The carrier id is read
     * before the call: an answer that arrives after a Retry moved the row to another parcel is
     * about the old one and is dropped (see applyTracking()).
     *
     * @throws ShipmentOperationFailed
     */
    public function refresh(Shipment $shipment): Shipment
    {
        $handler = $this->handlerWith($shipment->handler, TracksShipments::class);
        $expectedExternalId = $shipment->external_id;
        $result = $this->carrierCall(static fn (): TrackingResult => $handler->track($shipment));

        return $this->applyTracking($shipment, $result, $expectedExternalId);
    }

    /**
     * Applies a tracking update idempotently: each event is recorded once; a repeated event is
     * a no-op; an event older than one already recorded only joins the history; an unknown
     * carrier status is kept raw in carrier_status while status stays unchanged; a final
     * status is never left. confirmed_at and delivered_at are set on first reaching those
     * stages, and ShipmentStatusChanged fires after commit for every real change.
     *
     * $expectedExternalId: the carrier id the result was read for (read before the carrier
     * call). When the row has another one by now (a Retry moved it to a new parcel), the result
     * is stale and nothing changes. Null skips the check.
     */
    public function applyTracking(Shipment $shipment, TrackingResult $result, ?string $expectedExternalId = null): Shipment
    {
        $updated = DB::transaction(function () use ($shipment, $result, $expectedExternalId): Shipment {
            $locked = Shipment::query()->whereKey($shipment->getKey())->lockForUpdate()->firstOrFail();

            if (self::isStale($locked, $expectedExternalId)) {
                return $locked;
            }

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

        $updated = DB::transaction(function () use ($shipment): Shipment {
            $locked = Shipment::query()->whereKey($shipment->getKey())->lockForUpdate()->firstOrFail();
            $this->applyEvents($locked, [new TrackingEvent(ShipmentStatus::Cancelled->value, CarbonImmutable::now(), ShipmentStatus::Cancelled, ['source' => 'admin'])], local: true);

            return $locked;
        });

        $shipment->setRawAttributes($updated->getAttributes(), true);

        return $updated;
    }

    /**
     * Registers a customer return and stores it as a shipments row with is_return = true.
     *
     * The row is claimed before the carrier call, like create(). A carrier refusal
     * (ShipmentOperationFailed) marks it Failed, which frees the shipment for a new return. Any
     * other failure (timeout, 5xx) leaves the outcome unknown: the row stays Created and open,
     * so no second return can be created, and Retry resends it after STUCK_AFTER_MINUTES.
     *
     * @throws ShipmentOperationFailed when no return is possible, one is already open, the
     *                                 carrier refuses, or the outcome is unknown
     */
    public function createReturn(Shipment $original): Shipment
    {
        $handler = $this->handlerWith($original->handler, CreatesReturns::class);

        if ($original->is_return) {
            throw ShipmentOperationFailed::notInState('return');
        }

        if ($this->hasOpenReturn($original)) {
            throw ShipmentOperationFailed::returnExists();
        }

        if (!$handler->canCreateReturn($original)) {
            throw ShipmentOperationFailed::notInState('return');
        }

        // Claimed before the carrier call, like create(): a double submit finds the open return.
        $return = DB::transaction(function () use ($original): Shipment {
            Shipment::query()->whereKey($original->getKey())->lockForUpdate()->first();

            if ($this->hasOpenReturn($original)) {
                throw ShipmentOperationFailed::returnExists();
            }

            return Shipment::query()->create([
                'order_id' => $original->order_id,
                'handler' => $original->handler,
                'line_key' => $original->line_key,
                'is_return' => true,
                'status' => ShipmentStatus::Created,
                'currency' => $original->currency,
                'reference' => $original->reference,
                'meta' => ['return_of' => $original->id],
            ]);
        });

        return $this->registerReturn($return, $original, $handler);
    }

    /**
     * Whether the admin may enter the carrier's id of a return that a lost answer left without
     * one (adoptExistingReturn()): in the same window as Retry (isRetryable()), so a Retry or
     * an adopt in flight (each refreshes updated_at when it claims the row) closes the other.
     */
    public function canAdoptExistingReturn(Shipment $return): bool
    {
        return $return->is_return
            && $this->isRetryable($return)
            && $this->registry->get($return->handler) instanceof ReconcilesReturns;
    }

    /**
     * Makes the return the admin found in the carrier panel this row's return, instead of a
     * Retry that would register a second one: the carrier reads it by id (ReconcilesReturns,
     * nothing is created), then the row is claimed under a lock, re-checked and stored like a
     * new return (code, tracking number, expiry; ShipmentCreated mails the customer).
     *
     * @throws ShipmentOperationFailed when the row no longer waits for an id, the id is used by
     *                                 another return, or the carrier does not confirm it
     */
    public function adoptExistingReturn(Shipment $return, string $externalId): Shipment
    {
        $externalId = trim($externalId);

        if ($externalId === '' || !$this->canAdoptExistingReturn($return)) {
            throw ShipmentOperationFailed::notInState('adopt_return');
        }

        $handler = $this->handlerWith($return->handler, ReconcilesReturns::class);
        $result = $this->carrierCall(static fn (): ReturnResult => $handler->adoptExistingReturn($return, $externalId));

        if ($result->externalId !== $externalId) {
            throw ShipmentOperationFailed::notInState('adopt_return');
        }

        try {
            DB::transaction(function () use ($return, $externalId): void {
                $locked = Shipment::query()->whereKey($return->getKey())->lockForUpdate()->firstOrFail();

                if (!$locked->is_return || !$this->isRetryable($locked)) {
                    throw ShipmentOperationFailed::notInState('adopt_return');
                }

                $taken = Shipment::query()
                    ->where('handler', $locked->handler)
                    ->where('is_return', true)
                    ->where('external_id', $externalId)
                    ->whereKeyNot($locked->getKey())
                    ->exists();

                if ($taken) {
                    throw ShipmentOperationFailed::returnIdTaken($externalId);
                }

                $locked->forceFill(['updated_at' => now()])->save();
            });
        } catch (ShipmentOperationFailed $exception) {
            $return->refresh();

            throw $exception;
        }

        return $this->storeReturn($return, $result, 'adopt');
    }

    /**
     * The carrier shipment a Failed row refused as not its parcel (see CONFLICTING_EXTERNAL_ID),
     * while the row is still Failed; null otherwise.
     */
    public function conflictingExternalId(Shipment $shipment): ?string
    {
        $id = $shipment->meta[self::CONFLICTING_EXTERNAL_ID] ?? null;

        return $shipment->status === ShipmentStatus::Failed && !$shipment->is_return && is_string($id) && $id !== '' ? $id : null;
    }

    /**
     * Makes the carrier shipment a Failed row refused (conflictingExternalId()) the row's own
     * parcel, after the admin checked it is the right one: the carrier re-reads it
     * (AdoptsExistingShipments), then the row is claimed like retry() does (order and row
     * locks, the line must still be free) and takes over what the carrier has, its pickup
     * point, size and amounts included, in the columns and in meta['options'] (what a later
     * retry() sends). Nothing is created at the carrier. ShipmentCreated fires, so tracking
     * starts as for a new parcel.
     *
     * @throws ShipmentOperationFailed when there is nothing to adopt, the carrier refuses it,
     *                                 or another shipment took the line meanwhile
     */
    public function adoptExisting(Shipment $shipment): Shipment
    {
        $externalId = $this->conflictingExternalId($shipment) ?? throw ShipmentOperationFailed::notInState('adopt');
        $handler = $this->handlerWith($shipment->handler, AdoptsExistingShipments::class);
        $result = $this->carrierCall(static fn (): ShipmentResult => $handler->adoptExistingShipment($shipment, $externalId));

        if ($result->externalId !== $externalId) {
            throw ShipmentOperationFailed::notInState('adopt');
        }

        $shipmentCurrency = strtoupper((string) $shipment->currency);

        if ($result->currency !== null
            && (($result->codAmount ?? 0) > 0 || ($result->insuranceAmount ?? 0) > 0)
            && strtoupper($result->currency) !== $shipmentCurrency) {
            throw ShipmentOperationFailed::cashOnDeliveryCurrencyMismatch($shipmentCurrency);
        }

        $order = $this->orderOf($shipment);

        try {
            $updated = DB::transaction(function () use ($shipment, $order, $externalId, $result): Shipment {
                $lockedOrder = $this->lockOrder($order, (string) $shipment->line_key);
                $locked = Shipment::query()->whereKey($shipment->getKey())->lockForUpdate()->firstOrFail();

                if ($this->conflictingExternalId($locked) !== $externalId) {
                    throw ShipmentOperationFailed::notInState('adopt');
                }

                if ($this->hasActiveShipment($order, (string) $locked->line_key)) {
                    throw ShipmentOperationFailed::alreadyExists();
                }

                $this->assertCashOnDeliveryFits($lockedOrder, $this->line($lockedOrder, (string) $locked->line_key), $result->codAmount, (int) $shipment->getKey());

                $meta = $locked->meta ?? [];
                unset($meta[self::CONFLICTING_EXTERNAL_ID]);

                if ($result->raw !== []) {
                    $meta['carrier_response'] = $result->raw;
                }

                // A later Retry sends meta['options']: they become what the carrier has, so a
                // retry of the adopted parcel neither collects the old amount nor leaves the
                // columns disagreeing with it. The sending method stays the admin's choice.
                $stored = is_array($meta['options'] ?? null) ? $meta['options'] : [];
                $previous = ShipmentOptions::fromArray($stored);
                $meta['options'] = new ShipmentOptions(
                    parcelTemplate: $result->parcelTemplate ?? $previous->parcelTemplate,
                    sendingMethod: $previous->sendingMethod,
                    codAmount: $result->codAmount,
                    insuranceAmount: $result->insuranceAmount,
                )->toArray();

                $locked->forceFill([
                    'status' => ShipmentStatus::Created,
                    'external_id' => $externalId,
                    'tracking_number' => $result->trackingNumber,
                    'carrier_status' => null,
                    'error' => null,
                    'target_point_code' => $result->targetPointCode ?? $locked->target_point_code,
                    'parcel' => $result->parcelTemplate !== null ? ['template' => $result->parcelTemplate] : $locked->parcel,
                    'cod_amount' => $result->codAmount,
                    'insurance_amount' => $result->insuranceAmount,
                    'meta' => $meta,
                    'updated_at' => now(),
                ])->save();

                ShipmentCreated::dispatch($locked);

                $this->applyEvents($locked, [
                    new TrackingEvent($result->carrierStatus ?? $result->status->value, CarbonImmutable::now(), $result->status, ['source' => 'adopt']),
                ], local: true);

                return $locked;
            });
        } catch (UniqueConstraintViolationException) {
            $shipment->refresh();

            throw ShipmentOperationFailed::alreadyExists();
        } catch (ShipmentOperationFailed $exception) {
            $shipment->refresh();

            throw $exception;
        }

        $shipment->setRawAttributes($updated->getAttributes(), true);

        return $updated;
    }

    /**
     * Records that the carrier shipment a Failed row refused (conflictingExternalId()) is not
     * the row's parcel: it joins meta[PREVIOUS_EXTERNAL_IDS], which the carrier's reference
     * lookup skips, so Retry creates a new parcel. The carrier shipment itself stays registered:
     * the admin cancels it in the carrier's panel.
     *
     * @throws ShipmentOperationFailed when there is nothing to ignore
     */
    public function ignoreExisting(Shipment $shipment): Shipment
    {
        try {
            $updated = DB::transaction(function () use ($shipment): Shipment {
                $locked = Shipment::query()->whereKey($shipment->getKey())->lockForUpdate()->firstOrFail();
                $externalId = $this->conflictingExternalId($locked) ?? throw ShipmentOperationFailed::notInState('ignore');
                $meta = $locked->meta ?? [];
                $previous = is_array($meta[self::PREVIOUS_EXTERNAL_IDS] ?? null) ? $meta[self::PREVIOUS_EXTERNAL_IDS] : [];
                $meta[self::PREVIOUS_EXTERNAL_IDS] = array_values(array_unique([...$previous, $externalId]));
                unset($meta[self::CONFLICTING_EXTERNAL_ID]);
                $locked->forceFill(['meta' => $meta])->save();

                return $locked;
            });
        } catch (ShipmentOperationFailed $exception) {
            $shipment->refresh();

            throw $exception;
        }

        $shipment->setRawAttributes($updated->getAttributes(), true);

        return $updated;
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

    /**
     * Retry of a return whose carrier call ended without an answer: the same row is claimed
     * again (a fresh updated_at closes the retry window for a second click) and the carrier
     * is asked again for the shipment it returns.
     *
     * @throws ShipmentOperationFailed
     */
    private function retryReturn(Shipment $return): Shipment
    {
        $originalId = $return->meta['return_of'] ?? null;
        $original = is_numeric($originalId) ? Shipment::query()->find((int) $originalId) : null;

        if (!$original instanceof Shipment) {
            throw ShipmentOperationFailed::notInState('retry');
        }

        $handler = $this->handlerWith($return->handler, CreatesReturns::class);

        try {
            DB::transaction(function () use ($return): void {
                $current = Shipment::query()->whereKey($return->getKey())->lockForUpdate()->firstOrFail();

                if (!$this->isRetryable($current)) {
                    throw ShipmentOperationFailed::notInState('retry');
                }

                // The "outcome unknown" warning stays until the carrier answers: success clears
                // it, another unknown outcome writes it again, a refusal replaces it.
                $current->forceFill(['updated_at' => now()])->save();
                $return->setRawAttributes($current->getAttributes(), true);
            });
        } catch (ShipmentOperationFailed $exception) {
            $return->refresh();

            throw $exception;
        }

        return $this->registerReturn($return, $original, $handler);
    }

    /**
     * Calls the carrier for a claimed return row and stores the answer.
     *
     * @throws ShipmentOperationFailed
     */
    private function registerReturn(Shipment $return, Shipment $original, CreatesReturns&ShippingHandler $handler): Shipment
    {
        try {
            $result = $handler->createReturn($original);
        } catch (ShipmentOperationFailed $exception) {
            $this->markFailed($return, $exception->getMessage());

            throw $exception;
        } catch (Throwable $exception) {
            // The carrier may have registered the return: the row keeps its claim (Created,
            // open), so a second Create return is refused; Retry opens after STUCK_AFTER_MINUTES.
            $this->logCarrierFailure($exception);
            $unknown = ShipmentOperationFailed::returnOutcomeUnknown();
            $return->forceFill(['error' => $unknown->getMessage()])->save();

            throw $unknown;
        }

        return $this->storeReturn($return, $result, 'return');
    }

    /**
     * Stores what the carrier has for a return row and starts it like a new return:
     * ShipmentCreated (the customer mail) and a local event with payload source $source.
     */
    private function storeReturn(Shipment $return, ReturnResult $result, string $source): Shipment
    {
        $updated = DB::transaction(function () use ($return, $result, $source): Shipment {
            $locked = Shipment::query()->whereKey($return->getKey())->lockForUpdate()->firstOrFail();

            $locked->forceFill([
                'external_id' => $result->externalId,
                'tracking_number' => $result->trackingNumber,
                'error' => null,
                'meta' => array_filter([
                    ...($locked->meta ?? []),
                    'return_code' => $result->returnCode,
                    'label_url' => $result->labelUrl,
                    self::RETURN_EXPIRES_AT => $result->expiresAt?->toIso8601String(),
                    'carrier_response' => $result->raw !== [] ? $result->raw : null,
                ], static fn (mixed $value): bool => $value !== null),
            ])->save();

            ShipmentCreated::dispatch($locked);
            $this->applyEvents($locked, [new TrackingEvent($result->status->value, CarbonImmutable::now(), $result->status, ['source' => $source])], local: true);

            return $locked;
        });

        $return->setRawAttributes($updated->getAttributes(), true);

        return $updated;
    }

    /**
     * Cancels one return that expired unused, re-checked under its row lock.
     */
    private function expireReturn(Shipment $return): bool
    {
        $updated = DB::transaction(function () use ($return): ?Shipment {
            $locked = Shipment::query()->whereKey($return->getKey())->lockForUpdate()->first();

            if (!$locked instanceof Shipment || !$this->isExpiredUnusedReturn($locked)) {
                return null;
            }

            $expiresAt = self::returnExpiry($locked) ?? CarbonImmutable::now();
            $locked->note = __('coreshop-shipping::shipments.notes.return_expired', [
                'date' => $expiresAt->setTimezone(date_default_timezone_get())->format('d.m.Y H:i'),
            ]);

            $this->applyEvents($locked, [new TrackingEvent(
                ShipmentStatus::Cancelled->value,
                CarbonImmutable::now(),
                ShipmentStatus::Cancelled,
                ['source' => 'expired', self::RETURN_EXPIRES_AT => $expiresAt->toIso8601String()],
            )], local: true);

            return $locked;
        });

        if (!$updated instanceof Shipment) {
            return false;
        }

        $return->setRawAttributes($updated->getAttributes(), true);

        return true;
    }

    private static function returnExpiry(Shipment $return): ?CarbonImmutable
    {
        $value = $return->meta[self::RETURN_EXPIRES_AT] ?? null;

        if (!is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value);
        } catch (Throwable) {
            return null;
        }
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
            $result = $handler->createShipment($request);
        } catch (ShipmentOperationFailed $exception) {
            return $this->markFailed($shipment, $exception->getMessage(), conflictingExternalId: $exception->conflictingExternalId);
        } catch (Throwable $exception) {
            // A timeout may come after the carrier accepted the parcel: the row keeps its line
            // (still Created, active) so nothing can register a second parcel; Retry resends it.
            // A handler that resolves a lost call its own way says how (ProvidesOperatorMessage).
            $this->logCarrierFailure($exception);
            $message = $exception instanceof ProvidesOperatorMessage ? $exception->operatorMessage() : ShipmentOperationFailed::outcomeUnknown()->getMessage();

            return $this->recordUnknownOutcome($shipment, $message);
        }

        return $this->storeCreated($shipment, $result, 'create');
    }

    /**
     * Stores the "outcome unknown" message on the row, re-read under its lock, only while it still
     * waits for an answer (outbound, Created, no external id). A row another worker completed or
     * failed during this call is left as it is: the message is about this call only.
     */
    private function recordUnknownOutcome(Shipment $shipment, string $message): Shipment
    {
        $updated = DB::transaction(static function () use ($shipment, $message): Shipment {
            $locked = Shipment::query()->whereKey($shipment->getKey())->lockForUpdate()->firstOrFail();

            if (!$locked->is_return && $locked->status === ShipmentStatus::Created && $locked->external_id === null) {
                $locked->forceFill(['error' => mb_substr($message, 0, self::MAX_ERROR_LENGTH)])->save();
            }

            return $locked;
        });

        $shipment->setRawAttributes($updated->getAttributes(), true);

        return $shipment;
    }

    /**
     * Records a parcel the carrier did register for a row whose create call ended without an
     * answer (still Created, outbound, no external id), for a carrier whose create call cannot
     * look a lost call up by itself: the admin found the parcel in the carrier's panel. Nothing
     * is sent to the carrier. The row takes $result exactly as a successful create does
     * (external id, tracking number, carrier response, error cleared, $result->forgetMetaKeys
     * removed), and ShipmentCreated and the create tracking event fire.
     *
     * @throws ShipmentOperationFailed when $result has no external id, or the row (re-read under
     *                                 its lock) no longer waits for an answer
     */
    public function recordLostCreate(Shipment $shipment, ShipmentResult $result): Shipment
    {
        if ($result->externalId === null || $result->externalId === '') {
            throw ShipmentOperationFailed::notInState('adopt');
        }

        return $this->storeCreated($shipment, $result, 'lost_create', static function (Shipment $locked): void {
            if ($locked->is_return || $locked->status !== ShipmentStatus::Created || $locked->external_id !== null) {
                throw ShipmentOperationFailed::notInState('adopt');
            }
        });
    }

    /**
     * Stores a carrier's create answer on the row, re-read under its lock: a webhook may have
     * updated it during the carrier call. $guard may refuse the locked row. The external id and
     * the removal of $result->forgetMetaKeys are one write. A core key in $result->forgetMetaKeys
     * (CORE_META_KEYS) is kept, never refused with an exception: the carrier has the parcel by
     * now, and a throw here would lose its id.
     *
     * @param  (callable(Shipment): void)|null  $guard
     */
    private function storeCreated(Shipment $shipment, ShipmentResult $result, string $source, ?callable $guard = null): Shipment
    {
        $updated = DB::transaction(function () use ($shipment, $result, $source, $guard): Shipment {
            $locked = Shipment::query()->whereKey($shipment->getKey())->lockForUpdate()->firstOrFail();

            if ($guard !== null) {
                $guard($locked);
            }

            $meta = $locked->meta ?? [];

            unset($meta[self::CONFLICTING_EXTERNAL_ID]);

            foreach (array_diff($result->forgetMetaKeys, self::CORE_META_KEYS) as $key) {
                unset($meta[$key]);
            }

            if ($result->raw !== []) {
                $meta['carrier_response'] = $result->raw;
            }

            $locked->forceFill([
                'external_id' => $result->externalId ?? $locked->external_id,
                'tracking_number' => $result->trackingNumber ?? $locked->tracking_number,
                'error' => null,
                'meta' => $meta,
            ])->save();

            ShipmentCreated::dispatch($locked);

            $this->applyEvents($locked, [
                new TrackingEvent($result->carrierStatus ?? $result->status->value, CarbonImmutable::now(), $result->status, ['source' => $source]),
            ], local: true);

            return $locked;
        });

        $shipment->setRawAttributes($updated->getAttributes(), true);

        return $updated;
    }

    /**
     * Marks the shipment Failed with the carrier's reason (cut to MAX_ERROR_LENGTH), for a
     * rejection the carrier reports later (InPost: every offer unavailable). Frees the line, so
     * Create or Retry may send it again. A Delivered, Returned or Cancelled shipment is left
     * as it is; ShipmentStatusChanged fires only on the change into Failed.
     *
     * $expectedExternalId: the carrier id the rejection is about; a row that points at another
     * parcel by now (a Retry) is left as it is. Null skips the check.
     *
     * $conflictingExternalId: a carrier shipment refused as not this row's parcel, kept in
     * meta[CONFLICTING_EXTERNAL_ID] for Adopt and Ignore; null clears an earlier one.
     */
    public function markFailed(Shipment $shipment, string $message, ?string $expectedExternalId = null, ?string $conflictingExternalId = null): Shipment
    {
        $updated = DB::transaction(static function () use ($shipment, $message, $expectedExternalId, $conflictingExternalId): Shipment {
            $locked = Shipment::query()->whereKey($shipment->getKey())->lockForUpdate()->firstOrFail();
            $from = $locked->status;

            if (self::isStale($locked, $expectedExternalId) || ($from->isFinal() && $from !== ShipmentStatus::Failed)) {
                return $locked;
            }

            $meta = $locked->meta ?? [];
            unset($meta[self::CONFLICTING_EXTERNAL_ID]);

            if ($conflictingExternalId !== null && $conflictingExternalId !== '') {
                $meta[self::CONFLICTING_EXTERNAL_ID] = $conflictingExternalId;
            }

            $locked->forceFill(['status' => ShipmentStatus::Failed, 'error' => mb_substr($message, 0, self::MAX_ERROR_LENGTH), 'meta' => $meta])->save();

            if ($from !== ShipmentStatus::Failed) {
                ShipmentStatusChanged::dispatch($locked, $from, ShipmentStatus::Failed);
            }

            return $locked;
        });

        $shipment->setRawAttributes($updated->getAttributes(), true);

        return $shipment;
    }

    /**
     * Records the events and moves the status; saves the shipment. Must run inside a transaction.
     *
     * Carrier events are ordered by the carrier's own timestamps: one older than an already
     * recorded carrier event only joins the history. Local events ($local, or an event's own
     * TrackingEvent::$local: the create result, an admin cancel, a status read without a carrier
     * time) carry the shop's clock, so they are left out of that comparison; a local
     * event moves the status only forward (or into a final status), so it can never undo a
     * carrier update that landed first.
     *
     * @param  list<TrackingEvent>  $events
     */
    private function applyEvents(Shipment $shipment, array $events, bool $local = false): void
    {
        usort($events, static fn (TrackingEvent $a, TrackingEvent $b): int => $a->occurredAt <=> $b->occurredAt);

        foreach ($events as $event) {
            // Stored in the application time zone, as Eloquent stores every datetime, and in
            // whole seconds: the one place event times are normalised, so the unique key, the
            // newest-event comparison and confirmed_at/delivered_at all see the same second
            // (truncated; a MySQL DATETIME(0) would round a fractional value up instead).
            $occurredAt = $event->occurredAt->setTimezone(date_default_timezone_get())->setMicrosecond(0);

            $isLocal = $local || $event->local;
            $record = ShipmentEvent::query()->createOrFirst(
                ['shipment_id' => $shipment->getKey(), 'carrier_status' => $event->carrierStatus, 'occurred_at' => $occurredAt],
                ['status' => $event->status, 'payload' => $event->payload, 'is_local' => $isLocal],
            );

            if (!$record->wasRecentlyCreated) {
                continue;
            }

            if ($isLocal) {
                $shipment->carrier_status ??= $event->carrierStatus;

                if ($event->status instanceof ShipmentStatus && ($event->status->isFinal() || self::stage($event->status) > self::stage($shipment->status))) {
                    $shipment->carrier_status = $event->carrierStatus;
                    $this->transition($shipment, $event->status, $occurredAt);
                }

                continue;
            }

            $hasNewerEvent = ShipmentEvent::query()
                ->where('shipment_id', $shipment->getKey())
                ->where('is_local', false)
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

    /**
     * Delivery progress, for "only forward" decisions on local events. Final statuses rank last.
     */
    private static function stage(ShipmentStatus $status): int
    {
        return match ($status) {
            ShipmentStatus::Created => 0,
            ShipmentStatus::Confirmed => 1,
            ShipmentStatus::InTransit => 2,
            ShipmentStatus::ReadyForPickup => 3,
            ShipmentStatus::Delivered, ShipmentStatus::Returned, ShipmentStatus::Cancelled, ShipmentStatus::Failed => 4,
        };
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
    /**
     * Whether a carrier answer read for $expectedExternalId no longer concerns the locked row.
     */
    private static function isStale(Shipment $locked, ?string $expectedExternalId): bool
    {
        return $expectedExternalId !== null && $locked->external_id !== $expectedExternalId;
    }

    private function carrierCall(callable $call): mixed
    {
        try {
            return $call();
        } catch (ShipmentOperationFailed $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            $this->logCarrierFailure($exception);

            throw ShipmentOperationFailed::unexpected();
        }
    }

    private function logCarrierFailure(Throwable $exception): void
    {
        Log::error('coreshop-shipping: carrier call failed', [
            'exception' => $exception::class,
            'message' => mb_substr($exception->getMessage(), 0, 500),
        ]);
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

    /**
     * Refuses cash on delivery for a line that does not collect on delivery
     * (assertCollectsOnDelivery()), next to a parcel in another currency, or that, with what the
     * order's other parcels reserve (reservedCashOnDelivery()), would exceed the order total.
     *
     * $order is the row read under the order's lock (lockOrder()): two parcels created at once
     * cannot both take the remainder, and a payment recorded meanwhile is seen.
     *
     * @throws ShipmentOperationFailed
     */
    private function assertCashOnDeliveryFits(Order $order, ?OrderShipmentLine $line, ?int $codAmount, ?int $exceptShipmentId = null): void
    {
        if ($codAmount === null || $codAmount <= 0) {
            return;
        }

        $this->assertCollectsOnDelivery($order, $line, $codAmount);

        if ($this->hasCashOnDeliveryInOtherCurrency($order, $exceptShipmentId)) {
            throw ShipmentOperationFailed::cashOnDeliveryCurrencyMismatch($this->currency($order));
        }

        $remaining = $this->remainingCashOnDelivery($order, $exceptShipmentId);

        if ($codAmount > $remaining) {
            $currency = $this->currency($order);

            throw ShipmentOperationFailed::cashOnDeliveryExceedsTotal(
                self::money($this->payableCashOnDelivery($order), $currency),
                self::money($remaining, $currency),
            );
        }
    }

    /**
     * Cash on delivery the order's outbound parcels collect or may still collect, minor units of
     * the order currency (see reservingShipments()). A parcel in another currency is left out of
     * the sum: hasCashOnDeliveryInOtherCurrency() reports it, and create, retry and adopt refuse
     * cash on delivery while it exists. $exceptShipmentId leaves one shipment out.
     */
    public function reservedCashOnDelivery(Order $order, ?int $exceptShipmentId = null): int
    {
        $currency = $this->currency($order);

        return (int) $this->reservingShipments($order, $exceptShipmentId)
            ->filter(static fn (Shipment $shipment): bool => strtoupper((string) $shipment->currency) === $currency)
            ->sum('cod_amount');
    }

    /**
     * Cash on delivery, minor units, that parcels not delivered yet still carry although their
     * line no longer collects on delivery (collectsOnDelivery()): the order was paid since, its
     * payment method changed, or the order lost the line. The admin panel flags it, so the
     * customer is not charged twice. Delivered parcels are left out: they collected already.
     */
    public function uncollectableCashOnDelivery(Order $order): int
    {
        $lines = [];

        foreach ($this->lines->lines($order) as $line) {
            $lines[$line->key] = $line;
        }

        return (int) $this->reservingShipments($order, null)
            ->filter(function (Shipment $shipment) use ($order, $lines): bool {
                $line = $lines[(string) $shipment->line_key] ?? null;

                return $shipment->status !== ShipmentStatus::Delivered
                    && (!$line instanceof OrderShipmentLine || !$this->collectsOnDelivery($order, $line));
            })
            ->sum('cod_amount');
    }

    /**
     * Whether a parcel counted towards reservedCashOnDelivery() collects in a currency other
     * than the order's: its amount cannot be added up against the order total.
     */
    public function hasCashOnDeliveryInOtherCurrency(Order $order, ?int $exceptShipmentId = null): bool
    {
        $currency = $this->currency($order);

        return $this->reservingShipments($order, $exceptShipmentId)
            ->contains(static fn (Shipment $shipment): bool => strtoupper((string) $shipment->currency) !== $currency);
    }

    /**
     * The order's outbound shipments with cash on delivery that is or may still be collected:
     *
     * - any status but Cancelled and Returned. Delivered parcels collected; in-flight ones will.
     *   A returned parcel went back to the sender unpaid, so it collected nothing;
     * - a Failed one only while it points at a carrier parcel the admin has neither adopted nor
     *   ignored yet (conflictingExternalId()): that parcel may be live at the carrier with its
     *   cash on delivery.
     *
     * Filtered in PHP rather than with a JSON column query, which differs between SQLite and MySQL.
     *
     * @return Collection<int, Shipment>
     */
    private function reservingShipments(Order $order, ?int $exceptShipmentId): Collection
    {
        return Shipment::query()
            ->where('order_id', $order->getKey())
            ->where('is_return', false)
            ->where('cod_amount', '>', 0)
            ->whereNotIn('status', [ShipmentStatus::Cancelled->value, ShipmentStatus::Returned->value])
            ->when($exceptShipmentId !== null, static fn ($query) => $query->whereKeyNot($exceptShipmentId))
            ->get()
            ->filter(fn (Shipment $shipment): bool => $shipment->status !== ShipmentStatus::Failed || $this->conflictingExternalId($shipment) !== null)
            ->values();
    }

    /**
     * Refuses cash on delivery for a parcel the customer does not pay on delivery: a paid order,
     * a payment method that is not the line's on-delivery method, or a line the order no longer
     * has (null). $order must be the locked row (lockOrder()).
     *
     * @throws ShipmentOperationFailed
     */
    private function assertCollectsOnDelivery(Order $order, ?OrderShipmentLine $line, ?int $codAmount): void
    {
        if ($codAmount !== null && $codAmount > 0 && (!$line instanceof OrderShipmentLine || !$this->collectsOnDelivery($order, $line))) {
            throw ShipmentOperationFailed::cashOnDeliveryNotCollected();
        }
    }

    /**
     * Locks the order row and returns it as it is now (a soft-deleted order included), so the
     * cash-on-delivery checks read the current total and payment state, not a copy loaded
     * before the lock.
     *
     * @throws ShipmentOperationFailed when the order is gone
     */
    private function lockOrder(Order $order, string $lineKey): Order
    {
        $locked = Order::withTrashed()->whereKey($order->getKey())->lockForUpdate()->first();

        return $locked instanceof Order ? $locked : throw ShipmentOperationFailed::unknownLine($lineKey);
    }

    /**
     * An amount in minor units for the admin, European style: "1 234,50 PLN".
     */
    public static function money(int $minor, string $currency): string
    {
        return number_format($minor / 100, 2, ',', ' ').' '.$currency;
    }

    private function orderOf(Shipment $shipment): Order
    {
        $order = Order::withTrashed()->find($shipment->order_id);

        return $order instanceof Order ? $order : throw ShipmentOperationFailed::unknownLine((string) $shipment->line_key);
    }

    /**
     * The order's currency code, upper case; the shop default when the order has none.
     */
    public function currency(Order $order): string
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
