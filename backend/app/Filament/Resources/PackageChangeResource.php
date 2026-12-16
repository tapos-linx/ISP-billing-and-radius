<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Filament\Resources\PackageChangeResource\Pages;
use App\Models\PackageChange;
use App\Models\Subscriber;
use App\Models\Tariff;
use App\Services\Billing\PlanChangeService;
use App\Services\Rbac\RbacService;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Actions\Action;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class PackageChangeResource extends Resource
{
    protected static ?string $model = PackageChange::class;

    protected static ?string $navigationIcon = 'heroicon-o-document-text';

    protected static ?string $navigationGroup = 'Configuration';

    protected static ?int $navigationSort = 9;

    public static function canViewAny(): bool
    {
        return auth()->user()?->role === RbacService::ROLE_SUPER_ADMIN;
    }

    public static function canCreate(): bool
    {
        return auth()->user()?->role === RbacService::ROLE_SUPER_ADMIN;
    }

    public static function canEdit(Model $record): bool
    {
        return auth()->user()?->role === RbacService::ROLE_SUPER_ADMIN;
    }

    public static function canDelete(Model $record): bool
    {
        return auth()->user()?->role === RbacService::ROLE_SUPER_ADMIN;
    }

    public static function canDeleteAny(): bool
    {
        return auth()->user()?->role === RbacService::ROLE_SUPER_ADMIN;
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery();
    }

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Section::make('Package Change Details')
                    ->schema([
                        Select::make('package_id')
                            ->label('Package')
                            ->relationship('package', 'name')
                            ->searchable()
                            ->preload()
                            ->required(),

                        Select::make('subscriber_id')
                            ->label('Subscriber')
                            ->relationship('subscriber', 'username')
                            ->searchable()
                            ->preload()
                            ->required(),

                        Select::make('change_type')
                            ->label('Change Type')
                            ->options([
                                'immediate' => 'Immediate (Pro-rata)',
                                'scheduled' => 'Scheduled (Future Date)',
                                'cancel' => 'Cancel Pending',
                                'approve' => 'Approve Pending',
                            ])
                            ->required(),

                        Select::make('new_tariff_id')
                            ->label('New Tariff')
                            ->relationship('newTariff', 'name')
                            ->searchable()
                            ->preload()
                            ->nullable(),

                        DateTimePicker::make('scheduled_at')
                            ->label('Scheduled At')
                            ->placeholder('Select date for scheduled change')
                            ->visible(function (string $operation, ?array $state): bool {
                                return $operation === 'create' && (($state['change_type'] ?? '') === 'scheduled');
                            }),

                        TextInput::make('net_adjustment_bdt')
                            ->label('Prorated Charge (BDT)')
                            ->numeric()
                            ->placeholder('Auto-calculated for immediate changes')
                            ->disabled(),

                        Select::make('status')
                            ->label('Status')
                            ->options([
                                'pending' => 'Pending',
                                'completed' => 'Completed',
                                'cancelled' => 'Cancelled',
                                'approved' => 'Approved',
                            ])
                            ->default('pending')
                            ->required(),

                        Textarea::make('approval_notes')
                            ->label('Approval Notes')
                            ->maxLength(500)
                            ->rows(3)
                            ->nullable(),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('package.name')
                    ->label('Package')
                    ->searchable()
                    ->sortable()
                    ->weight('bold'),

                TextColumn::make('subscriber.username')
                    ->label('Subscriber')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('change_type')
                    ->label('Change Type')
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        'immediate' => 'Immediate (Pro-rata)',
                        'scheduled' => 'Scheduled (Future Date)',
                        'cancel' => 'Cancel Pending',
                        'approve' => 'Approve Pending',
                        default => $state,
                    })
                    ->sortable(),

                TextColumn::make('newTariff.name')
                    ->label('New Tariff')
                    ->sortable(),

                TextColumn::make('net_adjustment_bdt')
                    ->label('Prorated Charge (BDT)')
                    ->money('BDT')
                    ->sortable(),

                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'completed' => 'success',
                        'approved' => 'info',
                        'cancelled' => 'danger',
                        default => 'warning',
                    }),

                TextColumn::make('created_at')
                    ->label('Created')
                    ->dateTime('M j, Y H:i')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('change_type')
                    ->label('Change Type')
                    ->options([
                        'immediate' => 'Immediate (Pro-rata)',
                        'scheduled' => 'Scheduled (Future Date)',
                        'cancel' => 'Cancel Pending',
                        'approve' => 'Approve Pending',
                    ]),
                Tables\Filters\SelectFilter::make('status')
                    ->label('Status')
                    ->options([
                        'pending' => 'Pending',
                        'completed' => 'Completed',
                        'cancelled' => 'Cancelled',
                        'approved' => 'Approved',
                    ]),
            ])
            ->actions([
                Action::make('initiate_immediate')
                    ->label('Immediate Change')
                    ->icon('heroicon-o-arrow-right-on-rectangle')
                    ->color('primary')
                    ->visible(fn (PackageChange $record): bool => $record->status === 'pending' && $record->change_type === 'immediate')
                    ->requiresConfirmation()
                    ->action(function (PackageChange $record): void {
                        /** @var PlanChangeService $planChangeService */
                        $planChangeService = app(PlanChangeService::class);

                        /** @var Subscriber $subscriber */
                        $subscriber = $record->subscriber;

                        if (! $subscriber) {
                            Notification::make()
                                ->title('Error')
                                ->body('Subscriber not found for this package change.')
                                ->danger()
                                ->send();

                            return;
                        }

                        $newTariffId = (int) ($record->new_tariff_id ?? 0);

                        if ($newTariffId <= 0) {
                            Notification::make()
                                ->title('Error')
                                ->body('New tariff is required for an immediate change.')
                                ->danger()
                                ->send();

                            return;
                        }

                        $tariff = Tariff::find($newTariffId);

                        if (! $tariff) {
                            Notification::make()
                                ->title('Error')
                                ->body('New tariff not found.')
                                ->danger()
                                ->send();

                            return;
                        }

                        $calc = $planChangeService->calculateProRata($subscriber, $tariff);

                        $result = $planChangeService->applyPlanChange($subscriber, $newTariffId);

                        $record->update([
                            'executed_at' => now(),
                            'status' => 'completed',
                            'net_adjustment_bdt' => $calc['net_adjustment_bdt'],
                        ]);

                        Notification::make()
                            ->title('Plan Change Applied')
                            ->body("Immediate plan change from {$calc['current_tariff']} to {$calc['new_tariff']} with pro-rata charge of BDT {$calc['net_adjustment_bdt']}")
                            ->success()
                            ->send();
                    }),

                Action::make('initiate_scheduled')
                    ->label('Schedule Change')
                    ->icon('heroicon-o-calendar')
                    ->color('info')
                    ->visible(fn (PackageChange $record): bool => $record->status === 'pending' && $record->change_type === 'scheduled')
                    ->requiresConfirmation()
                    ->action(function (PackageChange $record): void {
                        $scheduledLabel = $record->scheduled_at?->format('M j, Y H:i') ?? 'later';

                        Notification::make()
                            ->title('Scheduled Change')
                            ->body("Plan change scheduled for {$scheduledLabel}.")
                            ->info()
                            ->send();
                    }),

                Action::make('cancel_change')
                    ->label('Cancel')
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->visible(fn (PackageChange $record): bool => $record->status === 'pending')
                    ->requiresConfirmation()
                    ->action(function (PackageChange $record): void {
                        $record->update(['status' => 'cancelled']);

                        Notification::make()
                            ->title('Change Cancelled')
                            ->body('Package change has been cancelled.')
                            ->warning()
                            ->send();
                    }),

                Action::make('approve_change')
                    ->label('Approve')
                    ->icon('heroicon-o-check-circle')
                    ->color('success')
                    ->visible(fn (PackageChange $record): bool => $record->status === 'pending' && $record->change_type === 'approve')
                    ->requiresConfirmation()
                    ->action(function (PackageChange $record): void {
                        $record->update([
                            'status' => 'approved',
                            'executed_at' => now(),
                        ]);

                        Notification::make()
                            ->title('Change Approved')
                            ->body('Package change has been approved.')
                            ->success()
                            ->send();
                    }),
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
            'index' => Pages\ListPackageChanges::route('/'),
            'create' => Pages\CreatePackageChange::route('/create'),
            'edit' => Pages\EditPackageChange::route('/{record}/edit'),
            'view' => Pages\ViewPackageChange::route('/{record}'),
        ];
    }
}
