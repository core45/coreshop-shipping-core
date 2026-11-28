<?php

declare(strict_types=1);

namespace Core45\Shipping\Filament\Actions;

use App\Models\Order;
use Core45\Shipping\Contracts\Capabilities\ProvidesBulkLabels;
use Core45\Shipping\Exceptions\ShipmentOperationFailed;
use Core45\Shipping\Models\Shipment;
use Core45\Shipping\Shipments\ShipmentService;
use Core45\Shipping\ShippingHandlerRegistry;
use Filament\Actions\BulkAction;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Collection;

/**
 * Bulk "Print labels" for the orders table: one file with the labels of the selected orders'
 * shipments, through the authenticated label route (Cache-Control: no-store). Shown only when
 * a registered handler prints labels in bulk.
 *
 * The host adds it to the orders table's bulk actions: PrintShipmentLabelsBulkAction::make().
 */
final class PrintShipmentLabelsBulkAction
{
    public static function make(string $name = 'printShipmentLabels'): BulkAction
    {
        return BulkAction::make($name)
            ->label(__('coreshop-shipping::shipments.actions.print_labels'))
            ->icon(Heroicon::OutlinedPrinter)
            ->visible(fn (): bool => self::anyHandlerPrintsInBulk())
            ->authorize(fn (): bool => auth()->user()?->can('viewAny', Shipment::class) ?? false)
            ->deselectRecordsAfterCompletion()
            ->action(function (Collection $records, BulkAction $action): void {
                $service = app(ShipmentService::class);
                $user = auth()->user();

                /** @var list<int> $orderIds */
                $orderIds = array_values(array_map(intval(...), $records->filter(fn (mixed $record): bool => $record instanceof Order)->modelKeys()));

                $shipments = array_values(array_filter(
                    $service->printableShipments($orderIds),
                    static fn (Shipment $shipment): bool => $user?->can('downloadLabel', $shipment) ?? false,
                ));

                try {
                    $service->bulkLabelHandler($shipments);
                } catch (ShipmentOperationFailed $exception) {
                    Notification::make()
                        ->title(__('coreshop-shipping::shipments.actions.print_labels'))
                        ->body($exception->getMessage())
                        ->warning()
                        ->send();

                    return;
                }

                $action->redirect(route('coreshop-shipping.labels.bulk', [
                    'shipments' => array_map(static fn (Shipment $shipment): int => $shipment->id, $shipments),
                ]));
            });
    }

    private static function anyHandlerPrintsInBulk(): bool
    {
        foreach (app(ShippingHandlerRegistry::class)->all() as $handler) {
            if ($handler instanceof ProvidesBulkLabels) {
                return true;
            }
        }

        return false;
    }
}
