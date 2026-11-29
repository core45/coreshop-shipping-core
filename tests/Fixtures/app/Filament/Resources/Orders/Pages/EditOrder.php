<?php

declare(strict_types=1);

namespace App\Filament\Resources\Orders\Pages;

use App\Filament\Resources\Orders\OrderResource;
use Filament\Resources\Pages\EditRecord;

/**
 * Test fixture: the Coreshop host's EditOrder page.
 */
class EditOrder extends EditRecord
{
    protected static string $resource = OrderResource::class;
}
