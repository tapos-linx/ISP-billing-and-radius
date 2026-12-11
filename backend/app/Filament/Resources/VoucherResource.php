<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Filament\Resources\VoucherResource\Pages;
use App\Models\HotspotVoucher;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Grid;
use Filament\Forms\Components\Section;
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

class VoucherResource extends Resource
{
    protected static ?string $model = HotspotVoucher::class;

    protected static ?string $navigationIcon = 'heroicon-o-tag';

    protected static ?string $navigationGroup = 'Billing';

    protected static ?int $navigationSort = 3;

    public static function canViewAny(): bool
    {
        return Gate::allows('viewAny', HotspotVoucher::class);
    }

    public static function canCreate(): bool
    {
        return Gate::allows('create', HotspotVoucher::class);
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
        return Gate::allows('deleteAny', HotspotVoucher::class);
    }

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Section::make('Voucher Information')
                    ->schema([
                        Grid::make(2)->schema([
                            TextInput::make('code')
                                ->label('Voucher Code')
                                ->required()
                                ->maxLength(64)
                                ->unique(ignoreRecord: true)
                                ->placeholder('e.g., WIFI-ABCD-EFGH'),

                            TextInput::make('pin')
                                ->label('PIN Code')
                                ->required()
                                ->maxLength(4)
                                ->placeholder('0000'),

                            Select::make('status')
                                ->label('Status')
                                ->options([
                                    'generated' => 'Generated',
                                    'purchased' => 'Purchased',
                                    'active' => 'Active',
                                    'depleted' => 'Depleted',
                                ])
                                ->default('generated')
                                ->required(),

                            TextInput::make('rate_limit_down_kbps')
                                ->label('Download Rate (kbps)')
                                ->numeric()
                                ->default(512),

                            TextInput::make('rate_limit_up_kbps')
                                ->label('Upload Rate (kbps)')
                                ->numeric()
                                ->default(256),

                            Select::make('profile_id')
                                ->label('Profile')
                                ->relationship('profile', 'name')
                                ->searchable()
                                ->pretainer()
                                ->required(),

                            TextInput::make('price_bdt')
                                ->label('Price (BDT)')
                                ->numeric()
                                ->step(0.01)
                                ->default(0.00),

                            DateTimePicker::make('expires_at')
                                ->label('Expires At')
                                ->native(false),

                            TextInput::make('mac_address')
                                ->label('MAC Address')
                                ->maxLength(17)
                                ->placeholder('AA:BB:CC:DD:EE:FF'),
                        ]),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('code')
                    ->label('Voucher Code')
                    ->searchable()
                    ->sortable()
                    ->copyable(),

                BadgeColumn::make('status')
                    ->label('Status')
                    ->colors([
                        'success' => 'active',
                        'warning' => 'depleted',
                        'info' => 'generated',
                        'danger' => 'purchased',
                    ])
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        'active' => '🟢 Active',
                        'depleted' => '🔴 Depleted',
                        'generated' => '🟡 Generated',
                        'purchased' => '🟠 Purchased',
                        default => $state,
                    }),

                TextColumn::make('profile.name')
                    ->label('Profile')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('price_bdt')
                    ->label('Price (BDT)')
                    ->money('BDT')
                    ->sortable(),

                TextColumn::make('expires_at')
                    ->label('Expires At')
                    ->dateTime('M j, Y H:i')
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
                Tables\Filters\SelectFilter::make('status')
                    ->options([
                        'generated' => 'Generated',
                        'purchased' => 'Purchased',
                        'active' => 'Active',
                        'depleted' => 'Depleted',
                    ]),
                Tables\Filters\SelectFilter::make('tenant_id')
                    ->label('Tenant')
                    ->relationship('tenant', 'name'),
                Tables\Filters\SelectFilter::make('profile_id')
                    ->label('Profile')
                    ->relationship('profile', 'name'),
            ])
            ->actions([
                Action::make('view')
                    ->label('View')
                    ->icon('heroicon-o-eye')
                    ->url(fn (HotspotVoucher $record): string => $record->id),

                Action::make('activate')
                    ->label('Activate')
                    ->icon('heroicon-o-arrow-path')
                    ->color('success')
                    ->authorize(fn (HotspotVoucher $record): bool => Gate::allows('activate', $record))
                    ->action(function (HotspotVoucher $record): void {
                        $record->status = 'ACTIVE';
                        $record->first_login_at = now();
                        $record->expires_at = now()->addSeconds($record->time_limit_seconds ?? 86400);
                        $record->save();

                        Notification::make()
                            ->title('Voucher Activated')
                            ->body("Voucher {$record->code} activated.")
                            ->success()
                            ->send();
                    })
                    ->requiresConfirmation(),

                Action::make('deplete')
                    ->label('Deplete')
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->authorize(fn (HotspotVoucher $record): bool => Gate::allows('deplete', $record))
                    ->action(function (HotspotVoucher $record): void {
                        $record->status = 'DEPLETED';
                        $record->save();

                        Notification::make()
                            ->title('Voucher Depleted')
                            ->body("Voucher {$record->code} has been depleted.")
                            ->warning()
                            ->send();
                    })
                    ->requiresConfirmation(),

                Tables\Actions\EditAction::make(),
                Tables\Actions\DeleteAction::make(),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\DeleteBulkAction::make(),
                    Tables\Actions\BulkAction::make('bulk_activate')
                        ->label('Bulk Activate')
                        ->icon('heroicon-o-arrow-path')
                        ->color('success')
                        ->authorize(fn (): bool => Gate::allows('activate', HotspotVoucher::class))
                        ->action(function ($records) {
                            foreach ($records as $record) {
                                $record->status = 'ACTIVE';
                                $record->first_login_at = now();
                                $record->expires_at = now()->addSeconds($record->time_limit_seconds ?? 86400);
                                $record->save();
                            }

                            Notification::make()
                                ->title('Bulk Activated')
                                ->value(count($records))
                                ->bulk()
                                ->success()
                                ->send();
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
            'index' => Pages\ListVouchers::route('/'),
            'create' => Pages\CreateVoucher::route('/create'),
            'edit' => Pages\EditVoucher::route('/{record}/edit'),
            'view' => Pages\ViewVoucher::route('/{record}'),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->where('tenant_id', auth()->user()?->tenant_id ?? null);
    }
}
