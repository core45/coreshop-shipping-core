<?php

declare(strict_types=1);

namespace Core45\Shipping\Tests\Support;

use App\Enums\OrderStatus;
use App\Models\Country;
use App\Models\Currency;
use App\Models\Order;
use App\Models\Shipping;
use App\Models\User;
use Core45\Shipping\ShippingHandlerRegistry;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/**
 * Fixtures for the shipment lifecycle tests (tests/Feature/Shipments).
 */
final class ShipmentTesting
{
    public const string CART_KEY = 'aaaabbbbccccddddeeeeffff00001111';

    /** @var list<string> */
    public const array ORDER_MANAGER_PERMISSIONS = ['ViewAny:Order', 'View:Order', 'Update:Order'];

    /**
     * A fresh registry holding only the fake carrier (the host's interim handlers are dropped).
     */
    public static function registerFakeCarrier(string $key = 'fake_shipments'): FakeShipmentHandler
    {
        app()->forgetInstance(ShippingHandlerRegistry::class);
        app()->singleton(ShippingHandlerRegistry::class);

        $handler = new FakeShipmentHandler($key);
        app(ShippingHandlerRegistry::class)->extend($handler);

        return $handler;
    }

    /**
     * An order whose bulk line ships with $handler to locker WAW01M. With $separateLocker, one
     * product also travels separately to the same locker (line key CART_KEY).
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function lockerOrder(string $handler = 'fake_shipments', array $attributes = [], bool $separateLocker = false): Order
    {
        $shipping = Shipping::factory()->create(['handler' => $handler]);
        $data = [
            'delivery_point' => [
                'handler' => $handler,
                'code' => 'WAW01M',
                'label' => 'WAW01M',
                'addressLines' => ['Marszałkowska 1'],
                'city' => 'Warszawa',
                'postcode' => '00-001',
                'country' => 'PL',
            ],
        ];

        if ($separateLocker) {
            $data['delivery_points'] = [self::CART_KEY => ['name' => 'WAW01M', 'address' => 'Marszałkowska 1, 00-001 Warszawa']];
        }

        return Order::factory()->create(array_merge([
            'shipping_id' => $shipping->id,
            'country_id' => Country::factory()->create()->id,
            'status_id' => OrderStatus::PROCESSING,
            'paid' => true,
            'currency_code' => 'PLN',
            // A fixed total (500,00): cash on delivery is capped at the order total.
            'total' => 50000,
            'contact_email' => 'customer@example.com',
            'data' => $data,
        ], $attributes));
    }

    public static function plnCurrency(): Currency
    {
        return Currency::query()->firstOrCreate(['code' => 'PLN'], [
            'symbol' => 'zł',
            'main_currency' => true,
            'active' => true,
            'exchange_rate' => 1.0,
            'iso4217_code' => 985,
        ]);
    }

    /**
     * A verified staff user holding exactly $permissions (super_admin is not a bypass here).
     *
     * @param  list<string>  $permissions
     */
    public static function staff(array $permissions = self::ORDER_MANAGER_PERMISSIONS): User
    {
        $role = Role::findOrCreate('shipments_test_'.md5(implode(',', $permissions)));

        foreach ($permissions as $permission) {
            Permission::findOrCreate($permission, 'web');
        }

        $role->syncPermissions($permissions);

        $user = User::factory()->create(['email_verified_at' => now()]);
        $user->assignRole($role);

        return $user;
    }
}
