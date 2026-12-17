<?php

declare(strict_types=1);

namespace App\Filament\Resources;


use Filament\Tables;
use App\Filament\Resources\InventoryWarehouseResource\Pages;
use App\Models\InventoryWarehouse;
use Filament\Forms\Components\Grid;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Form;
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

class InventoryWarehouseResource extends Resource
{
    protected static ?string $model = InventoryWarehouse::class;

    protected static ?string $navigationIcon = 'heroicon-o-building';

    protected static ?string $navigationGroup = 'Inventory & Procurement';

    protected static ?int $navigationSort = 1;

    protected static ?string $navigationLabel = 'Warehouses';

    public static function canViewAny(): bool
    {
        return Gate::allows('viewAny', InventoryWarehouse::class);
    }

    public static function canCreate(): bool
    {
        return Gate::allows('create', InventoryWarehouse::class);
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
        return Gate::allows('deleteAny', InventoryWarehouse::class);
    }

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Section::make('Warehouse Information')
                    ->schema([
                        Grid::make(2)->schema([
                            TextInput::make('warehouse_id')
                                ->label('Warehouse ID')
                                ->required()
                                ->maxLength(36)
                                ->placeholder('e.g., wh_123456'),

                            TextInput::make('name')
                                ->label('Name')
                                ->required()
                                ->maxLength(255),

                            TextInput::make('location')
                                ->label('Location')
                                ->required()
                                ->maxLength(255),

                            TextInput::make('manager_name')
                                ->label('Manager Name')
                                ->maxLength(255)
                                ->placeholder('Optional'),
                        ]),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('warehouse_id')
                    ->label('Warehouse ID')
                    ->searchable()
                    ->sortable()
                    ->copyable(),

                TextColumn::make('name')
                    ->label('Name')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('location')
                    ->label('Location')
                    ->searchable(),

                BadgeColumn::make('created_at')
                    ->label('Created')
                    ->dateTime('M j, Y H:i')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('tenant.name')
                    ->label('Tenant')
                    ->searchable()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('tenant_id')
                    ->label('Tenant')
                    ->relationship('tenant', 'name'),
            ])
            ->actions([
                Action::make('viewItems')
                    ->label('View Items')
                    ->icon('heroicon-o-document')
                    ->color('info')
                    ->url(fn (InventoryWarehouse $record): string => route(
                        'filament.resources.inventory-items.index',
                        ['warehouse_id' => $record->warehouse_id]
                    )
                    )
                    ->openUrlInNewTab(),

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
            'index' => Pages\ListInventoryWarehouses::route('/'),
            'create' => Pages\CreateInventoryWarehouse::route('/create'),
            'edit' => Pages\EditInventoryWarehouse::route('/{record}/edit'),
        ];
    }
}
