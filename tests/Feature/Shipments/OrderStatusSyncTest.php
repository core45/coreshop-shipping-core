<?php

declare(strict_types=1);

use App\Enums\OrderStatus;
use App\Models\History;
use Core45\Shipping\Enums\ShipmentStatus;
use Core45\Shipping\Models\Shipment;
use Core45\Shipping\Notifications\ShipmentTrackingNotification;
use Core45\Shipping\Shipments\Data\TrackingEvent;
use Core45\Shipping\Shipments\Data\TrackingResult;
use Core45\Shipping\Shipments\ShipmentService;
use Core45\Shipping\Tests\Support\ShipmentTesting;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;

beforeEach(function (): void {
    Notification::fake();
    ShipmentTesting::registerFakeCarrier();
    $this->service = app(ShipmentService::class);
});

function shipmentReaches(Shipment $shipment, ShipmentStatus $status, string $time = '2026-11-28 10:00:00', ?string $tracking = '600000000000000000000042'): void
{
    app(ShipmentService::class)->applyTracking($shipment, new TrackingResult(
        [new TrackingEvent($status->value, Carbon::parse($time, 'UTC'), $status)],
        trackingNumber: $tracking,
    ));
}

it('sets a confirmed order to SHIPPED, writes the history entry and mails the tracking link once', function (): void {
    $order = ShipmentTesting::lockerOrder();
    $shipment = Shipment::factory()->for($order)->create();

    shipmentReaches($shipment, ShipmentStatus::Confirmed);
    shipmentReaches($shipment, ShipmentStatus::InTransit, '2026-11-28 11:00:00');

    $order->refresh();
    $history = History::query()->where('historyable_id', $order->id)->where('event', 'status_changed')->sole();

    expect($order->status_id)->toBe(OrderStatus::SHIPPED)
        ->and($history->details)->toContain(OrderStatus::SHIPPED->label())->toContain('600000000000000000000042')
        ->and($history->user_id)->toBeNull()
        ->and((bool) $history->client_notified)->toBeTrue();

    Notification::assertSentTimes(ShipmentTrackingNotification::class, 1);
    Notification::assertSentTo(new AnonymousNotifiable, ShipmentTrackingNotification::class, function (ShipmentTrackingNotification $notification, array $channels, AnonymousNotifiable $notifiable): bool {
        $mail = $notification->toMail($notifiable);

        return array_key_exists('customer@example.com', $notifiable->routes['mail'])
            && $mail->actionUrl === 'https://tracking.example/600000000000000000000042'
            && str_contains(implode(' ', $mail->introLines), '600000000000000000000042');
    });
});

it('sets DELIVERED only when every outbound shipment of the order is delivered', function (): void {
    $order = ShipmentTesting::lockerOrder(separateLocker: true);
    $bulk = Shipment::factory()->for($order)->create(['line_key' => 'bulk']);
    $separate = Shipment::factory()->for($order)->create(['line_key' => ShipmentTesting::CART_KEY]);

    shipmentReaches($bulk, ShipmentStatus::Delivered);
    expect($order->fresh()->status_id)->toBe(OrderStatus::SHIPPED);

    shipmentReaches($separate, ShipmentStatus::Delivered, tracking: '600000000000000000000043');
    expect($order->fresh()->status_id)->toBe(OrderStatus::DELIVERED);
    Notification::assertSentTimes(ShipmentTrackingNotification::class, 2);
});

it('does nothing when the system setting switches the sync off', function (): void {
    config(['system-settings' => ['shipping.order_status_sync' => '0']]);
    $order = ShipmentTesting::lockerOrder();

    shipmentReaches(Shipment::factory()->for($order)->create(), ShipmentStatus::Delivered);

    expect($order->fresh()->status_id)->toBe(OrderStatus::PROCESSING);
    Notification::assertNothingSent();
});

it('falls back to the package config when no system setting exists', function (): void {
    config(['system-settings' => [], 'coreshop-shipping.order_status_sync' => false]);
    $order = ShipmentTesting::lockerOrder();

    shipmentReaches(Shipment::factory()->for($order)->create(), ShipmentStatus::Confirmed);

    expect($order->fresh()->status_id)->toBe(OrderStatus::PROCESSING);
});

it('lets the system setting switch the sync on over a disabled config', function (): void {
    config(['system-settings' => ['shipping.order_status_sync' => '1'], 'coreshop-shipping.order_status_sync' => false]);
    $order = ShipmentTesting::lockerOrder();

    shipmentReaches(Shipment::factory()->for($order)->create(), ShipmentStatus::Confirmed);

    expect($order->fresh()->status_id)->toBe(OrderStatus::SHIPPED);
});

it('never downgrades an order that is further along or closed', function (OrderStatus $current, ShipmentStatus $reached): void {
    $order = ShipmentTesting::lockerOrder(attributes: ['status_id' => $current]);

    shipmentReaches(Shipment::factory()->for($order)->create(), $reached);

    expect($order->fresh()->status_id)->toBe($current)
        ->and(History::query()->where('historyable_id', $order->id)->where('event', 'status_changed')->exists())->toBeFalse();
})->with([
    'delivered stays delivered on confirm' => [OrderStatus::DELIVERED, ShipmentStatus::Confirmed],
    'cancelled is untouched' => [OrderStatus::CANCELLED, ShipmentStatus::Delivered],
    'refunded is untouched' => [OrderStatus::REFUNDED, ShipmentStatus::Delivered],
    'completed is untouched' => [OrderStatus::COMPLETED, ShipmentStatus::Delivered],
]);

it('moves a SHIPPED order on to DELIVERED', function (): void {
    $order = ShipmentTesting::lockerOrder(attributes: ['status_id' => OrderStatus::SHIPPED]);

    shipmentReaches(Shipment::factory()->for($order)->confirmed()->create(), ShipmentStatus::Delivered);

    expect($order->fresh()->status_id)->toBe(OrderStatus::DELIVERED);
});

it('ignores return shipments', function (): void {
    $order = ShipmentTesting::lockerOrder();

    shipmentReaches(Shipment::factory()->for($order)->asReturn()->create(), ShipmentStatus::Delivered);

    expect($order->fresh()->status_id)->toBe(OrderStatus::PROCESSING);
    Notification::assertNothingSent();
});

it('waits for a tracking number before mailing', function (): void {
    $order = ShipmentTesting::lockerOrder();
    $shipment = Shipment::factory()->for($order)->create();

    shipmentReaches($shipment, ShipmentStatus::Confirmed, tracking: null);
    Notification::assertNothingSent();

    shipmentReaches($shipment, ShipmentStatus::InTransit, '2026-11-28 11:00:00', '600000000000000000000099');
    Notification::assertSentTimes(ShipmentTrackingNotification::class, 1);
    expect($order->fresh()->status_id)->toBe(OrderStatus::SHIPPED);
});
