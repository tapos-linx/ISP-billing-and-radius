<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Filament\Resources\LedgerEntryResource\Pages;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\Tenant;
use App\Services\Ledger\DoubleEntryLedgerService;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables\Actions\Action;
use Filament\Tables\Actions\BulkActionGroup;
use Filament\Tables\Actions\DeleteAction;
use Filament\Tables\Actions\DeleteBulkAction;
use Filament\Tables\Actions\EditAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

class LedgerEntryResource extends Resource
{
    protected static ?string $model = LedgerEntry::class;

    protected static ?string $navigationIcon = 'heroicon-o-clock';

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
                Select::make('tenant_id')
                    ->label('Tenant')
                    ->options(
                        Tenant::pluck('name', 'id')
                            ->toArray()
                    )
                    ->searchable()
                    ->required(),

                Select::make('reference_type')
                    ->label('Reference Type')
                    ->options([
                        'manual_journal' => 'Manual Journal Entry',
                        'reversing_entry' => 'Reversing Entry',
                    ])
                    ->required(),

                Select::make('debit_account_code')
                    ->label('Debit Account')
                    ->options(
                        LedgerAccount::pluck('name', 'code')
                            ->toArray()
                    )
                    ->searchable()
                    ->required(),

                Select::make('credit_account_code')
                    ->label('Credit Account')
                    ->options(
                        LedgerAccount::pluck('name', 'code')
                            ->toArray()
                    )
                    ->searchable()
                    ->required(),

                TextInput::make('amount_bdt')
                    ->label('Amount BDT')
                    ->numeric()
                    ->prefix('৳')
                    ->required()
                    ->step('0.01'),

                TextInput::make('description')
                    ->label('Description')
                    ->required()
                    ->maxLength(191),

                Select::make('subscriber_id')
                    ->label('Subscriber ID')
                    ->searchable(),

                Select::make('invoice_id')
                    ->label('Invoice ID')
                    ->searchable()
                    ->placeholder('Optional - for invoice-related entries'),

                Select::make('payment_id')
                    ->label('Payment ID')
                    ->searchable()
                    ->placeholder('Optional - for payment-related entries'),

                Select::make('reversal_of')
                    ->label('Reverse Original Journal')
                    ->options(function (?callable $getOptionsFromCachedData = null): array {
                        return LedgerEntry::select('journal_entry_id', DB::raw('CONCAT(journal_entry_id, \' - \', description) as display'))
                            ->whereNotNull('description')
                            ->distinct()
                            ->pluck('display', 'journal_entry_id')
                            ->toArray();
                    })
                    ->placeholder('Select journal to reverse')
                    ->visible(fn (string $state): bool => $state === 'reversing_entry'),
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
                SelectFilter::make('account.type')
                    ->label('Account Type')
                    ->options([
                        'asset' => 'Asset',
                        'liability' => 'Liability',
                        'revenue' => 'Revenue',
                        'expense' => 'Expense',
                    ]),
                SelectFilter::make('tenant_id')
                    ->label('Tenant')
                    ->options(
                        Tenant::pluck('name', 'id')
                            ->toArray()
                    ),
                SelectFilter::make('posted_at')
                    ->label('Posted At'),

            ])
            ->actions([
                Action::make('viewDetails')
                    ->label('Details')
                    ->icon('heroicon-o-eye')
                    ->color('primary')
                    ->action(function (LedgerEntry $record): void {
                        /** @var LedgerAccount|null $account */
                        $account = $record->account;
                        Notification::make()
                            ->title('Journal Entry Details')
                            ->body("Journal: {$record->journal_entry_id}\nAccount: ".($account->code ?? 'N/A')."\nType: ".($account->type ?? 'N/A')."\nDebit: {$record->debit_bdt}\nCredit: {$record->credit_bdt}\nDescription: {$record->description}")
                            ->info()
                            ->send();
                    }),

                Action::make('reverseEntry')
                    ->label('Reverse Entry')
                    ->icon('heroicon-o-arrow-uturn-left')
                    ->color('warning')
                    ->action(function (LedgerEntry $record) {
                        $ledgerService = app(DoubleEntryLedgerService::class);
                        $tenantId = (int) $record->tenant_id;
                        abort_if($tenantId <= 0, 403, 'Ledger entry is missing a valid tenant_id.');

                        try {
                            $journalId = $ledgerService->recordJournalEntry(
                                tenantId: $tenantId,
                                referenceType: 'reversing_entry',
                                referenceId: (string) ($record->journal_entry_id ?? Str::uuid()->toString()),
                                debitAccountCode: $record->credit_account_code ?? '1100',
                                creditAccountCode: $record->debit_account_code ?? '4000',
                                amountBdt: $record->debit_bdt + $record->credit_bdt,
                                description: "Reversal of journal {$record->journal_entry_id}",
                                subscriberId: $record->subscriber_id,
                                invoiceId: $record->invoice_id,
                                paymentId: $record->payment_id,
                            );

                            Notification::make()
                                ->title('Entry Reversed')
                                ->body("Journal entry {$record->journal_entry_id} has been reversed. New journal ID: {$journalId}")
                                ->success()
                                ->send();

                            return redirect()->to(static::getUrl('index'));
                        } catch (\Exception $e) {
                            Notification::make()
                                ->title('Error')
                                ->body('Failed to reverse journal entry: '.$e->getMessage())
                                ->danger()
                                ->send();

                            return redirect()->to(static::getUrl('index'));
                        }
                    }),

                EditAction::make(),
                DeleteAction::make(),
            ])
            ->bulkActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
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
