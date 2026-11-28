<?php

declare(strict_types=1);

namespace Core45\Shipping\Exceptions;

use LogicException;

/**
 * Thrown at boot when a handler key is already registered or cannot be stored in
 * `shippings.handler`. A logic error in the shop's package set, never a runtime condition.
 */
final class InvalidShippingHandlerKey extends LogicException
{
    public static function duplicate(string $key): self
    {
        return new self("A shipping handler with the key '{$key}' is already registered.");
    }

    public static function malformed(string $key): self
    {
        return new self("'{$key}' is not a valid shipping handler key: use lowercase letters, digits and underscores, starting with a letter, at most 50 characters.");
    }
}
