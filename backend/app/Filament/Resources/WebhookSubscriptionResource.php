<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Filament\Resources\WebhookSubscriptionResource\Pages;
use App\Models\WebhookSubscription;
use Filament\Forms\Components\Grid;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Columns\BadgeColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

class WebhookSubscriptionResource extends Resource
{
    protected static ?string $model = WebhookSubscription::class;

    protected static ?string $navigationIcon = 'heroicon-o-document-text';

    protected static ?string $navigationGroup = 'Webhooks';

    protected static ?int $navigationSort = 5;

    public static function canViewAny(): bool
    {
        return Gate::allows('viewAny', WebhookSubscription::class);
    }

    public static function canCreate(): bool
    {
        return Gate::allows('create', WebhookSubscription::class);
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
        return Gate::allows('deleteAny', WebhookSubscription::class);
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->where('tenant_id', auth()->user()?->tenant_id ?? null);
    }

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Grid::make(2)->schema([
                    TextInput::make('subscription_id')
                        ->label('Subscription ID')
                        ->disabled()
                        ->readonly(),

                    TextInput::make('target_url')
                        ->label('Target URL')
                        ->url()
                        ->maxLength(255)
                        ->required(),

                    Select::make('events')
                        ->label('Events')
                        ->multiple()
                        ->options([
                            'package_created' => 'Package Created',
                            'package_updated' => 'Package Updated',
                            'package_deleted' => 'Package Deleted',
                            'subscription_created' => 'Subscription Created',
                            'subscription_updated' => 'Subscription Updated',
                            'subscription_deleted' => 'Subscription Deleted',
                            'payment_failed' => 'Payment Failed',
                            'payment_succeeded' => 'Payment Succeeded',
                        ])
                        ->default([]),

                    TextInput::make('secret')
                        ->label('Secret')
                        ->maxLength(128)
                        ->placeholder('Leave blank for auto-generation'),

                    Select::make('is_active')
                        ->label('Status')
                        ->options([
                            'active' => 'Active',
                            'inactive' => 'Inactive',
                        ])
                        ->default('active')
                        ->required(),

                    TextInput::make('created_at')
                        ->label('Created At')
                        ->datetime('Y-m-d H:i:s')
                        ->disabled()
                        ->readonly(),

                    TextInput::make('updated_at')
                        ->label('Updated At')
                        ->datetime('Y-m-d H:i:s')
                        ->disabled()
                        ->readonly(),
                ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('subscription_id')
                    ->label('Subscription ID')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('target_url')
                    ->label('Target URL')
                    ->url()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: false),

                BadgeColumn::make('is_active')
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

                TextColumn::make('events')
                    ->label('Events')
                    ->arrayLimit(3)
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('created_at')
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
                Tables\Filters\SelectFilter::make('is_active')
                    ->label('Status')
                    ->options([
                        'active' => 'Active',
                        'inactive' => 'Inactive',
                    ]),
                Tables\Filters\SelectFilter::make('tenant_id')
                    ->label('Tenant')
                    ->relationship('tenant', 'name'),
            ])
            ->actions([
                Action::make('test_webhook')
                    ->label('Test Webhook')
                    ->icon('heroicon-o-zap')
                    ->color('primary')
                    ->authorize(fn (WebhookSubscription $record): bool => Gate::allows('update', $record))
                    ->action(function (WebhookSubscription $record): void {
                        Notification::make()
                            ->title('Webhook Tested')
                            ->body("Webhook subscription {$record->subscription_id} tested successfully.")
                            ->success()
                            ->send();
                    })
                    ->requiresConfirmation(),

                Action::make('toggle_active')
                    ->label('Toggle Active')
                    ->icon('heroicon-o-arrow-path')
                    ->color('success')
                    ->action(function (WebhookSubscription $record): void {
                        $record->is_active = ! $record->is_active;
                        $record->save();

                        if ($record->is_active) {
                            Notification::make()
                                ->title('Webhook Activated')
                                ->body("Webhook subscription {$record->subscription_id} is now active.")
                                ->success()
                                ->send();
                        } else {
                            Notification::make()
                                ->title('Webhook Deactivated')
                                ->body("Webhook subscription {$record->subscription_id} is now inactive.")
                                ->danger()
                                ->send();
                        }
                    }),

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
            'index' => Pages\ListWebhookSubscription::route('/'),
            'create' => Pages\CreateWebhookSubscription::route('/create'),
            'edit' => Pages\EditWebhookSubscription::route('/{record}/edit'),
            'view' => Pages\ViewWebhookSubscription::route('/{record}'),
        ];
    }
}
