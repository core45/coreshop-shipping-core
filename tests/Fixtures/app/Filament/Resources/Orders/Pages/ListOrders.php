<?php

declare(strict_types=1);

namespace App\Filament\Resources\Orders\Pages;

use App\Filament\Resources\Orders\OrderResource;
use Filament\Resources\Pages\ListRecords;

/**
 * Test fixture: the Coreshop host's ListOrders page.
 */
class ListOrders extends ListRecords
{
    protected static string $resource = OrderResource::class;
}
