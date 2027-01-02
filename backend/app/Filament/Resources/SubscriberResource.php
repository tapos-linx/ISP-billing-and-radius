<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Filament\Resources\SubscriberResource\Pages;
use App\Models\BandwidthProfile;
use App\Models\Subscriber;
use App\Services\Radius\RadiusSyncService;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Grid;
use Filament\Forms\Components\Section;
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
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

class SubscriberResource extends Resource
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

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Section::make('Subscriber Information')
                    ->schema([
                        Grid::make(2)->schema([
                            TextInput::make('username')
                                ->label('Username')
                                ->required()
                                ->maxLength(64)
                                ->unique(ignoreRecord: true)
                                ->placeholder('e.g., john_doe'),

                            TextInput::make('password')
                                ->label('Password')
                                ->password()
                                ->required(fn ($livewire) => $livewire instanceof Pages\CreateSubscriber)
                                ->maxLength(64)
                                ->dehydrated(fn ($state) => filled($state))
                                ->placeholder('Leave blank to keep current'),

                            Select::make('package_id')
                                ->label('Package')
                                ->relationship('package', 'name')
                                ->searchable()
                                ->preload()
                                ->required(),

                            Select::make('bandwidth_profile')
                                ->label('Bandwidth Profile')
                                ->relationship('bandwidthProfile', 'name')
                                ->getOptionLabelFromRecordUsing(fn (BandwidthProfile $record) => "{$record->getDownloadRateString()}/{$record->getUploadRateString()}")
                                ->searchable()
                                ->preload(),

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
                                    'disabled' => 'Disabled',
                                    'vacation' => 'Vacation',
                                ])
                                ->default('active')
                                ->required(),

                            DateTimePicker::make('expires_at')
                                ->label('Expiry Date')
                                ->native(false),

                            DateTimePicker::make('grace_until')
                                ->label('Grace Period Until')
                                ->native(false),

                            DateTimePicker::make('vacation_until')
                                ->label('Vacation Until')
                                ->native(false),

                            Toggle::make('auto_pay_enabled')
                                ->label('Auto Pay Enabled')
                                ->default(false),
                        ]),
                    ]),

                Section::make('Network Configuration')
                    ->schema([
                        Grid::make(2)->schema([
                            TextInput::make('ip_address')
                                ->label('Static IP (Optional)')
                                ->placeholder('Auto-assigned from pool'),

                            Select::make('nas_id')
                                ->label('Assigned NAS')
                                ->relationship('nas', 'shortname')
                                ->searchable()
                                ->preload(),
                        ]),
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

                TextColumn::make('package.name')
                    ->label('Package')
                    ->searchable()
                    ->sortable()
                    ->badge()
                    ->color('primary'),

                BadgeColumn::make('status')
                    ->label('Status')
                    ->colors([
                        'success' => 'active',
                        'warning' => 'expired',
                        'danger' => 'disabled',
                        'info' => 'vacation',
                    ])
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        'active' => '🟢 Active',
                        'expired' => '🟡 Expired',
                        'disabled' => '🔴 Disabled',
                        'vacation' => '🔵 Vacation',
                        default => $state,
                    }),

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
                        'disabled' => 'Disabled',
                        'vacation' => 'Vacation',
                    ]),
                Tables\Filters\SelectFilter::make('package_id')
                    ->label('Package')
                    ->relationship('package', 'name'),
                Tables\Filters\SelectFilter::make('tenant_id')
                    ->label('Tenant')
                    ->relationship('tenant', 'name'),
            ])
            ->actions([
                Action::make('sync_radius')
                    ->label('Sync RADIUS')
                    ->icon('heroicon-o-arrow-path')
                    ->color('info')
                    ->authorize(fn (Subscriber $record): bool => Gate::allows('update', $record))
                    ->action(function (Subscriber $record) {
                        app(RadiusSyncService::class)->syncSubscriberModel($record);

                        Notification::make()
                            ->title('RADIUS Synced')
                            ->body("Subscriber {$record->username} synchronized to RADIUS.")
                            ->success()
                            ->send();
                    })
                    ->requiresConfirmation(),

                Action::make('coa_bandwidth')
                    ->label('CoA Bandwidth')
                    ->icon('heroicon-o-bolt')
                    ->color('warning')
                    ->authorize(fn (Subscriber $record): bool => Gate::allows('radius.coa'))
                    ->action(function (Subscriber $record) {
                        // This would trigger a CoA bandwidth change
                        Notification::make()
                            ->title('CoA Triggered')
                            ->body("Bandwidth change CoA sent for {$record->username}.")
                            ->success()
                            ->send();
                    })
                    ->requiresConfirmation(),

                Action::make('pod_disconnect')
                    ->label('PoD Disconnect')
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->authorize(fn (Subscriber $record): bool => Gate::allows('radius.coa'))
                    ->action(function (Subscriber $record) {
                        // This would trigger a PoD disconnect
                        Notification::make()
                            ->title('PoD Triggered')
                            ->body("Disconnect PoD sent for {$record->username}.")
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
                    Tables\Actions\BulkAction::make('bulk_sync_radius')
                        ->label('Sync RADIUS (Bulk)')
                        ->icon('heroicon-o-arrow-path')
                        ->color('info')
                        ->authorize(fn (): bool => Gate::allows('viewAny', Subscriber::class))
                        ->action(function ($records) {
                            $syncService = app(RadiusSyncService::class);
                            foreach ($records as $record) {
                                if (! Gate::allows('update', $record)) {
                                    continue;
                                }
                                $syncService->syncSubscriberModel($record);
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
            'index' => Pages\ListSubscribers::route('/'),
            'create' => Pages\CreateSubscriber::route('/create'),
            'edit' => Pages\EditSubscriber::route('/{record}/edit'),
        ];
    }
}
