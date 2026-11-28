<?php

declare(strict_types=1);

use Core45\Shipping\Http\Controllers\ShipmentLabelController;
use Illuminate\Support\Facades\Route;

/*
| Label downloads for the admin panel. Authenticated (web guard) and policy-checked per
| shipment in the controller; responses carry Cache-Control: no-store.
*/
Route::middleware(['web', 'auth'])
    ->prefix(trim((string) config('coreshop-shipping.admin_route_prefix', 'admin/coreshop-shipping'), '/'))
    ->name('coreshop-shipping.')
    ->group(function (): void {
        Route::get('shipments/{shipment}/label', [ShipmentLabelController::class, 'show'])
            ->whereNumber('shipment')
            ->name('shipments.label');

        Route::get('labels', [ShipmentLabelController::class, 'bulk'])
            ->name('labels.bulk');
    });
