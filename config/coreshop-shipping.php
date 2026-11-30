<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Coreshop Shipping Core
|--------------------------------------------------------------------------
|
| Package defaults. A host overrides them with its own config/coreshop-shipping.php
| (php artisan vendor:publish --tag=coreshop-shipping-config). mergeConfigFrom() is
| shallow: a host file that sets 'payment_rules' replaces the whole array below, so it
| must restate both of its keys.
|
| @see \Core45\Shipping\ShippingHandlerRegistry::NO_HANDLER_KEY
|
| @var array{
|     adopted: int,
|     order_status_sync: bool,
|     admin_route_prefix: string,
|     payment_rules: array{
|         on_delivery_payment_ids: list<int>,
|         on_delivery_by_handler: array<string, int|array{door: int, point: int}>,
|     },
| }
*/

return [

    /*
    | Host adoption marker: the shipping-core contract version the shop's checkout
    | code has been adapted to. 0 means "not adopted yet". The host sets 1 in its own
    | config/coreshop-shipping.php once the adoption edits are done; shipping:doctor
    | reads it.
    */
    'adopted' => 0,

    /*
    | Default: a confirmed shipment sets the order to SHIPPED and mails the tracking link,
    | a delivered one sets DELIVERED. Each client can switch it off with the system setting
    | 'shipping.order_status_sync' ('0' or '1'), which wins over this value.
    */
    'order_status_sync' => true,

    /*
    | URL prefix of the authenticated label download routes.
    */
    'admin_route_prefix' => 'admin/coreshop-shipping',

    'payment_rules' => [

        /*
        | Payment method ids that mean "pay when the parcel is collected". Plain integers
        | on purpose: shipping-core never imports the payments enum. The defaults 2
        | (cash on delivery, courier) and 10 (pay at the locker) are an example numbering: use the
        | ids of the shop's own payment methods.
        */
        'on_delivery_payment_ids' => [2, 10],

        /*
        | Which on-delivery payment id belongs to which shipping handler key.
        |
        | A shipping row without a handler (shippings.handler IS NULL, an ordinary
        | courier method priced by zones) is keyed by '_no_handler'
        | (ShippingHandlerRegistry::NO_HANDLER_KEY). PHP arrays cannot hold a null key:
        | a literal null silently becomes '' and would match by accident. Real handler
        | keys can never start with an underscore (the registry rejects them), so this
        | key cannot collide with a carrier package.
        |
        | A key ending in '_*' is a wildcard over handler keys ('apaczka_*' matches
        | 'apaczka_21'). An exact key wins, then the longest wildcard prefix. A value is a
        | payment id, or ['door' => id, 'point' => id]. '_no_handler' matches exactly only.
        */
        'on_delivery_by_handler' => [
            '_no_handler' => 2,     // Cash on delivery (courier)
            'inpost_locker' => 10,  // Pay at the locker
            // Wildcard key, door and point ids by the handler's requiresDeliveryPoint():
            // 'apaczka_*' => ['door' => 2, 'point' => 10],
        ],

    ],

];
