<?php

declare(strict_types=1);

namespace Core45\Shipping\Tests\Support;

use App\Models\Order;
use Core45\Shipping\Filament\Actions\PrintShipmentLabelsBulkAction;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Livewire\Component;

/**
 * A minimal orders table carrying the package's bulk Print labels action, so the action is
 * tested without depending on where the host registers it.
 */
final class OrdersWithLabelsTable extends Component implements HasActions, HasSchemas, HasTable
{
    use InteractsWithActions;
    use InteractsWithSchemas;
    use InteractsWithTable;

    public function table(Table $table): Table
    {
        return $table
            ->query(Order::query())
            ->columns([TextColumn::make('uuid')])
            ->toolbarActions([PrintShipmentLabelsBulkAction::make()]);
    }

    public function render(): string
    {
        return '<div>{{ $this->table }}</div>';
    }
}
