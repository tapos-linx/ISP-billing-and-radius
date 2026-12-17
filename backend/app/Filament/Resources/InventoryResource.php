<?php

declare(strict_types=1);

namespace App\Filament\Resources;


use Filament\Tables;
use App\Filament\Resources\InventoryResource\Pages;
use App\Models\InventoryItem;
use Filament\Forms\Components\Grid;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables\Actions\Action;
use Filament\Tables\Actions\BulkActionGroup;
use Filament\Tables\Actions\DeleteAction;
use Filament\Tables\Actions\DeleteBulkAction;
use Filament\Tables\Actions\EditAction;
use Filament\Tables\Columns\BadgeColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

class InventoryResource extends Resource
{
    protected static ?string $model = InventoryItem::class;

    protected static ?string $navigationIcon = 'heroicon-o-box';

    protected static ?string $navigationGroup = 'Inventory & Procurement';

    protected static ?int $navigationSort = 2;

    protected static ?string $navigationLabel = 'Inventory Items';

    public static function canViewAny(): bool
    {
        return Gate::allows('viewAny', InventoryItem::class);
    }

    public static function canCreate(): bool
    {
        return Gate::allows('create', InventoryItem::class);
    }

    public static function canEdit(Model $record): bool
    {
        return Gate::allows('update', $record);
    }

    public static function canDelete(Model $record): bool
    {
        return Gate::allows('delete', $record);
    }

    public static function canDeleteAny(): bool
    {
        return Gate::allows('deleteAny', InventoryItem::class);
    }

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Section::make('Inventory Item Information')
                    ->schema([
                        Grid::make(3)->schema([
                            TextInput::make('item_id')
                                ->label('Item ID')
                                ->required()
                                ->maxLength(36)
                                ->placeholder('e.g., itm_123456'),

                            TextInput::make('serial_number')
                                ->label('Serial Number')
                                ->required()
                                ->maxLength(100),

                            Select::make('warehouse_id')
                                ->label('Warehouse')
                                ->relationship('warehouse', 'name')
                                ->searchable()
                                ->preload()
                                ->required(),

                            Select::make('subscriber_id')
                                ->label('Subscriber')
                                ->relationship('subscriber', 'username')
                                ->searchable()
                                ->preload(),

                            TextInput::make('model')
                                ->label('Model')
                                ->maxLength(255),

                            Select::make('item_type')
                                ->label('Item Type')
                                ->options([
                                    'onu' => 'ONU',
                                    'olt' => 'OLT',
                                    'router' => 'Router',
                                    'switch' => 'Switch',
                                    'other' => 'Other',
                                ])
                                ->required(),

                            Select::make('status')
                                ->label('Status')
                                ->options([
                                    'in_stock' => 'In Stock',
                                    'assigned' => 'Assigned',
                                    'in_transit' => 'In Transit',
                                    'maintenance' => 'Under Maintenance',
                                    'retired' => 'Retired',
                                ])
                                ->default('in_stock')
                                ->required(),

                            TextInput::make('unit_cost_bdt')
                                ->label('Unit Cost (BDT)')
                                ->numeric()
                                ->prefix('৳')
                                ->nullable(),

                            Select::make('tenant_id')
                                ->label('Tenant')
                                ->required(),
                        ]),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('item_id')
                    ->label('Item ID')
                    ->searchable()
                    ->sortable()
                    ->copyable(),

                TextColumn::make('serial_number')
                    ->label('Serial Number')
                    ->searchable()
                    ->sortable(),

                BadgeColumn::make('status')
                    ->label('Status')
                    ->colors([
                        'success' => 'in_stock',
                        'warning' => 'assigned',
                        'info' => 'in_transit',
                        'danger' => 'maintenance',
                    ])
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        'in_stock' => '🟢 In Stock',
                        'assigned' => '🟦 Assigned',
                        'in_transit' => '🟨 In Transit',
                        'maintenance' => '🟥 Under Maintenance',
                        'retired' => '⚫ Retired',
                        default => $state,
                    })
                    ->sortable(),

                TextColumn::make('warehouse.name')
                    ->label('Warehouse')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('subscriber.username')
                    ->label('Subscriber')
                    ->searchable()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('model')
                    ->label('Model')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('item_type')
                    ->label('Type')
                    ->sortable(),

                TextColumn::make('unit_cost_bdt')
                    ->label('Cost (BDT)')
                    ->money('BDT')
                    ->sortable(),

                TextColumn::make('tenant.name')
                    ->label('Tenant')
                    ->searchable()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('created_at')
                    ->label('Created')
                    ->dateTime('M j, Y H:i')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label('Status')
                    ->options([
                        'in_stock' => 'In Stock',
                        'assigned' => 'Assigned',
                        'in_transit' => 'In Transit',
                        'maintenance' => 'Under Maintenance',
                        'retired' => 'Retired',
                    ]),
                SelectFilter::make('item_type')
                    ->label('Type')
                    ->options([
                        'onu' => 'ONU',
                        'olt' => 'OLT',
                        'router' => 'Router',
                        'switch' => 'Switch',
                        'other' => 'Other',
                    ]),
                SelectFilter::make('warehouse_id')
                    ->label('Warehouse')
                    ->relationship('warehouse', 'name'),
                SelectFilter::make('tenant_id')
                    ->label('Tenant')
                    ->relationship('tenant', 'name'),
            ])
            ->actions([
                Action::make('assignToSubscriber')
                    ->label('Assign to Subscriber')
                    ->icon('heroicon-o-user')
                    ->color('primary')
                    ->modalSubmitAction()
                    ->form([
                        Select::make('subscriber_id')
                            ->label('Subscriber')
                            ->relationship('subscriber', 'username')
                            ->searchable()
                            ->preload()
                            ->required(),
                    ])
                    ->action(function (InventoryItem $record, array $data): void {
                        $record->assignToSubscriber(
                            $data['subscriber_id']
                        );

                        Notification::make()
                            ->title('Item Assigned')
                            ->body("Item {$record->serial_number} assigned to subscriber {$data['subscriber_id']}.")
                            ->success()
                            ->send();
                    })
                    ->requiresConfirmation(),

                Action::make('returnToWarehouse')
                    ->label('Return to Warehouse')
                    ->icon('heroicon-o-arrow-uturn-left')
                    ->color('info')
                    ->form([
                        Select::make('warehouse_id')
                            ->label('Warehouse')
                            ->relationship('warehouse', 'name')
                            ->searchable()
                            ->preload()
                            ->required(),
                    ])
                    ->action(function (InventoryItem $record, array $data): void {
                        $record->returnToWarehouse(
                            $data['warehouse_id']
                        );

                        Notification::make()
                            ->title('Item Returned')
                            ->body("Item {$record->serial_number} returned to warehouse {$data['warehouse_id']}.")
                            ->success()
                            ->send();
                    })
                    ->requiresConfirmation(),

                EditAction::make(),
                DeleteAction::make(),
            ])
            ->bulkActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ])
            ->defaultSort('created_at', 'desc');
    }

    public static function getRelations(): array
    {
        return [];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListInventoryItems::route('/'),
            'create' => Pages\CreateInventoryItem::route('/create'),
            'edit' => Pages\EditInventoryItem::route('/{record}/edit'),
        ];
    }
}
