<?php

declare(strict_types=1);

namespace Core45\Shipping\Notifications;

use Core45\Shipping\Models\Shipment;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells the customer the parcel is on its way, with the tracking number and link (D8).
 * Queued; sent in the order's notification locale.
 */
final class ShipmentTrackingNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly Shipment $shipment,
    ) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $orderNumber = (string) $this->shipment->order?->uuid;
        $url = $this->shipment->trackingUrl();

        $mail = new MailMessage()
            ->subject(__('coreshop-shipping::shipments.mail.subject', ['order' => $orderNumber]))
            ->line(__('coreshop-shipping::shipments.mail.shipped', ['order' => $orderNumber]))
            ->line(__('coreshop-shipping::shipments.mail.carrier', ['carrier' => $this->shipment->shippingHandler()?->label() ?? $this->shipment->handler]))
            ->line(__('coreshop-shipping::shipments.mail.tracking_number', ['number' => (string) $this->shipment->tracking_number]));

        if ($url !== null && $url !== '') {
            $mail->action(__('coreshop-shipping::shipments.mail.track'), $url);
        }

        return $mail->line(__('coreshop-shipping::shipments.mail.thanks'));
    }

    /**
     * @return array{shipment_id: int, tracking_number: string|null}
     */
    public function toArray(object $notifiable): array
    {
        return [
            'shipment_id' => $this->shipment->id,
            'tracking_number' => $this->shipment->tracking_number,
        ];
    }
}
