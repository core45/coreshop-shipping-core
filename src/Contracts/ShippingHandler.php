<?php

declare(strict_types=1);

namespace Core45\Shipping\Contracts;

use App\Models\Currency;
use Core45\Shipping\DeliveryPoint;
use Core45\Shipping\Doctor\DoctorCheck;

/**
 * A shipping method that needs code (a carrier package), bound to a `shippings` row through
 * the `shippings.handler` column. Ordinary methods priced by zones need no handler.
 *
 * Register an implementation from a service provider's boot():
 * `app(ShippingHandlerRegistry::class)->extend(new MyHandler())`.
 */
interface ShippingHandler
{
    /**
     * Livewire event a picker component must dispatch when the customer chooses a point.
     * Payload: {handler: string, code: string}. The host re-resolves the point server-side.
     */
    public const string DELIVERY_POINT_SELECTED_EVENT = 'delivery-point-selected';

    /**
     * Stable key stored in `shippings.handler`, e.g. 'inpost_locker'. Lowercase letters,
     * digits and underscores, starting with a letter, at most 50 characters.
     */
    public function key(): string;

    /**
     * Translated name for admin selects and checkout messages.
     */
    public function label(): string;

    public function requiresDeliveryPoint(): bool;

    /**
     * Livewire component name the host mounts to let the customer pick a point, or null
     * when the handler needs no picker.
     */
    public function pickerComponent(): ?string;

    /**
     * Server-side lookup of a point the customer selected. Must return null for an unknown
     * point and for a point that is not operating.
     */
    public function resolvePoint(string $code): ?DeliveryPoint;

    /**
     * Cash on delivery is offered only when this is true AND maxCashOnDeliveryAmount()
     * returns non-null. A multi-carrier broker (e.g. apaczka.pl) registers one handler key
     * per carrier, so cash-on-delivery answers stay per carrier.
     */
    public function supportsCashOnDelivery(): bool;

    /**
     * Highest order total, in minor units of $currency, that may be paid on delivery.
     *
     * Read from the handler package's config, never hardcoded. Null means cash on delivery
     * is not available in this currency (fail closed); it never means "no limit". A handler
     * without a limit returns PHP_INT_MAX.
     */
    public function maxCashOnDeliveryAmount(Currency $currency): ?int;

    /**
     * Handler-specific checks for shipping:doctor.
     *
     * @return list<DoctorCheck>
     */
    public function diagnose(): array;
}
