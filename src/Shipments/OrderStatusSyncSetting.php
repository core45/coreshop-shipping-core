<?php

declare(strict_types=1);

namespace Core45\Shipping\Shipments;

/**
 * The D8 switch: whether shipment status changes move the order status and mail the tracking
 * link. Per client, so it is a system setting with a config fallback (the
 * GeoSuggestionSettings pattern).
 *
 * system-settings-db loads every system_settings row into config('system-settings') keyed by
 * its literal key. This key contains a dot, so it must be read from that array directly:
 * config('system-settings.shipping.order_status_sync') would look for a nested 'shipping'
 * array and always return the default.
 */
final class OrderStatusSyncSetting
{
    public const string KEY = 'shipping.order_status_sync';

    public static function isEnabled(): bool
    {
        $settings = config('system-settings');
        $raw = is_array($settings) ? ($settings[self::KEY] ?? null) : null;

        if ($raw === null || $raw === '') {
            $raw = config('coreshop-shipping.order_status_sync', true);
        }

        return filter_var($raw, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? true;
    }
}
