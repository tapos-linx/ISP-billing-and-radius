<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Filament\Resources\JournalEntryResource\Pages;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\Tenant;
use App\Services\Ledger\DoubleEntryLedgerService;
use App\Services\Rbac\RbacService;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables\Actions\Action;
use Filament\Tables\Actions\BulkActionGroup;
use Filament\Tables\Actions\DeleteAction;
use Filament\Tables\Columns\SelectColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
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

    /**
     * Fail-closed tenant resolution with zero hardcoded fallback.
     */
    private static function resolveStrictTenantId(mixed $requestedTenantId = null): int
    {
        $user = auth()->user();
        $filamentTenant = function_exists('filament') ? filament()->getTenant() : null;
        $raw = $requestedTenantId ?? request()->query('tenant_id') ?? request()->input('tenant_id');
        $explicit = is_numeric($raw) ? (int) $raw : null;

        if ($user === null) {
            abort(403, 'Authentication required.');
        }

        $isSuperAdmin = app(RbacService::class)->normalizeRole($user->role) === RbacService::ROLE_SUPER_ADMIN;
        if (! $isSuperAdmin) {
            if ($user->tenant_id === null) {
                abort(403, 'Tenant context is required.');
            }
            if ($explicit !== null && $explicit !== (int) $user->tenant_id) {
                abort(403, 'Cross-tenant access denied.');
            }

            return (int) $user->tenant_id;
        }

        $resolved = $explicit
            ?? ($filamentTenant !== null ? (int) $filamentTenant->getKey() : null)
            ?? ($user->tenant_id !== null ? (int) $user->tenant_id : null);

        if ($resolved === null || $resolved <= 0) {
            abort(403, 'Tenant context is required.');
        }

        return $resolved;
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
                    ->prefix('৳')
                    ->required()
                    ->step(0.01)
                    ->numeric(),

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
                SelectFilter::make('reference_type')
                    ->label('Reference Type')
                    ->options([
                        'invoice_issuance' => 'Invoice Issuance',
                        'manual_journal' => 'Manual Journal Entry',
                        'payment_settlement' => 'Payment Settlement',
                        'reversing_entry' => 'Reversing Entry',
                    ]),
                SelectFilter::make('tenant_id')
                    ->label('Tenant')
                    ->options(
                        Tenant::pluck('name', 'id')
                            ->toArray()
                    ),
                SelectFilter::make('posted_at')
                    ->label('Posted At')
                    ->options([
                        'today' => 'Today',
                        'yesterday' => 'Yesterday',
                        'this_week' => 'This Week',
                        'this_month' => 'This Month',
                        'last_month' => 'Last Month',
                    ]),
            ])
            ->actions([
                Action::make('createEntry')
                    ->label('Create Journal Entry')
                    ->icon('heroicon-o-plus')
                    ->color('success')
                    ->action(function (JournalEntryResource $livewire, array $data): string {
                        $ledgerService = app(DoubleEntryLedgerService::class);

                        try {
                            $journalId = $ledgerService->recordJournalEntry(
                                tenantId: self::resolveStrictTenantId($data['tenant_id'] ?? null),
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

                            return (string) route('filament.admin.resources.ledger-entries.index');
                        } catch (\Exception $e) {
                            Notification::make()
                                ->title('Error')
                                ->body('Failed to create journal entry: '.$e->getMessage())
                                ->danger()
                                ->send();

                            return (string) route('filament.admin.resources.ledger-entries.index');
                        }
                    }),

                Action::make('reconcile')
                    ->label('Reconcile Ledger')
                    ->icon('heroicon-o-arrow-path')
                    ->color('primary')
                    ->action(function (): string {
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

                        return (string) json_encode($report, JSON_THROW_ON_ERROR);
                    }),

                Action::make('closePeriod')
                    ->label('Close Period')
                    ->icon('heroicon-o-calendar-days')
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

                Action::make('generateP&L')
                    ->label('Generate P&L')
                    ->icon('heroicon-o-chart-bar')
                    ->color('success')
                    ->action(function (): array {
                        $ledgerService = app(DoubleEntryLedgerService::class);
                        $tenantId = self::resolveStrictTenantId();
                        $pnl = $ledgerService->getProfitAndLoss($tenantId);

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

                Action::make('generateBalanceSheet')
                    ->label('Generate Balance Sheet')
                    ->icon('heroicon-o-stop')
                    ->color('primary')
                    ->action(function (): array {
                        $ledgerService = app(DoubleEntryLedgerService::class);
                        $tenantId = self::resolveStrictTenantId();
                        $bs = $ledgerService->getBalanceSheet($tenantId);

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

                Action::make('generateCashFlow')
                    ->label('Generate Cash Flow')
                    ->icon('heroicon-o-fire')
                    ->color('info')
                    ->action(function (): array {
                        $ledgerService = app(DoubleEntryLedgerService::class);
                        $tenantId = self::resolveStrictTenantId();
                        $cf = $ledgerService->getCashFlow($tenantId);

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

                Action::make('generateARAging')
                    ->label('AR Aging Report')
                    ->icon('heroicon-o-clock')
                    ->color('success')
                    ->action(function (): array {
                        $ledgerService = app(DoubleEntryLedgerService::class);
                        $tenantId = self::resolveStrictTenantId();
                        $report = $ledgerService->getArAging($tenantId);

                        Notification::make()
                            ->title('AR Aging Report')
                            ->body(
                                'Current: '.number_format($report['current'], 2)." BDT\n".
                                '1-30 days: '.number_format($report['days_1_30'], 2)." BDT\n".
                                '31-60 days: '.number_format($report['days_31_60'], 2)." BDT\n".
                                '61-90 days: '.number_format($report['days_61_90'], 2)." BDT\n".
                                'Over 90 days: '.number_format($report['over_90'], 2)." BDT\n".
                                'Total Outstanding: '.number_format($report['total_outstanding'], 2).' BDT'
                            )
                            ->success()
                            ->send();

                        return $report;
                    }),

                Action::make('generateAPAging')
                    ->label('AP Aging Report')
                    ->icon('heroicon-o-clock')
                    ->color('warning')
                    ->action(function (): array {
                        $ledgerService = app(DoubleEntryLedgerService::class);
                        $tenantId = self::resolveStrictTenantId();
                        $report = $ledgerService->getApAging($tenantId);

                        Notification::make()
                            ->title('AP Aging Report')
                            ->body(
                                'Current: '.number_format($report['current'], 2)." BDT\n".
                                '1-30 days: '.number_format($report['days_1_30'], 2)." BDT\n".
                                '31-60 days: '.number_format($report['days_31_60'], 2)." BDT\n".
                                '61-90 days: '.number_format($report['days_61_90'], 2)." BDT\n".
                                'Over 90 days: '.number_format($report['over_90'], 2)." BDT\n".
                                'Total Outstanding: '.number_format($report['total_outstanding'], 2).' BDT'
                            )
                            ->warning()
                            ->send();

                        return $report;
                    }),

                DeleteAction::make(),
            ])
            ->bulkActions([
                BulkActionGroup::make([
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
