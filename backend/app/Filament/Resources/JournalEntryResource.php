<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Filament\Resources\JournalEntryResource\Pages;
use App\Models\LedgerAccount;
use App\Models\Tenant;
use App\Services\Ledger\DoubleEntryLedgerService;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables\Columns\SelectColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

class JournalEntryResource extends Resource
{
    protected static ?string $model = null;

    protected static ?string $navigationIcon = 'heroicon-o-document-text';

    protected static ?string $navigationGroup = 'Financial Accounting';

    protected static ?int $navigationSort = 3;

    public static function canViewAny(): bool
    {
        return Gate::allows('viewAny', DoubleEntryLedgerService::class);
    }

    public static function canCreate(): bool
    {
        return Gate::allows('create', DoubleEntryLedgerService::class);
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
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
                    ->required(),

                Select::make('reference_type')
                    ->label('Reference Type')
                    ->options([
                        'invoice_issuance' => 'Invoice Issuance',
                        'manual_journal' => 'Manual Journal Entry',
                        'payment_settlement' => 'Payment Settlement',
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
                    ->decimal(2),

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
                        return \App\Models\LedgerEntry::select('journal_entry_id', DB::raw('CONCAT(journal_entry_id, \' - \', description) as display'))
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
                    ->copyable(),

                SelectColumn::make('debit_account_code')
                    ->label('Debit Account')
                    ->options(
                        LedgerAccount::pluck('name', 'code')
                            ->toArray()
                    )
                    ->sortable(),

                SelectColumn::make('credit_account_code')
                    ->label('Credit Account')
                    ->options(
                        LedgerAccount::pluck('name', 'code')
                            ->toArray()
                    )->sortable(),

                TextColumn::make('amount_bdt')
                    ->label('Amount BDT')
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
                Tables\Filters\SelectFilter::make('reference_type')
                    ->label('Reference Type')
                    ->options([
                        'invoice_issuance' => 'Invoice Issuance',
                        'manual_journal' => 'Manual Journal Entry',
                        'payment_settlement' => 'Payment Settlement',
                        'reversing_entry' => 'Reversing Entry',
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
                Tables\Actions\Action::make('createEntry')
                    ->label('Create Journal Entry')
                    ->icon('heroicon-o-plus')
                    ->color('success')
                    ->action(function (JournalEntryResource $livewire, array $data): string {
                        $ledgerService = app(DoubleEntryLedgerService::class);

                        try {
                            $journalId = $ledgerService->recordJournalEntry(
                                tenantId: $data['tenant_id'] ?? 1,
                                referenceType: $data['reference_type'],
                                referenceId: $data['invoice_id'] ?? Str::uuid()->toString(),
                                debitAccountCode: $data['debit_account_code'],
                                creditAccountCode: $data['credit_account_code'],
                                amountBdt: (float) $data['amount_bdt'],
                                description: $data['description'],
                                subscriberId: $data['subscriber_id'],
                                invoiceId: $data['invoice_id'],
                                paymentId: $data['payment_id']
                            );

                            Notification::make()
                                ->title('Journal Entry Created')
                                ->body("Journal entry created successfully. Journal ID: {$journalId}")
                                ->success()
                                ->send();

                            return \Livewire::redirect(
                                'app.filament.resources.ledger-entry-resource.pages.list-ledger-entries'
                            );
                        } catch (\Exception $e) {
                            Notification::make()
                                ->title('Error')
                                ->body('Failed to create journal entry: '.$e->getMessage())
                                ->danger()
                                ->send();

                            return null;
                        }
                    }),

                Tables\Actions\Action::make('reconcile')
                    ->label('Reconcile Ledger')
                    ->icon('heroicon-o-refresh')
                    ->color('primary')
                    ->action(function (): array {
                        $ledgerService = app(DoubleEntryLedgerService::class);
                        $report = $ledgerService->reconcileLedger();

                        Notification::make()
                            ->title('Ledger Reconciliation')
                            ->body(
                                'Balance: '.($report['is_balanced'] ? 'Yes' : 'No')."\n".
                                'Total Debits: '.number_format($report['total_debit_bdt'], 2)." BDT\n".
                                'Total Credits: '.number_format($report['total_credit_bdt'], 2)." BDT\n".
                                'Imbalanced Journals: '.$report['imbalanced_count']
                            )
                            ->info()
                            ->send();

                        return $report;
                    }),

                Tables\Actions\Action::make('closePeriod')
                    ->label('Close Period')
                    ->icon('heroicon-o-calendar-x')
                    ->color('info')
                    ->action(function (): array {
                        $ledgerService = app(DoubleEntryLedgerService::class);
                        $report = $ledgerService->reconcileLedger();

                        // Check if period can be closed (no imbalanced journals)
                        if (! $report['is_balanced']) {
                            Notification::make()
                                ->title('Period Cannot Be Closed')
                                ->body('Ledger has '.$report['imbalanced_count'].' imbalanced journal entries. Reconcile first.')
                                ->danger()
                                ->send();

                            return $report;
                        }

                        // Period closing: create a summary journal entry
                        $journalId = (string) Str::uuid();

                        // CR Retained Earnings for total debit, DR for total credit
                        // This is a simplified closing entry
                        $retainedEarningsAccount = LedgerAccount::where('code', '4999')->first();

                        if (! $retainedEarningsAccount) {
                            // Create retained earnings account if not exists
                            $retainedEarningsAccount = LedgerAccount::create([
                                'code' => '4999',
                                'name' => 'Retained Earnings',
                                'type' => 'equity',
                                'normal_balance' => 'credit',
                                'is_active' => true,
                            ]);
                        }

                        // DR: Revenue accounts (close revenue to retained earnings)
                        // CR: Retained Earnings
                        // This is a simplified approach - in production would iterate all revenue accounts
                        $revenueAccounts = LedgerAccount::where('type', 'revenue')->get();

                        foreach ($revenueAccounts as $revAccount) {
                            $balance = DB::table('ledger_entries')
                                ->where('account_id', $revAccount->id)
                                ->where('debit_bdt', '>', 0)
                                ->sum('debit_bdt')
                                - DB::table('ledger_entries')
                                    ->where('account_id', $revAccount->id)
                                    ->where('credit_bdt', '>', 0)
                                    ->sum('credit_bdt');

                            if ($balance != 0) {
                                LedgerEntry::create([
                                    'journal_entry_id' => $journalId,
                                    'account_id' => $revAccount->id,
                                    'debit_bdt' => 0.00,
                                    'credit_bdt' => abs($balance),
                                    'description' => "Close revenue account {$revAccount->code} for period",
                                    'posted_at' => now(),
                                ]);

                                LedgerEntry::create([
                                    'journal_entry_id' => $journalId,
                                    'account_id' => $retainedEarningsAccount->id,
                                    'debit_bdt' => abs($balance),
                                    'credit_bdt' => 0.00,
                                    'description' => "Close revenue to retained earnings: {$revAccount->code}",
                                    'posted_at' => now(),
                                ]);
                            }
                        }

                        // DR: Expense accounts (close expenses to retained earnings)
                        $expenseAccounts = LedgerAccount::where('type', 'expense')->get();

                        foreach ($expenseAccounts as $expAccount) {
                            $balance = DB::table('ledger_entries')
                                ->where('account_id', $expAccount->id)
                                ->where('debit_bdt', '>', 0)
                                ->sum('debit_bdt')
                                - DB::table('ledger_entries')
                                    ->where('account_id', $expAccount->id)
                                    ->where('credit_bdt', '>', 0)
                                    ->sum('credit_bdt');

                            if ($balance != 0) {
                                LedgerEntry::create([
                                    'journal_entry_id' => $journalId,
                                    'account_id' => $expAccount->id,
                                    'debit_bdt' => abs($balance),
                                    'credit_bdt' => 0.00,
                                    'description' => "Close expense account {$expAccount->code} for period",
                                    'posted_at' => now(),
                                ]);

                                LedgerEntry::create([
                                    'journal_entry_id' => $journalId,
                                    'account_id' => $retainedEarningsAccount->id,
                                    'debit_bdt' => 0.00,
                                    'credit_bdt' => abs($balance),
                                    'description' => "Close expense to retained earnings: {$expAccount->code}",
                                    'posted_at' => now(),
                                ]);
                            }
                        }

                        // DR: Retained Earnings (for net profit/loss)
                        // CR: Summary
                        $netBalance = DB::table('ledger_entries')
                            ->where('journal_entry_id', $journalId)
                            ->selectRaw('SUM(debit_bdt) as total_debit, SUM(credit_bdt) as total_credit')
                            ->first();

                        $netDebit = (float) ($netBalance->total_debit ?? 0);
                        $netCredit = (float) ($netBalance->total_credit ?? 0);

                        // Clear the temporary entries and add net result
                        LedgerEntry::create([
                            'journal_entry_id' => $journalId,
                            'account_id' => $retainedEarningsAccount->id,
                            'debit_bdt' => $netDebit,
                            'credit_bdt' => $netCredit,
                            'description' => "Period close net result: debit={$netDebit}, credit={$netCredit}",
                            'posted_at' => now(),
                        ]);

                        Notification::make()
                            ->title('Period Closed')
                            ->body("Period closed successfully. Journal ID: {$journalId}")
                            ->success()
                            ->send();

                        return $ledgerService->reconcileLedger();
                    }),

                Tables\Actions\Action::make('generateP&L')
                    ->label('Generate P&L')
                    ->icon('heroicon-o-chart-line')
                    ->color('success')
                    ->action(function (): array {
                        $ledgerService = app(DoubleEntryLedgerService::class);
                        $report = $ledgerService->reconcileLedger();

                        // Generate P&L from trial balance
                        $pnl = [
                            'revenue' => 0.00,
                            'expenses' => 0.00,
                            'net_profit' => 0.00,
                        ];

                        // Get revenue accounts from trial balance
                        $trialBalance = $report['trial_balance'] ?? collect();

                        foreach ($trialBalance as $entry) {
                            if ($entry['type'] === 'revenue') {
                                $pnl['revenue'] += $entry['total_credit'] ?? 0;
                                $pnl['revenue'] -= $entry['total_debit'] ?? 0;
                            }
                            if ($entry['type'] === 'expense') {
                                $pnl['expenses'] += $entry['total_debit'] ?? 0;
                                $pnl['expenses'] -= $entry['total_credit'] ?? 0;
                            }
                        }

                        $pnl['net_profit'] = $pnl['revenue'] - $pnl['expenses'];

                        Notification::make()
                            ->title('P&L Statement')
                            ->body(
                                'Revenue: '.number_format($pnl['revenue'], 2)." BDT\n".
                                'Expenses: '.number_format($pnl['expenses'], 2)." BDT\n".
                                'Net Profit: '.number_format($pnl['net_profit'], 2).' BDT'
                            )
                            ->success()
                            ->send();

                        return $pnl;
                    }),

                Tables\Actions\Action::make('generateBalanceSheet')
                    ->label('Generate Balance Sheet')
                    ->icon('heroicon-o-square')
                    ->color('primary')
                    ->action(function (): array {
                        $ledgerService = app(DoubleEntryLedgerService::class);
                        $report = $ledgerService->reconcileLedger();

                        // Generate Balance Sheet from trial balance
                        $bs = [
                            'assets' => 0.00,
                            'liabilities' => 0.00,
                            'equity' => 0.00,
                        ];

                        $trialBalance = $report['trial_balance'] ?? collect();

                        foreach ($trialBalance as $entry) {
                            $code = $entry['code'] ?? '';
                            $normalBalance = $entry['normal_balance'] ?? 'debit';
                            $totalCredit = $entry['total_credit'] ?? 0;
                            $totalDebit = $entry['total_debit'] ?? 0;

                            if (str_starts_with($code, '1')) {
                                // Asset accounts (normal balance: debit)
                                if ($normalBalance === 'debit') {
                                    $bs['assets'] += $totalDebit - $totalCredit;
                                } else {
                                    $bs['assets'] += $totalCredit - $totalDebit;
                                }
                            }
                            if (str_starts_with($code, '2')) {
                                // Liability accounts (normal balance: credit)
                                if ($normalBalance === 'credit') {
                                    $bs['liabilities'] += $totalCredit - $totalDebit;
                                } else {
                                    $bs['liabilities'] += $totalDebit - $totalCredit;
                                }
                            }
                            if (str_starts_with($code, '3') || str_starts_with($code, '49')) {
                                // Equity accounts (normal balance: credit)
                                if ($normalBalance === 'credit') {
                                    $bs['equity'] += $totalCredit - $totalDebit;
                                } else {
                                    $bs['equity'] += $totalDebit - $totalCredit;
                                }
                            }
                        }

                        // Basic check: Assets = Liabilities + Equity
                        $bsDifference = $bs['assets'] - ($bs['liabilities'] + $bs['equity']);

                        Notification::make()
                            ->title('Balance Sheet')
                            ->body(
                                'Assets: '.number_format($bs['assets'], 2)." BDT\n".
                                'Liabilities: '.number_format($bs['liabilities'], 2)." BDT\n".
                                'Equity: '.number_format($bs['equity'], 2)." BDT\n".
                                'Difference: '.number_format($bsDifference, 2).' BDT'
                            )
                            ->info()
                            ->send();

                        return $bs;
                    }),

                Tables\Actions\Action::make('generateCashFlow')
                    ->label('Generate Cash Flow')
                    ->icon('heroicon-o-flame')
                    ->color('info')
                    ->action(function (): array {
                        $ledgerService = app(DoubleEntryLedgerService::class);
                        $report = $ledgerService->reconcileLedger();

                        // Generate Cash Flow from ledger entries
                        $cf = [
                            'operating' => 0.00,
                            'investing' => 0.00,
                            'financing' => 0.00,
                        ];

                        // Simplified: look at cash flow related entries
                        $cashAccount = LedgerAccount::where('code', '1010')->first();

                        if ($cashAccount) {
                            $cashEntries = DB::table('ledger_entries')
                                ->where('account_id', $cashAccount->id)
                                ->where('posted_at', '>=', now()->subMonth())
                                ->get();

                            foreach ($cashEntries as $entry) {
                                if ($entry->debit_bdt > 0) {
                                    $cf['operating'] += $entry->debit_bdt;
                                }
                                if ($entry->credit_bdt > 0) {
                                    $cf['operating'] -= $entry->credit_bdt;
                                }
                            }
                        }

                        Notification::make()
                            ->title('Cash Flow')
                            ->body(
                                'Operating: '.number_format($cf['operating'], 2)." BDT\n".
                                'Investing: '.number_format($cf['investing'], 2)." BDT\n".
                                'Financing: '.number_format($cf['financing'], 2).' BDT'
                            )
                            ->info()
                            ->send();

                        return $cf;
                    }),

                Tables\Actions\DeleteAction::make(),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    //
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
            'index' => Pages\ListJournalEntries::route('/'),
        ];
    }
}
