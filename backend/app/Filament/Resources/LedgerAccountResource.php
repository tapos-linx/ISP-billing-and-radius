<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Filament\Resources\LedgerAccountResource\Pages;
use App\Models\LedgerAccount;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Columns\BadgeColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

class LedgerAccountResource extends Resource
{
    protected static ?string $model = LedgerAccount::class;

    protected static ?string $navigationIcon = 'heroicon-o-banknotes';

    protected static ?string $navigationGroup = 'Financial Accounting';

    protected static ?int $navigationSort = 1;

    public static function canViewAny(): bool
    {
        return Gate::allows('viewAny', LedgerAccount::class);
    }

    public static function canCreate(): bool
    {
        return Gate::allows('create', LedgerAccount::class);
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
        return Gate::allows('deleteAny', LedgerAccount::class);
    }

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Select::make('type')
                    ->label('Account Type')
                    ->options([
                        'asset' => 'Asset',
                        'liability' => 'Liability',
                        'revenue' => 'Revenue',
                        'expense' => 'Expense',
                    ])
                    ->required(),

                TextInput::make('code')
                    ->label('Account Code')
                    ->maxLength(20)
                    ->unique(ignoreRecord: true)
                    ->required()
                    ->placeholder('e.g., 1100, 1010, 4000'),

                TextInput::make('name')
                    ->label('Account Name')
                    ->required()
                    ->maxLength(191),

                Select::make('normal_balance')
                    ->label('Normal Balance')
                    ->options([
                        'debit' => 'Debit',
                        'credit' => 'Credit',
                    ])
                    ->required(),

                Toggle::make('is_active')
                    ->label('Active')
                    ->default(true),

                TextInput::make('opening_balance_bdt')
                    ->label('Opening Balance BDT')
                    ->numeric()
                    ->prefix('৳')
                    ->decimal(2)
                    ->default(0.00),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('code')
                    ->label('Code')
                    ->sortable()
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('name')
                    ->label('Name')
                    ->sortable()
                    ->searchable(),

                BadgeColumn::make('type')
                    ->label('Type')
                    ->colors([
                        'success' => 'asset',
                        'primary' => 'liability',
                        'warning' => 'revenue',
                        'danger' => 'expense',
                    ])
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        'asset' => 'Asset',
                        'liability' => 'Liability',
                        'revenue' => 'Revenue',
                        'expense' => 'Expense',
                        default => ucfirst($state),
                    }),

                BadgeColumn::make('normal_balance')
                    ->label('Normal Balance')
                    ->colors([
                        'success' => 'debit',
                        'danger' => 'credit',
                    ])
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        'debit' => 'Debit',
                        'credit' => 'Credit',
                        default => ucfirst($state),
                    }),

                TextColumn::make('is_active')
                    ->label('Status')
                    ->badge()
                    ->boolean(),

                TextColumn::make('opening_balance_bdt')
                    ->label('Opening Balance')
                    ->money('BDT')
                    ->sortable(),

                TextColumn::make('created_at')
                    ->label('Created')
                    ->dateTime('M j, Y')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('type')
                    ->label('Type')
                    ->options([
                        'asset' => 'Asset',
                        'liability' => 'Liability',
                        'revenue' => 'Revenue',
                        'expense' => 'Expense',
                    ]),
                Tables\Filters\SelectFilter::make('normal_balance')
                    ->label('Normal Balance')
                    ->options([
                        'debit' => 'Debit',
                        'credit' => 'Credit',
                    ]),
                Tables\Filters\SelectFilter::make('is_active')
                    ->label('Active')
                    ->boolean(),
            ])
            ->actions([
                Action::make('viewEntries')
                    ->label('View Journal Entries')
                    ->icon('heroicon-o-document-text')
                    ->color('primary')
                    ->action(function (LedgerAccount $record) {
                        // Navigate to ledger entries for this account
                        // This would typically redirect or show a modal
                        Notification::make()
                            ->title('View Journal Entries')
                            ->body("Showing entries for account {$record->code}: {$record->name}")
                            ->info()
                            ->send();
                    }),

                Action::make('toggleActive')
                    ->label('Toggle Active')
                    ->icon('heroicon-o-arrow-path')
                    ->color('warning')
                    ->action(function (LedgerAccount $record): void {
                        $record->toggleActive();
                        Notification::make()
                            ->title('Account '.($record->is_active ? 'Activated' : 'Deactivated'))
                            ->body("Account {$record->code}: {$record->name} is now ".($record->is_active ? 'active' : 'inactive').'.')
                            ->success()
                            ->send();
                    }),

                Tables\Actions\EditAction::make(),
                Tables\Actions\DeleteAction::make(),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\BulkAction::make('toggleActive')
                        ->label('Toggle Active')
                        ->icon('heroicon-o-arrow-path')
                        ->color('warning')
                        ->action(function ($records) {
                            foreach ($records as $record) {
                                $record->toggleActive();
                            }
                            Notification::make()
                                ->title('Bulk Updated')
                                ->body(count($records).' accounts have been toggled.')
                                ->success()
                                ->send();
                        }),

                    Tables\Actions\BulkAction::make('viewEntries')
                        ->label('View All Entries')
                        ->icon('heroicon-o-document-text')
                        ->color('info')
                        ->action(function ($records) {
                            $journalIds = LedgerEntry::whereIn('account_id', $records->pluck('id'))
                                ->distinct('journal_entry_id')
                                ->pluck('journal_entry_id');
                            Notification::make()
                                ->title('Journal Entries')
                                ->body(count($journalIds).' unique journal entries found across selected accounts')
                                ->info()
                                ->send();
                        }),

                    Tables\Actions\DeleteBulkAction::make(),
                ]),
            ])
            ->defaultSort('code', 'asc');
    }

    public static function getRelations(): array
    {
        return [];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListLedgerAccounts::route('/'),
            'create' => Pages\CreateLedgerAccount::route('/create'),
            'edit' => Pages\EditLedgerAccount::route('/{record}/edit'),
        ];
    }
}
