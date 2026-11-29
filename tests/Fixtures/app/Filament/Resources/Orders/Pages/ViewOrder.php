<?php

declare(strict_types=1);

namespace App\Filament\Resources\Orders\Pages;

use App\Filament\Resources\Orders\OrderResource;
use Filament\Resources\Pages\ViewRecord;

/**
 * Test fixture: the Coreshop host's ViewOrder page.
 */
class ViewOrder extends ViewRecord
{
    protected static string $resource = OrderResource::class;
}
