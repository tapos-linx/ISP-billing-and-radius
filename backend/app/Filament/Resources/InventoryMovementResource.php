<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Filament\Resources\InventoryMovementResource\Pages;
use App\Models\InventoryMovement;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables\Columns\BadgeColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

class InventoryMovementResource extends Resource
{
    protected static ?string $model = InventoryMovement::class;

    protected static ?string $navigationIcon = 'heroicon-o-history';

    protected static ?string $navigationGroup = 'Inventory & Procurement';

    protected static ?int $navigationSort = 3;

    protected static ?string $navigationLabel = 'Movement History';

    public static function canViewAny(): bool
    {
        return Gate::allows('viewAny', InventoryMovement::class);
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Section::make('Movement Details')
                    ->schema([
                        TextInput::make('movement_id')
                            ->label('Movement ID')
                            ->required()
                            ->maxLength(36)
                            ->disabled(),

                        TextInput::make('item_id')
                            ->label('Item ID')
                            ->required()
                            ->disabled(),

                        TextInput::make('warehouse_id_from')
                            ->label('From Warehouse')
                            ->disabled(),

                        TextInput::make('warehouse_id_to')
                            ->label('To Warehouse')
                            ->disabled(),

                        TextInput::make('subscriber_id')
                            ->label('Subscriber ID')
                            ->disabled(),

                        TextInput::make('movement_type')
                            ->label('Movement Type')
                            ->required()
                            ->disabled(),

                        TextInput::make('serial_number')
                            ->label('Serial Number')
                            ->required()
                            ->disabled(),

                        TextInput::make('previous_status')
                            ->label('Previous Status')
                            ->disabled(),

                        TextInput::make('new_status')
                            ->label('New Status')
                            ->disabled(),

                        TextInput::make('quantity')
                            ->label('Quantity')
                            ->default(1)
                            ->disabled(),

                        TextInput::make('notes')
                            ->label('Notes')
                            ->maxLength(500)
                            ->disabled(),

                        TextInput::make('created_at')
                            ->label('Created At')
                            ->required()
                            ->disabled(),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('movement_id')
                    ->label('Movement ID')
                    ->searchable()
                    ->sortable()
                    ->copyable(),

                TextColumn::make('item.serial_number')
                    ->label('Serial Number')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('movement_type')
                    ->label('Type')
                    ->sortable(),

                BadgeColumn::make('previous_status')
                    ->label('From')
                    ->sortable(),

                BadgeColumn::make('new_status')
                    ->label('To')
                    ->sortable(),

                TextColumn::make('warehouse_id_from.name')
                    ->label('From Warehouse')
                    ->sortable(),

                TextColumn::make('warehouse_id_to.name')
                    ->label('To Warehouse')
                    ->sortable(),

                TextColumn::make('subscriber.username')
                    ->label('Subscriber')
                    ->sortable(),

                TextColumn::make('quantity')
                    ->label('Quantity')
                    ->sortable(),

                TextColumn::make('notes')
                    ->label('Notes')
                    ->limit(100)
                    ->sortable(),

                TextColumn::make('created_at')
                    ->label('Created At')
                    ->dateTime('M j, Y H:i')
                    ->sortable(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('movement_type')
                    ->label('Type')
                    ->options([
                        'receive' => 'Receive Item',
                        'assign' => 'Assign to Subscriber',
                        'return' => 'Return to Warehouse',
                        'transfer' => 'Transfer Between Warehouses',
                        'replace' => 'Replacement',
                    ]),
                Tables\Filters\SelectFilter::make('item_id')
                    ->label('Item')
                    ->relationship('item', 'serial_number'),
                Tables\Filters\SelectFilter::make('warehouse_id_from')
                    ->label('From Warehouse')
                    ->relationship('warehouseFrom', 'name'),
                Tables\Filters\SelectFilter::make('warehouse_id_to')
                    ->label('To Warehouse')
                    ->relationship('warehouseTo', 'name'),
                Tables\Filters\SelectFilter::make('subscriber_id')
                    ->label('Subscriber')
                    ->relationship('subscriber', 'username'),
            ])
            ->actions([])
            ->bulkActions([])
            ->defaultSort('created_at', 'desc');
    }

    public static function getRelations(): array
    {
        return [];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListInventoryMovements::route('/'),
        ];
    }
}
