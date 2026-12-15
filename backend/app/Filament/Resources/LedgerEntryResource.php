<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Filament\Resources\LedgerEntryResource\Pages;
use App\Models\LedgerEntry;
use App\Models\Tenant;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

class LedgerEntryResource extends Resource
{
    protected static ?string $model = LedgerEntry::class;

    protected static ?string $navigationIcon = 'heroicon-o-history';

    protected static ?string $navigationGroup = 'Financial Accounting';

    protected static ?int $navigationSort = 2;

    public static function canViewAny(): bool
    {
        return Gate::allows('viewAny', LedgerEntry::class);
    }

    public static function canCreate(): bool
    {
        return Gate::allows('create', LedgerEntry::class);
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
        return Gate::allows('deleteAny', LedgerEntry::class);
    }

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                //
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('journal_entry_id')
                    ->label('Journal ID')
                    ->sortable()
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->copyable(),

                TextColumn::make('account.code')
                    ->label('Account Code')
                    ->sortable()
                    ->searchable(),

                TextColumn::make('account.name')
                    ->label('Account Name')
                    ->sortable(),

                TextColumn::make('debit_bdt')
                    ->label('Debit BDT')
                    ->money('BDT')
                    ->sortable(),

                TextColumn::make('credit_bdt')
                    ->label('Credit BDT')
                    ->money('BDT')
                    ->sortable(),

                TextColumn::make('description')
                    ->label('Description')
                    ->sortable()
                    ->searchable(),

                TextColumn::make('tenant.name')
                    ->label('Tenant')
                    ->sortable()
                    ->searchable(),

                TextColumn::make('posted_at')
                    ->label('Posted At')
                    ->dateTime('M j, Y H:i')
                    ->sortable(),

                TextColumn::make('invoice.invoice_id')
                    ->label('Invoice ID')
                    ->sortable(),

                TextColumn::make('payment.payment_id')
                    ->label('Payment ID')
                    ->sortable(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('account.type')
                    ->label('Account Type')
                    ->options([
                        'asset' => 'Asset',
                        'liability' => 'Liability',
                        'revenue' => 'Revenue',
                        'expense' => 'Expense',
                    ]),
                Tables\Filters\SelectFilter::make('tenant_id')
                    ->label('Tenant')
                    ->options(
                        Tenant::pluck('name', 'id')
                            ->toArray()
                    ),
                Tables\Filters\SelectFilter::make('posted_at')
                    ->label('Posted At')
                    ->dates(),
            ])
            ->actions([
                Tables\Actions\Action::make('viewDetails')
                    ->label('Details')
                    ->icon('heroicon-o-eye')
                    ->color('primary')
                    ->action(function (LedgerEntry $record) {
                        Notification::make()
                            ->title('Journal Entry Details')
                            ->body("Journal: {$record->journal_entry_id}\\nAccount: {$record->account->code}\\nType: {$record->account->type}\\nDebit: {$record->debit_bdt}\\nCredit: {$record->credit_bdt}\\nDescription: {$record->description}")
                            ->info()
                            ->send();
                    }),

                Tables\Actions\Action::make('reverseEntry')
                    ->label('Reverse Entry')
                    ->icon('heroicon-o-arrow-counterclockwise')
                    ->color('warning')
                    ->action(function (LedgerEntry $record): string {
                        return 'reversed';
                    }),

                Tables\Actions\EditAction::make(),
                Tables\Actions\DeleteAction::make(),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\DeleteBulkAction::make(),
                ]),
            ])
            ->defaultSort('posted_at', 'desc');
    }

    public static function getRelations(): array
    {
        return [];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListLedgerEntries::route('/'),
        ];
    }
}
