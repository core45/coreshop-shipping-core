<?php

declare(strict_types=1);

namespace Core45\Shipping;

use Core45\Shipping\Contracts\ShippingHandler;
use Core45\Shipping\Exceptions\InvalidShippingHandlerKey;

/**
 * The shipping handlers this shop has installed, by key.
 *
 * Bound as a singleton by ShippingCoreServiceProvider::register(). Carrier packages call
 * extend() from their provider's **boot()**, never register() (provider order is
 * alphabetical; see the provider).
 *
 * The host treats a `shippings` row whose non-null handler is not registered here as
 * unavailable: get() returns null for it.
 */
final class ShippingHandlerRegistry
{
    /**
     * The key that stands for "no handler" (shippings.handler IS NULL) in config arrays
     * keyed by handler, such as coreshop-shipping.payment_rules.on_delivery_by_handler.
     * PHP arrays cannot hold a null key. Real keys never start with an underscore.
     */
    public const string NO_HANDLER_KEY = '_no_handler';

    /**
     * Contract version a host declares through config('coreshop-shipping.adopted').
     * shipping:doctor requires the host marker to be at least this value.
     */
    public const int CONTRACT_VERSION = 1;

    /** Matches the shippings.handler column, string(50). */
    private const string KEY_PATTERN = '/^[a-z][a-z0-9_]{0,49}\z/';

    /** @var array<string, ShippingHandler> */
    private array $handlers = [];

    /**
     * @throws InvalidShippingHandlerKey when the key is already registered or malformed
     */
    public function extend(ShippingHandler $handler): void
    {
        $key = $handler->key();

        if (preg_match(self::KEY_PATTERN, $key) !== 1) {
            throw InvalidShippingHandlerKey::malformed($key);
        }

        if (isset($this->handlers[$key])) {
            throw InvalidShippingHandlerKey::duplicate($key);
        }

        $this->handlers[$key] = $handler;
    }

    /**
     * The handler for a `shippings.handler` value; null for a null (ordinary method) or
     * unknown key.
     */
    public function get(?string $key): ?ShippingHandler
    {
        if ($key === null) {
            return null;
        }

        return $this->handlers[$key] ?? null;
    }

    public function has(?string $key): bool
    {
        return $this->get($key) instanceof ShippingHandler;
    }

    /**
     * @return array<string, ShippingHandler> keyed by handler key, in registration order
     */
    public function all(): array
    {
        return $this->handlers;
    }
}
