<?php

declare(strict_types=1);

namespace Core45\Shipping\Listeners;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\User;
use Core45\Shipping\Enums\ShipmentStatus;
use Core45\Shipping\Events\ShipmentStatusChanged;
use Core45\Shipping\Models\Shipment;
use Core45\Shipping\Notifications\ShipmentTrackingNotification;
use Core45\Shipping\Shipments\OrderStatusSyncSetting;
use Core45\Shipping\Shipments\ShipmentService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * Order status sync: a shipment that reaches the carrier (confirmed or any later stage) moves its order to
 * SHIPPED and mails the customer the tracking number and link, once per shipment; when every
 * active outbound shipment of the order is delivered, the order becomes DELIVERED.
 *
 * Never downgrades: SHIPPED is set only from PENDING or PROCESSING, DELIVERED only from
 * PENDING, PROCESSING or SHIPPED. A delivered, cancelled, refunded or completed order is left
 * alone. Returns never touch the order. DELIVERED also waits for every shippable line of the
 * order to have a shipment: a separate locker line not shipped yet keeps the order SHIPPED.
 * Off when the system setting 'shipping.order_status_sync' (or config
 * coreshop-shipping.order_status_sync) is false.
 */
final readonly class SyncOrderStatusFromShipment
{
    /** @var list<OrderStatus> */
    private const array SHIPPABLE_FROM = [OrderStatus::PENDING, OrderStatus::PROCESSING];

    /** @var list<OrderStatus> */
    private const array DELIVERABLE_FROM = [OrderStatus::PENDING, OrderStatus::PROCESSING, OrderStatus::SHIPPED];

    public const string HISTORY_SOURCE = 'coreshop-shipping';

    public function __construct(
        private ShipmentService $shipments,
    ) {}

    public function handle(ShipmentStatusChanged $event): void
    {
        $shipment = $event->shipment;

        if ($shipment->is_return || !$event->to->isDispatched() || !OrderStatusSyncSetting::isEnabled()) {
            return;
        }

        $order = Order::query()->find($shipment->order_id);

        if (!$order instanceof Order) {
            return;
        }

        $notified = $this->notifyTracking($shipment, $order);
        $this->moveOrder($order, OrderStatus::SHIPPED, self::SHIPPABLE_FROM, $shipment, $notified);

        if ($event->to === ShipmentStatus::Delivered && $this->everyShipmentDelivered($order)) {
            $this->moveOrder($order, OrderStatus::DELIVERED, self::DELIVERABLE_FROM, $shipment, false);
        }
    }

    /**
     * Mails the tracking number once per shipment (meta['tracking_notified_at'] under a row
     * lock). Waits for a tracking number: a later status change sends it once it exists.
     */
    private function notifyTracking(Shipment $shipment, Order $order): bool
    {
        $email = $order->contact_email;

        if ((!$order->user instanceof User) && (!is_string($email) || $email === '')) {
            return false;
        }

        $claimed = DB::transaction(function () use ($shipment): bool {
            $locked = Shipment::query()->lockForUpdate()->find($shipment->getKey());

            if (!$locked instanceof Shipment || $locked->tracking_number === null || $locked->tracking_number === '') {
                return false;
            }

            $meta = $locked->meta ?? [];

            if (isset($meta['tracking_notified_at'])) {
                return false;
            }

            $meta['tracking_notified_at'] = now()->toIso8601String();
            $locked->forceFill(['meta' => $meta])->save();
            $shipment->setRawAttributes($locked->getAttributes(), true);

            return true;
        });

        if (!$claimed) {
            return false;
        }

        $notification = new ShipmentTrackingNotification($shipment)->locale($order->notificationLocale());

        if ($order->user instanceof User) {
            $order->user->notify($notification);
        } else {
            Notification::route('mail', [(string) $email => trim($order->first_name.' '.$order->family_name)])->notify($notification);
        }

        return true;
    }

    /**
     * @param  list<OrderStatus>  $allowedFrom
     */
    private function moveOrder(Order $order, OrderStatus $target, array $allowedFrom, Shipment $shipment, bool $clientNotified): void
    {
        DB::transaction(function () use ($order, $target, $allowedFrom, $shipment, $clientNotified): void {
            // Re-read under a lock: an admin cancelling the order meanwhile must win.
            $locked = Order::query()->whereKey($order->getKey())->lockForUpdate()->first();

            if (!$locked instanceof Order) {
                return;
            }

            $current = $locked->status_id;

            if ($current === $target || ($current instanceof OrderStatus && !in_array($current, $allowedFrom, true))) {
                return;
            }

            $locked->update(['status_id' => $target]);
            $order->setRawAttributes($locked->getAttributes(), true);
            $this->writeHistory($locked, $target, $shipment, $clientNotified);
        });
    }

    private function writeHistory(Order $order, OrderStatus $target, Shipment $shipment, bool $clientNotified): void
    {
        $order->history()->create([
            'event' => 'status_changed',
            'details' => $target->label().' ('.__('coreshop-shipping::shipments.history.automatic', [
                'carrier' => $shipment->shippingHandler()?->label() ?? $shipment->handler,
                'tracking' => $shipment->tracking_number ?? '-',
            ]).')',
            'user_id' => null,
            'client_notified' => $clientNotified,
            'data' => json_encode(['source' => self::HISTORY_SOURCE, 'shipment_id' => $shipment->id], JSON_THROW_ON_ERROR),
        ]);
    }

    private function everyShipmentDelivered(Order $order): bool
    {
        $shipments = Shipment::query()
            ->where('order_id', $order->getKey())
            ->where('is_return', false)
            ->whereNotNull('active_key')
            ->get(['line_key', 'status']);

        if ($shipments->isEmpty() || !$shipments->every(static fn (Shipment $shipment): bool => $shipment->status === ShipmentStatus::Delivered)) {
            return false;
        }

        $shippedLines = $shipments->pluck('line_key')->all();

        return array_all($this->shipments->shippableLines($order), fn ($line) => in_array($line->key, $shippedLines, true));
    }
}
