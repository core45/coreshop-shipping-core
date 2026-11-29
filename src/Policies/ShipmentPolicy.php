<?php

declare(strict_types=1);

namespace Core45\Shipping\Policies;

use App\Models\Order;
use Core45\Shipping\Models\Shipment;
use Illuminate\Foundation\Auth\User as AuthUser;

/**
 * Shipments are part of their order, so every ability delegates to the host's Order policy
 * (in this shop: ViewAny:Order, View:Order, Update:Order) instead of naming permissions, which
 * may differ between sibling shops. Shipments are never deleted, only cancelled.
 */
final class ShipmentPolicy
{
    public function viewAny(AuthUser $user): bool
    {
        return $user->can('viewAny', Order::class);
    }

    public function view(AuthUser $user, Shipment $shipment): bool
    {
        return $this->orderAllows($user, 'view', $shipment);
    }

    /**
     * Creating a shipment changes the order, so it needs the order's update ability.
     */
    public function create(AuthUser $user, ?Order $order = null): bool
    {
        return $order instanceof Order && $user->can('update', $order);
    }

    /**
     * Refresh status, cancel, create return and retry.
     */
    public function update(AuthUser $user, Shipment $shipment): bool
    {
        return $this->orderAllows($user, 'update', $shipment);
    }

    /**
     * A label carries the customer's name, address and phone and is a fulfilment act, so it
     * needs the order's update ability, not just view.
     */
    public function downloadLabel(AuthUser $user, Shipment $shipment): bool
    {
        return $this->orderAllows($user, 'update', $shipment);
    }

    public function delete(AuthUser $user, Shipment $shipment): bool
    {
        return false;
    }

    public function deleteAny(AuthUser $user): bool
    {
        return false;
    }

    public function restore(AuthUser $user, Shipment $shipment): bool
    {
        return false;
    }

    public function forceDelete(AuthUser $user, Shipment $shipment): bool
    {
        return false;
    }

    private function orderAllows(AuthUser $user, string $ability, Shipment $shipment): bool
    {
        // A relation manager row already has its order loaded; a trashed order is not, so it is looked up.
        $order = $shipment->relationLoaded('order') && $shipment->order instanceof Order
            ? $shipment->order
            : Order::withTrashed()->find($shipment->order_id);

        return $order instanceof Order && $user->can($ability, $order);
    }
}
