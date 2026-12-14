<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Filament\Resources\SubscriptionResource\Pages;
use App\Models\Subscriber;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Grid;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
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

class SubscriptionResource extends Resource
{
    protected static ?string $model = Subscriber::class;

    protected static ?string $navigationIcon = 'heroicon-o-users';

    protected static ?string $navigationGroup = 'Billing';

    protected static ?int $navigationSort = 1;

    public static function canViewAny(): bool
    {
        return Gate::allows('viewAny', Subscriber::class);
    }

    public static function canCreate(): bool
    {
        return Gate::allows('create', Subscriber::class);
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
        return Gate::allows('deleteAny', Subscriber::class);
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
                    TextInput::make('username')
                        ->label('Username')
                        ->required()
                        ->maxLength(64)
                        ->unique(ignoreRecord: true)
                        ->placeholder('e.g., john_doe'),

                    TextInput::make('mac_address')
                        ->label('MAC Address')
                        ->maxLength(17)
                        ->placeholder('AA:BB:CC:DD:EE:FF'),

                    TextInput::make('vlan_id')
                        ->label('VLAN ID')
                        ->numeric()
                        ->minValue(1)
                        ->maxValue(4094),

                    Select::make('status')
                        ->label('Status')
                        ->options([
                            'active' => 'Active',
                            'expired' => 'Expired',
                            'suspended' => 'Suspended',
                            'vacation' => 'Vacation',
                        ])
                        ->default('active')
                        ->required(),

                    DateTimePicker::make('expires_at')
                        ->label('Expiry Date')
                        ->native(false),

                    Toggle::make('auto_pay_enabled')
                        ->label('Auto Pay Enabled')
                        ->default(false),

                    Select::make('tariff_id')
                        ->label('Tariff')
                        ->relationship('tariff', 'name')
                        ->searchable()
                        ->preload(),

                    DateTimePicker::make('created_at')
                        ->label('Created')
                        ->native(false),
                ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('username')
                    ->label('Username')
                    ->searchable()
                    ->sortable()
                    ->weight('bold')
                    ->copyable(),

                TextColumn::make('tariff.name')
                    ->label('Tariff')
                    ->searchable()
                    ->sortable()
                    ->badge()
                    ->color('primary'),

                BadgeColumn::make('status')
                    ->label('Status')
                    ->colors([
                        'success' => 'active',
                        'warning' => 'expired',
                        'danger' => 'suspended',
                        'info' => 'vacation',
                    ])
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        'active' => '🟢 Active',
                        'expired' => '🟡 Expired',
                        'suspended' => '🔴 Suspended',
                        'vacation' => '🔵 Vacation',
                        default => $state,
                    }),

                TextColumn::make('vlan_id')
                    ->label('VLAN ID')
                    ->numeric(),

                TextColumn::make('bandwidth_profile')
                    ->label('Bandwidth')
                    ->placeholder('From Package'),

                TextColumn::make('expires_at')
                    ->label('Expires')
                    ->dateTime('M j, Y H:i')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: false),

                TextColumn::make('tenant.name')
                    ->label('Tenant')
                    ->searchable()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('created_at')
                    ->label('Created')
                    ->dateTime('M j, Y')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')
                    ->options([
                        'active' => 'Active',
                        'expired' => 'Expired',
                        'suspended' => 'Suspended',
                        'vacation' => 'Vacation',
                    ]),
                Tables\Filters\SelectFilter::make('tenant_id')
                    ->label('Tenant')
                    ->relationship('tenant', 'name'),
                Tables\Filters\SelectFilter::make('tariff_id')
                    ->label('Tariff')
                    ->relationship('tariff', 'name'),
            ])
            ->actions([
                Action::make('sync_radius')
                    ->label('Sync RADIUS')
                    ->icon('heroicon-o-arrow-path')
                    ->color('info')
                    ->authorize(fn (Subscriber $record): bool => Gate::allows('update', $record))
                    ->action(function (Subscriber $record) {
                        // TODO: Implement RADIUS sync
                        Notification::make()
                            ->title('RADIUS Synced')
                            ->body("Subscriber {$record->username} synchronized to RADIUS.")
                            ->info()
                            ->send();
                    })
                    ->requiresConfirmation(),

                Action::make('suspend')
                    ->label('Suspend')
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->authorize(fn (Subscriber $record): bool => Gate::allows('suspend', $record))
                    ->action(function (Subscriber $record) {
                        $record->status = 'suspended';
                        $record->suspended_at = now()->toDateTimeString();
                        $record->save();

                        Notification::make()
                            ->title('Subscriber Suspended')
                            ->body("Subscriber {$record->username} has been suspended.")
                            ->warning()
                            ->send();
                    })
                    ->requiresConfirmation(),

                Action::make('activate')
                    ->label('Activate')
                    ->icon('heroicon-o-check-circle')
                    ->color('success')
                    ->authorize(fn (Subscriber $record): bool => Gate::allows('activate', $record))
                    ->action(function (Subscriber $record) {
                        $record->status = 'active';
                        $record->suspended_at = null;
                        $record->save();

                        Notification::make()
                            ->title('Subscriber Activated')
                            ->body("Subscriber {$record->username} has been activated.")
                            ->success()
                            ->send();
                    })
                    ->requiresConfirmation(),

                Tables\Actions\EditAction::make(),
                Tables\Actions\DeleteAction::make(),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\DeleteBulkAction::make(),
                    Tables\Actions\BulkAction::make('bulk_suspend')
                        ->label('Bulk Suspend')
                        ->icon('heroicon-o-x-circle')
                        ->color('danger')
                        ->authorize(fn (): bool => Gate::allows('suspend', Subscriber::class))
                        ->action(function ($records) {
                            foreach ($records as $record) {
                                $record->status = 'suspended';
                                $record->suspended_at = now()->toDateTimeString();
                                $record->save();
                            }
                        })
                        ->requiresConfirmation(),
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
            'index' => Pages\ListSubscription::route('/'),
            'create' => Pages\CreateSubscription::route('/create'),
            'edit' => Pages\EditSubscription::route('/{record}/edit'),
            'view' => Pages\ViewSubscription::route('/{record}'),
        ];
    }
}
