<?php

declare(strict_types=1);

namespace Core45\Shipping\Filament\RelationManagers;

use App\Models\Order;
use Carbon\CarbonImmutable;
use Core45\Shipping\Contracts\Capabilities\AdoptsExistingShipments;
use Core45\Shipping\Contracts\Capabilities\CancelsShipments;
use Core45\Shipping\Contracts\Capabilities\CreatesReturns;
use Core45\Shipping\Contracts\Capabilities\CreatesShipments;
use Core45\Shipping\Contracts\Capabilities\ProvidesLabels;
use Core45\Shipping\Contracts\Capabilities\ReconcilesReturns;
use Core45\Shipping\Contracts\Capabilities\TracksShipments;
use Core45\Shipping\Contracts\ShippingHandler;
use Core45\Shipping\Enums\ShipmentStatus;
use Core45\Shipping\Exceptions\ShipmentOperationFailed;
use Core45\Shipping\Models\Shipment;
use Core45\Shipping\Shipments\Data\OrderShipmentLine;
use Core45\Shipping\Shipments\Data\ShipmentCreationOptions;
use Core45\Shipping\Shipments\Data\ShipmentOptions;
use Core45\Shipping\Shipments\ShipmentService;
use Core45\Shipping\ShippingHandlerRegistry;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use LogicException;
use Throwable;

/**
 * Shipments of an order, on the order's edit and view pages. Every action calls the
 * capability interfaces through ShipmentService and is shown only when the shipment's (or the
 * order line's) handler implements that capability; carrier code never lives here.
 *
 * The host lists it in OrderResource::getRelations(). On a read-only (view) page only Download
 * label is offered.
 */
final class ShipmentsRelationManager extends RelationManager
{
    protected static string $relationship = 'shipments';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('coreshop-shipping::shipments.title');
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('tracking_number')
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('order'))
            ->defaultSort('created_at', 'desc')
            ->description(fn (): ?string => $this->cashOnDeliveryWarnings())
            ->columns([
                // The note (a return that expired unused, a mail still pending) is neutral
                // information, shown in grey under the status; the Error column is for failures.
                TextColumn::make('status')
                    ->label(__('coreshop-shipping::shipments.columns.status'))
                    ->badge()
                    ->description(fn (Shipment $record): ?string => $record->note)
                    ->wrap(),
                TextColumn::make('tracking_number')
                    ->label(__('coreshop-shipping::shipments.columns.tracking_number'))
                    ->placeholder('-')
                    ->searchable()
                    ->copyable()
                    ->url(fn (Shipment $record): ?string => $record->trackingUrl(), shouldOpenInNewTab: true),
                TextColumn::make('handler')
                    ->label(__('coreshop-shipping::shipments.columns.handler'))
                    ->formatStateUsing(fn (string $state): string => app(ShippingHandlerRegistry::class)->get($state)?->label() ?? $state),
                TextColumn::make('line_key')
                    ->label(__('coreshop-shipping::shipments.columns.line'))
                    ->formatStateUsing(fn (?string $state): string => self::lineLabel($state)),
                TextColumn::make('target_point_code')
                    ->label(__('coreshop-shipping::shipments.columns.target_point'))
                    ->placeholder('-')
                    ->searchable(),
                TextColumn::make('cod_amount')
                    ->label(__('coreshop-shipping::shipments.columns.cod_amount'))
                    ->state(fn (Shipment $record): ?string => $this->cashOnDeliveryState($record))
                    ->placeholder('-')
                    ->color(fn (Shipment $record): ?string => $this->collectsNothingWarning($record) !== null ? 'warning' : null)
                    ->description(fn (Shipment $record): ?string => $this->collectsNothingWarning($record)),
                IconColumn::make('is_return')
                    ->label(__('coreshop-shipping::shipments.columns.is_return'))
                    ->boolean(),
                TextColumn::make('return_code')
                    ->label(__('coreshop-shipping::shipments.columns.return_code'))
                    ->state(fn (Shipment $record): ?string => self::returnCode($record))
                    ->placeholder('-')
                    ->copyable(),
                TextColumn::make('return_expires_at')
                    ->label(__('coreshop-shipping::shipments.columns.return_expires_at'))
                    ->state(fn (Shipment $record): ?CarbonImmutable => self::returnExpiresAt($record))
                    ->placeholder('-')
                    ->dateTime(),
                TextColumn::make('carrier_status')
                    ->label(__('coreshop-shipping::shipments.columns.carrier_status'))
                    ->placeholder('-')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('error')
                    ->label(__('coreshop-shipping::shipments.columns.error'))
                    ->color('danger')
                    ->placeholder('-')
                    ->wrap()
                    ->limit(200),
                // Toggled off by default to keep the table within ten columns; the table still sorts by it.
                TextColumn::make('created_at')
                    ->label(__('coreshop-shipping::shipments.columns.created_at'))
                    ->dateTime()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->headerActions([
                $this->createShipmentAction(),
            ])
            ->recordActions([
                $this->downloadLabelAction(),
                $this->refreshStatusAction(),
                $this->retryAction(),
                $this->adoptExistingReturnAction(),
                $this->adoptExistingAction(),
                $this->ignoreExistingAction(),
                $this->cancelAction(),
                $this->createReturnAction(),
            ]);
    }

    public static function lineLabel(?string $lineKey): string
    {
        if ($lineKey === null || $lineKey === OrderShipmentLine::BULK) {
            return __('coreshop-shipping::shipments.line.bulk');
        }

        return __('coreshop-shipping::shipments.line.separate', ['key' => substr($lineKey, 0, 8)]);
    }

    private function createShipmentAction(): Action
    {
        return Action::make('createShipment')
            ->label(__('coreshop-shipping::shipments.actions.create'))
            ->icon(Heroicon::OutlinedTruck)
            ->visible(fn (): bool => !$this->isReadOnly() && $this->shipments()->creatableLines($this->order()) !== [])
            ->authorize(fn (): bool => auth()->user()?->can('create', [Shipment::class, $this->order()]) ?? false)
            ->schema(fn (): array => $this->createShipmentSchema())
            ->action(function (array $data): void {
                $lineKey = (string) ($data['line_key'] ?? '');

                try {
                    $shipment = $this->shipments()->create($this->order(), $lineKey, new ShipmentOptions(
                        parcelTemplate: self::optionalString($data['parcel_template'] ?? null),
                        sendingMethod: self::optionalString($data['sending_method'] ?? null),
                        codAmount: self::toMinorUnits($data['cod_amount'] ?? null),
                        insuranceAmount: self::toMinorUnits($data['insurance_amount'] ?? null),
                    ));
                } catch (ShipmentOperationFailed $exception) {
                    $this->notifyFailure($exception->getMessage());

                    return;
                }

                if ($shipment->status === ShipmentStatus::Failed) {
                    Notification::make()
                        ->title(__('coreshop-shipping::shipments.notifications.create_failed'))
                        ->body($shipment->error)
                        ->danger()
                        ->persistent()
                        ->send();

                    return;
                }

                Notification::make()->title(__('coreshop-shipping::shipments.notifications.created'))->success()->send();
            });
    }

    /**
     * @return list<Component|Select|TextInput>
     */
    private function createShipmentSchema(): array
    {
        $order = $this->order();
        $lines = $this->shipments()->creatableLines($order);
        $lineOptions = [];

        foreach ($lines as $line) {
            $lineOptions[$line->key] = self::lineLabel($line->key).($line->targetPointCode !== null ? ' · '.$line->targetPointCode : '');
        }

        $firstLine = array_key_first($lineOptions);

        return [
            Select::make('line_key')
                ->label(__('coreshop-shipping::shipments.fields.line'))
                ->options($lineOptions)
                ->default($firstLine)
                ->required()
                ->in(array_keys($lineOptions))
                ->live()
                ->afterStateUpdated(fn (Set $set, ?string $state) => $this->fillLineDefaults($set, $state)),
            Select::make('parcel_template')
                ->label(__('coreshop-shipping::shipments.fields.parcel_template'))
                ->options(fn (Get $get): array => $this->creationOptions($get('line_key'))->parcelTemplates ?? [])
                ->default(fn (): ?string => $this->creationOptions($firstLine)?->defaultParcelTemplate)
                ->visible(fn (Get $get): bool => ($this->creationOptions($get('line_key'))->parcelTemplates ?? []) !== []),
            Select::make('sending_method')
                ->label(__('coreshop-shipping::shipments.fields.sending_method'))
                ->options(fn (Get $get): array => $this->creationOptions($get('line_key'))->sendingMethods ?? [])
                ->default(fn (): ?string => $this->creationOptions($firstLine)?->defaultSendingMethod)
                ->visible(fn (Get $get): bool => ($this->creationOptions($get('line_key'))->sendingMethods ?? []) !== []),
            TextInput::make('cod_amount')
                ->label(__('coreshop-shipping::shipments.fields.cod_amount'))
                ->numeric()
                ->minValue(0)
                ->step(0.01)
                ->suffix(fn (): string => (string) ($order->currency_code ?? config('money.defaultCurrency')))
                ->helperText(fn (Get $get): string => $this->cashOnDeliveryHelp($get('line_key')))
                ->default(fn (): ?string => $this->suggestedCashOnDelivery($firstLine))
                ->visible(fn (Get $get): bool => $this->lineHandler($get('line_key'))?->supportsCashOnDelivery() ?? false),
            TextInput::make('insurance_amount')
                ->label(__('coreshop-shipping::shipments.fields.insurance_amount'))
                ->numeric()
                ->minValue(0)
                ->step(0.01)
                ->suffix(fn (): string => (string) ($order->currency_code ?? config('money.defaultCurrency')))
                ->default(fn (): ?string => self::toMajorUnits($this->creationOptions($firstLine)?->defaultInsuranceAmount))
                ->visible(fn (Get $get): bool => $this->creationOptions($get('line_key'))->supportsInsurance ?? false),
        ];
    }

    private function fillLineDefaults(Set $set, ?string $lineKey): void
    {
        $options = $this->creationOptions($lineKey);

        $set('parcel_template', $options?->defaultParcelTemplate);
        $set('sending_method', $options?->defaultSendingMethod);
        $set('cod_amount', $this->suggestedCashOnDelivery($lineKey));
        $set('insurance_amount', self::toMajorUnits($options?->defaultInsuranceAmount));
    }

    private function downloadLabelAction(): Action
    {
        return Action::make('downloadLabel')
            ->label(__('coreshop-shipping::shipments.actions.download_label'))
            ->icon(Heroicon::OutlinedPrinter)
            ->url(fn (Shipment $record): string => route('coreshop-shipping.shipments.label', $record), shouldOpenInNewTab: true)
            ->visible(function (Shipment $record): bool {
                $handler = $record->shippingHandler();

                return $handler instanceof ProvidesLabels && $handler->hasLabel($record);
            })
            ->authorize(fn (Shipment $record): bool => auth()->user()?->can('downloadLabel', $record) ?? false);
    }

    private function refreshStatusAction(): Action
    {
        return Action::make('refreshStatus')
            ->label(__('coreshop-shipping::shipments.actions.refresh'))
            ->icon(Heroicon::OutlinedArrowPath)
            ->visible(fn (Shipment $record): bool => !$this->isReadOnly()
                && $record->shippingHandler() instanceof TracksShipments
                && $record->external_id !== null
                && !$record->status->isFinal())
            ->authorize(fn (Shipment $record): bool => auth()->user()?->can('update', $record) ?? false)
            ->action(fn (Shipment $record) => $this->runShipmentOperation(
                fn () => $this->shipments()->refresh($record),
                __('coreshop-shipping::shipments.notifications.refreshed'),
            ));
    }

    private function retryAction(): Action
    {
        return Action::make('retryShipment')
            ->label(__('coreshop-shipping::shipments.actions.retry'))
            ->icon(Heroicon::OutlinedArrowPathRoundedSquare)
            ->color('warning')
            ->visible(fn (Shipment $record): bool => !$this->isReadOnly()
                && $this->shipments()->isRetryable($record)
                && ($record->is_return ? $record->shippingHandler() instanceof CreatesReturns : $record->shippingHandler() instanceof CreatesShipments))
            ->authorize(fn (Shipment $record): bool => auth()->user()?->can('update', $record) ?? false)
            // A return may already exist at the carrier after a lost answer, and a carrier
            // without a lookup by reference cannot tell: the admin checks its panel first.
            ->requiresConfirmation(fn (Shipment $record): bool => $record->is_return)
            ->modalDescription(fn (Shipment $record): ?string => $record->is_return ? $this->retryReturnDescription($record) : null)
            ->schema(fn (Shipment $record): array => $record->is_return ? [
                Checkbox::make('checked_no_existing_return')
                    ->label(__('coreshop-shipping::shipments.fields.checked_no_existing_return', ['carrier' => self::returnsPanelName($record)]))
                    ->accepted(),
            ] : [])
            ->action(function (Shipment $record, array $data): void {
                if ($record->is_return && ($data['checked_no_existing_return'] ?? false) !== true) {
                    $this->notifyFailure(__('coreshop-shipping::shipments.errors.reconcile_unconfirmed'));

                    return;
                }

                try {
                    $shipment = $this->shipments()->retry($record);
                } catch (ShipmentOperationFailed $exception) {
                    $this->notifyFailure($exception->getMessage());

                    return;
                }

                if ($shipment->status === ShipmentStatus::Failed) {
                    Notification::make()
                        ->title(__('coreshop-shipping::shipments.notifications.create_failed'))
                        ->body($shipment->error)
                        ->danger()
                        ->persistent()
                        ->send();

                    return;
                }

                Notification::make()->title(__($shipment->is_return ? 'coreshop-shipping::shipments.notifications.return_created' : 'coreshop-shipping::shipments.notifications.created'))->success()->send();
            });
    }

    /**
     * A return of unknown outcome that the admin found in the carrier panel: its id is entered
     * and read from the carrier (ReconcilesReturns), instead of registering a second one.
     */
    private function adoptExistingReturnAction(): Action
    {
        return Action::make('adoptExistingReturn')
            ->label(__('coreshop-shipping::shipments.actions.adopt_existing_return'))
            ->icon(Heroicon::OutlinedLink)
            ->color('gray')
            ->modalDescription(fn (Shipment $record): string => __('coreshop-shipping::shipments.actions.adopt_existing_return_description', [
                'carrier' => self::returnsPanelName($record),
                'hint' => $this->reconciliationHint($record),
            ]))
            ->schema(fn (Shipment $record): array => [
                TextInput::make('existing_return_id')
                    ->label(__('coreshop-shipping::shipments.fields.existing_return_id', ['carrier' => self::returnsPanelName($record)]))
                    ->required()
                    ->maxLength(100)
                    ->regex('/^[A-Za-z0-9-]+$/'),
            ])
            ->visible(fn (Shipment $record): bool => !$this->isReadOnly() && $this->shipments()->canAdoptExistingReturn($record))
            ->authorize(fn (Shipment $record): bool => auth()->user()?->can('update', $record) ?? false)
            ->action(function (Shipment $record, array $data): void {
                $externalId = trim((string) ($data['existing_return_id'] ?? ''));

                $this->runShipmentOperation(
                    fn () => $this->shipments()->adoptExistingReturn($record, $externalId),
                    __('coreshop-shipping::shipments.notifications.return_adopted', ['id' => $externalId]),
                );
            });
    }

    private function retryReturnDescription(Shipment $return): string
    {
        $parameters = [
            'warning' => ShipmentOperationFailed::returnOutcomeUnknown()->getMessage(),
            'carrier' => self::returnsPanelName($return),
        ];

        if (!$return->shippingHandler() instanceof ReconcilesReturns) {
            return __('coreshop-shipping::shipments.actions.retry_return_description_generic', $parameters);
        }

        return __('coreshop-shipping::shipments.actions.retry_return_description', [...$parameters, 'hint' => $this->reconciliationHint($return)]);
    }

    private function reconciliationHint(Shipment $return): string
    {
        $handler = $return->shippingHandler();

        return $handler instanceof ReconcilesReturns ? $handler->returnReconciliationHint($return) : '';
    }

    /**
     * The panel the admin checks for an existing return: the carrier's returns panel when it
     * names one (ReconcilesReturns), else the carrier's name.
     */
    private static function returnsPanelName(Shipment $shipment): string
    {
        $handler = $shipment->shippingHandler();

        return $handler instanceof ReconcilesReturns ? $handler->returnsPanelName() : self::carrierName($shipment);
    }

    /**
     * A Failed row whose carrier refused a shipment it already had for the reference
     * (ShipmentService::conflictingExternalId()): make that shipment the row's parcel.
     */
    private function adoptExistingAction(): Action
    {
        return Action::make('adoptExistingShipment')
            ->label(fn (Shipment $record): string => __('coreshop-shipping::shipments.actions.adopt_existing', ['carrier' => self::carrierName($record), 'id' => (string) $this->shipments()->conflictingExternalId($record)]))
            ->icon(Heroicon::OutlinedLink)
            ->color('warning')
            ->requiresConfirmation()
            ->modalDescription(fn (Shipment $record): string => __('coreshop-shipping::shipments.actions.adopt_existing_description', ['carrier' => self::carrierName($record), 'id' => (string) $this->shipments()->conflictingExternalId($record)]))
            ->visible(fn (Shipment $record): bool => !$this->isReadOnly()
                && $record->shippingHandler() instanceof AdoptsExistingShipments
                && $this->shipments()->conflictingExternalId($record) !== null)
            ->authorize(fn (Shipment $record): bool => auth()->user()?->can('update', $record) ?? false)
            ->action(function (Shipment $record): void {
                $externalId = (string) $this->shipments()->conflictingExternalId($record);

                $this->runShipmentOperation(
                    fn () => $this->shipments()->adoptExisting($record),
                    __('coreshop-shipping::shipments.notifications.adopted', ['id' => $externalId]),
                );
            });
    }

    /**
     * The same row: the found shipment is not its parcel, so the reference lookup must skip it.
     */
    private function ignoreExistingAction(): Action
    {
        return Action::make('ignoreExistingShipment')
            ->label(fn (Shipment $record): string => __('coreshop-shipping::shipments.actions.ignore_existing', ['id' => (string) $this->shipments()->conflictingExternalId($record)]))
            ->icon(Heroicon::OutlinedNoSymbol)
            ->color('gray')
            ->requiresConfirmation()
            ->modalDescription(fn (Shipment $record): string => __('coreshop-shipping::shipments.actions.ignore_existing_description', ['carrier' => self::carrierName($record), 'id' => (string) $this->shipments()->conflictingExternalId($record)]))
            ->visible(fn (Shipment $record): bool => !$this->isReadOnly()
                && $record->shippingHandler() instanceof AdoptsExistingShipments
                && $this->shipments()->conflictingExternalId($record) !== null)
            ->authorize(fn (Shipment $record): bool => auth()->user()?->can('update', $record) ?? false)
            ->action(function (Shipment $record): void {
                $externalId = (string) $this->shipments()->conflictingExternalId($record);

                $this->runShipmentOperation(
                    fn () => $this->shipments()->ignoreExisting($record),
                    __('coreshop-shipping::shipments.notifications.ignored', ['id' => $externalId]),
                );
            });
    }

    private static function carrierName(Shipment $shipment): string
    {
        $handler = $shipment->shippingHandler();

        return $handler instanceof AdoptsExistingShipments ? $handler->carrierName() : $shipment->handler;
    }

    private function cancelAction(): Action
    {
        return Action::make('cancelShipment')
            ->label(__('coreshop-shipping::shipments.actions.cancel'))
            ->icon(Heroicon::OutlinedXCircle)
            ->color('danger')
            ->requiresConfirmation()
            ->visible(function (Shipment $record): bool {
                $handler = $record->shippingHandler();

                return !$this->isReadOnly()
                    && !$record->status->isFinal()
                    && $handler instanceof CancelsShipments
                    && $handler->canCancel($record);
            })
            ->authorize(fn (Shipment $record): bool => auth()->user()?->can('update', $record) ?? false)
            ->action(fn (Shipment $record) => $this->runShipmentOperation(
                fn () => $this->shipments()->cancel($record),
                __('coreshop-shipping::shipments.notifications.cancelled'),
            ));
    }

    private function createReturnAction(): Action
    {
        return Action::make('createReturn')
            ->label(__('coreshop-shipping::shipments.actions.create_return'))
            ->icon(Heroicon::OutlinedArrowUturnLeft)
            ->requiresConfirmation()
            ->visible(function (Shipment $record): bool {
                $handler = $record->shippingHandler();

                return !$this->isReadOnly()
                    && !$record->is_return
                    && $handler instanceof CreatesReturns
                    && $handler->canCreateReturn($record)
                    && !$this->shipments()->hasOpenReturn($record);
            })
            ->authorize(fn (Shipment $record): bool => auth()->user()?->can('update', $record) ?? false)
            ->action(fn (Shipment $record) => $this->runShipmentOperation(
                fn () => $this->shipments()->createReturn($record),
                __('coreshop-shipping::shipments.notifications.return_created'),
            ));
    }

    /**
     * @param  callable(): Shipment  $operation
     */
    private function runShipmentOperation(callable $operation, string $successTitle): void
    {
        try {
            $operation();
        } catch (ShipmentOperationFailed $exception) {
            $this->notifyFailure($exception->getMessage());

            return;
        }

        Notification::make()->title($successTitle)->success()->send();
    }

    private function notifyFailure(string $message): void
    {
        Notification::make()
            ->title(__('coreshop-shipping::shipments.notifications.failed'))
            ->body($message)
            ->danger()
            ->persistent()
            ->send();
    }

    private function order(): Order
    {
        $order = $this->getOwnerRecord();

        return $order instanceof Order ? $order : throw new LogicException('ShipmentsRelationManager belongs on the Order resource.');
    }

    private function shipments(): ShipmentService
    {
        return app(ShipmentService::class);
    }

    private function lineHandler(mixed $lineKey): ?ShippingHandler
    {
        if (!is_string($lineKey) || $lineKey === '') {
            return null;
        }

        $line = $this->shipments()->line($this->order(), $lineKey);

        return $line instanceof OrderShipmentLine ? app(ShippingHandlerRegistry::class)->get($line->handler) : null;
    }

    private function creationOptions(mixed $lineKey): ?ShipmentCreationOptions
    {
        $handler = $this->lineHandler($lineKey);

        return $handler instanceof CreatesShipments ? $handler->shipmentOptions($this->order()) : null;
    }

    /**
     * The line's share of the order's cash on delivery (ShipmentService::suggestedCashOnDelivery()).
     */
    private function suggestedCashOnDelivery(mixed $lineKey): ?string
    {
        $line = is_string($lineKey) && $lineKey !== '' ? $this->shipments()->line($this->order(), $lineKey) : null;

        return $line instanceof OrderShipmentLine
            ? self::toMajorUnits($this->shipments()->suggestedCashOnDelivery($this->order(), $line))
            : null;
    }

    private function cashOnDeliveryHelp(mixed $lineKey): string
    {
        $help = __('coreshop-shipping::shipments.fields.cod_amount_help');
        $order = $this->order();
        $line = is_string($lineKey) && $lineKey !== '' ? $this->shipments()->line($order, $lineKey) : null;

        // A parcel that collects on delivery but is proposed nothing (suggestedCashOnDelivery()):
        // say that its goods then ship unpaid. On an order split per line that happens only when
        // earlier parcels already took this parcel's share; on an older order the whole
        // remainder goes to the first collecting parcel, so every later one is proposed nothing.
        if ($line instanceof OrderShipmentLine
            && $this->shipments()->collectsOnDelivery($order, $line)
            && !$this->shipments()->hasCashOnDeliveryInOtherCurrency($order)
            && $this->shipments()->suggestedCashOnDelivery($order, $line) === null) {
            $share = $this->shipments()->cashOnDeliveryShare($order, $line);

            if (!$this->shipments()->splitsCashOnDeliveryByLine($order)) {
                $help .= ' '.__('coreshop-shipping::shipments.fields.cod_amount_collects_nothing');
            } elseif ($share !== null && $share > 0) {
                $help .= ' '.__('coreshop-shipping::shipments.fields.cod_amount_share_taken', [
                    'share' => ShipmentService::money($share, $this->shipments()->currency($order)),
                ]);
            }
        }

        $handler = $this->lineHandler($lineKey);
        $max = $handler instanceof ShippingHandler ? $this->shipments()->maxCashOnDelivery($this->order(), $handler) : null;

        if ($max === null || $max === PHP_INT_MAX) {
            return $help;
        }

        $currency = (string) ($this->order()->currency_code ?? config('money.defaultCurrency', 'EUR'));

        return $help.' '.__('coreshop-shipping::shipments.fields.cod_amount_max', [
            'max' => number_format($max / 100, 2, ',', ' ').' '.$currency,
        ]);
    }

    /**
     * Neutral warnings about the order's cash on delivery, under the table heading; they block
     * nothing. A parcel in another currency, parcels on their way that collect although the
     * customer no longer pays on delivery, and, once a parcel exists, a pay-on-delivery order
     * whose parcels collect less than its total.
     */
    private function cashOnDeliveryWarnings(): ?string
    {
        $order = $this->order();
        $service = $this->shipments();
        $currency = $service->currency($order);
        $warnings = [];

        if ($service->hasCashOnDeliveryInOtherCurrency($order)) {
            $warnings[] = __('coreshop-shipping::shipments.errors.cod_currency_mismatch', ['currency' => $currency]);
        }

        $uncollectable = $service->uncollectableCashOnDelivery($order);

        if ($uncollectable > 0) {
            $warnings[] = __('coreshop-shipping::shipments.warnings.cod_not_collected', ['amount' => ShipmentService::money($uncollectable, $currency)]);
        }

        $paysOnDelivery = array_any($service->shippableLines($order), fn (OrderShipmentLine $line): bool => $service->collectsOnDelivery($order, $line));

        if ($paysOnDelivery && $service->hasActiveOutboundShipment($order)) {
            $collected = $service->reservedCashOnDelivery($order);
            $total = $service->payableCashOnDelivery($order);

            if ($collected < $total) {
                $warnings[] = __('coreshop-shipping::shipments.warnings.cod_under_collected', [
                    'collected' => ShipmentService::money($collected, $currency),
                    'total' => ShipmentService::money($total, $currency),
                    'missing' => ShipmentService::money($total - $collected, $currency),
                ]);
            }
        }

        return $warnings === [] ? null : implode(' ', $warnings);
    }

    /**
     * The parcel's cash on delivery for the table; "0,00" for a parcel that collects nothing on
     * a line the customer pays on delivery, so its warning shows; null (a dash) otherwise.
     */
    private function cashOnDeliveryState(Shipment $record): ?string
    {
        $amount = (int) ($record->cod_amount ?? 0);

        if ($amount > 0) {
            return ShipmentService::money($amount, (string) $record->currency);
        }

        return $this->collectsNothingWarning($record) !== null ? ShipmentService::money(0, (string) $record->currency) : null;
    }

    /**
     * The warning on an outbound parcel that holds its line (Returned ones aside) and collects
     * nothing although the customer pays its line on delivery, so its goods ship unpaid unless
     * another parcel collects for them. On an order split per line
     * (ShipmentService::splitsCashOnDeliveryByLine()) only a parcel whose own share is above
     * zero is flagged; on an older order the cash on delivery goes whole to the first collecting
     * parcel, so every later one is flagged. Null for every other parcel.
     */
    private function collectsNothingWarning(Shipment $record): ?string
    {
        if ($record->is_return
            || (int) ($record->cod_amount ?? 0) > 0
            || !$record->status->isActive()
            || $record->status === ShipmentStatus::Returned) {
            return null;
        }

        $order = $this->order();
        $line = $this->shipments()->line($order, (string) $record->line_key);

        if (!$line instanceof OrderShipmentLine || !$this->shipments()->collectsOnDelivery($order, $line)) {
            return null;
        }

        if ($this->shipments()->splitsCashOnDeliveryByLine($order) && ($this->shipments()->cashOnDeliveryShare($order, $line) ?? 0) <= 0) {
            return null;
        }

        return __('coreshop-shipping::shipments.warnings.cod_collects_nothing');
    }

    /**
     * The code the customer shows or types at drop-off (meta['return_code']), for return rows.
     */
    public static function returnCode(Shipment $shipment): ?string
    {
        $code = $shipment->meta['return_code'] ?? null;

        return $shipment->is_return && is_string($code) && $code !== '' ? $code : null;
    }

    /**
     * When the carrier stops accepting the return (meta[ShipmentService::RETURN_EXPIRES_AT]).
     */
    public static function returnExpiresAt(Shipment $shipment): ?CarbonImmutable
    {
        $value = $shipment->meta[ShipmentService::RETURN_EXPIRES_AT] ?? null;

        if (!$shipment->is_return || !is_string($value) || $value === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value);
        } catch (Throwable) {
            return null;
        }
    }

    private static function optionalString(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * Admin input is in major units ("12,50" or "12.50"); shipments store minor units.
     * Empty or zero means none.
     */
    public static function toMinorUnits(mixed $value): ?int
    {
        if (is_string($value)) {
            $value = str_replace([' ', ','], ['', '.'], trim($value));
        }

        if (!is_numeric($value)) {
            return null;
        }

        $minor = (int) round(((float) $value) * 100);

        return $minor > 0 ? $minor : null;
    }

    private static function toMajorUnits(?int $minor): ?string
    {
        return $minor === null ? null : number_format($minor / 100, 2, '.', '');
    }
}
