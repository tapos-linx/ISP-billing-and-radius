<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Filament\Resources\WholesaleCarrierResource\Pages;
use App\Models\WholesaleCarrier;
use Filament\Forms\Components\Grid;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Actions\Action;
use Filament\Tables\Columns\BadgeColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

class WholesaleCarrierResource extends Resource
{
    protected static ?string $model = WholesaleCarrier::class;

    protected static ?string $navigationIcon = 'heroicon-o-building-store';

    protected static ?string $navigationGroup = 'Wholesale Carriers';

    protected static ?int $navigationSort = 10;

    public static function canViewAny(): bool
    {
        return Gate::allows('viewAny', WholesaleCarrier::class);
    }

    public static function canCreate(): bool
    {
        return Gate::allows('create', WholesaleCarrier::class);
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
        return Gate::allows('deleteAny', WholesaleCarrier::class);
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->where('tenant_id', auth()->user()->tenant_id ?? null);
    }

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Grid::make(2)->schema([
                    TextInput::make('carrier_id')
                        ->label('Carrier ID')
                        ->disabled()
                        ->readonly(),

                    TextInput::make('carrier_name')
                        ->label('Carrier Name')
                        ->required()
                        ->maxLength(255),

                    TextInput::make('carrier_code')
                        ->label('Carrier Code')
                        ->maxLength(50)
                        ->required(),

                    TextInput::make('account_number')
                        ->label('Account Number')
                        ->maxLength(100),

                    TextInput::make('rate_per_mbps_bdt')
                        ->label('Rate Per Mbps (BDT)')
                        ->numeric()
                        ->required(),

                    Select::make('status')
                        ->label('Status')
                        ->options([
                            'active' => 'Active',
                            'inactive' => 'Inactive',
                        ])
                        ->default('active')
                        ->required(),

                    TextInput::make('created_at')
                        ->label('Created At')
                        ->disabled()
                        ->readonly(),
                ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('carrier_id')
                    ->label('Carrier ID')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('carrier_name')
                    ->label('Carrier Name')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: false),

                TextColumn::make('carrier_code')
                    ->label('Carrier Code')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: false),

                TextColumn::make('account_number')
                    ->label('Account Number')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('rate_per_mbps_bdt')
                    ->label('Rate Per Mbps (BDT)')
                    ->numeric()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                BadgeColumn::make('status')
                    ->label('Status')
                    ->colors([
                        'success' => 'active',
                        'danger' => 'inactive',
                    ])
                    ->formatStateUsing(function (string $state): string {
                        return match ($state) {
                            'active' => '🟢 Active',
                            'inactive' => '🔴 Inactive',
                            default => $state,
                        };
                    })
                    ->toggleable(isToggledHiddenByDefault: false),

                TextColumn::make('created_at')
                    ->label('Created')
                    ->dateTime('M j, Y H:i')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')
                    ->label('Status')
                    ->options([
                        'active' => 'Active',
                        'inactive' => 'Inactive',
                    ]),
            ])
            ->actions([
                Action::make('toggle_active')
                    ->label('Toggle Active')
                    ->icon('heroicon-o-arrow-path')
                    ->color('success')
                    ->action(function (WholesaleCarrier $record): void {
                        $record->status = $record->status === 'active' ? 'inactive' : 'active';
                        $record->save();

                        Notification::make()
                            ->title('Carrier Status Updated')
                            ->body("Carrier {$record->carrier_name} status is now {$record->status}.")
                            ->success()
                            ->send();
                    })
                    ->requiresConfirmation(),

                Action::make('edit')
                    ->label('Edit')
                    ->icon('heroicon-o-pencil')
                    ->color('primary')
                    ->url(fn (WholesaleCarrier $record): string => static::getUrl('edit', ['record' => $record])),

                Action::make('delete')
                    ->label('Delete')
                    ->icon('heroicon-o-trash')
                    ->color('danger')
                    ->action(function (WholesaleCarrier $record): void {
                        $record->delete();

                        Notification::make()
                            ->title('Carrier Deleted')
                            ->body("Carrier {$record->carrier_name} has been deleted.")
                            ->danger()
                            ->send();
                    })
                    ->requiresConfirmation(),

                Tables\Actions\EditAction::make(),
                Tables\Actions\DeleteAction::make(),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\DeleteBulkAction::make(),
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
            'index' => Pages\ListWholesaleCarriers::route('/'),
            'create' => Pages\CreateWholesaleCarrier::route('/create'),
            'edit' => Pages\EditWholesaleCarrier::route('/{record}/edit'),
        ];
    }
}
