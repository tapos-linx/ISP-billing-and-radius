<?php

declare(strict_types=1);

namespace App\Filament\BankReconciliation;

use App\Filament\Resources\BankStatementLineResource;
use App\Models\BankStatement;
use App\Models\BankStatementLine;
use App\Services\Billing\BankReconciliationService;
use App\Services\Rbac\RbacService;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Tables\Actions\Action as TableAction;
use Filament\Tables\Actions\BulkAction;
use Filament\Tables\Actions\BulkActionGroup;
use Filament\Tables\Columns\BadgeColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/**
 * P0-10: Bank & Payment Reconciliation Page
 *
 * Features:
 * - CSV import for bank statements (bKash, Nagad, SSLCommerz, bank transfer, cash, reseller)
 * - Duplicate transaction detection with idempotency guard
 * - Partial match handling with approval workflow
 * - Manual match fallback for unmatched amounts
 * - Sandboxed gateway integrations
 * - Reconciliation status tracking
 */
class BankReconciliationPage extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-banknotes';

    protected static ?string $navigationGroup = 'Financial Accounting';

    protected static ?int $navigationSort = 3;

    protected static ?string $title = 'Bank & Payment Reconciliation';

    /**
     * Fail-closed role and tenant access gate.
     */
    public static function canAccess(): bool
    {
        $user = auth()->user();
        if ($user === null) {
            return false;
        }

        $rbac = app(RbacService::class);
        $role = $rbac->normalizeRole($user->role);

        if ($role === RbacService::ROLE_SUPER_ADMIN) {
            return true;
        }

        if (! in_array($role, [
            RbacService::ROLE_TENANT_ADMIN,
            RbacService::ROLE_BILLING_AUDITOR,
            RbacService::ROLE_BILLING_CLERK,
        ], true)) {
            return false;
        }

        return $user->tenant_id !== null;
    }

    /**
     * Strictly resolve active tenant ID without any hardcoded fallback.
     */
    public static function resolveTenantId(): int
    {
        $user = auth()->user();
        if ($user === null) {
            abort(403, 'Authentication required.');
        }

        $rbac = app(RbacService::class);
        $role = $rbac->normalizeRole($user->role);

        if ($role !== RbacService::ROLE_SUPER_ADMIN) {
            if ($user->tenant_id === null) {
                abort(403, 'Tenant context is required for bank reconciliation.');
            }

            return (int) $user->tenant_id;
        }

        $filamentTenant = function_exists('filament') ? filament()->getTenant() : null;
        if ($filamentTenant !== null) {
            return (int) $filamentTenant->getKey();
        }

        if ($user->tenant_id !== null) {
            return (int) $user->tenant_id;
        }

        abort(403, 'Tenant context is required for bank reconciliation.');
    }

    private static function defaultFormTenantId(): ?int
    {
        $user = auth()->user();
        if ($user !== null && $user->tenant_id !== null) {
            return (int) $user->tenant_id;
        }

        $filamentTenant = function_exists('filament') ? filament()->getTenant() : null;

        return $filamentTenant !== null ? (int) $filamentTenant->getKey() : null;
    }

    public function formSchema(Form $form): Form
    {
        return $form
            ->schema([
                Select::make('gateway')
                    ->label('Gateway')
                    ->required()
                    ->options([
                        'bkash' => 'bKash',
                        'nagad' => 'Nagad',
                        'sslcommerz' => 'SSLCommerz',
                        'bank_transfer' => 'Bank Transfer',
                        'cash' => 'Cash Deposit',
                        'reseller' => 'Reseller',
                    ])
                    ->reactive()
                    ->afterStateUpdated(function (?string $state, Form $form): void {
                        if ($state === 'cash') {
                            $form->fill(['import_format' => 'cash_ledger']);
                        } elseif ($state === 'reseller') {
                            $form->fill(['import_format' => 'reseller_csv']);
                        } else {
                            $form->fill(['import_format' => 'standard_csv']);
                        }
                    }),

                FileUpload::make('csv_file')
                    ->label('Bank Statement CSV File')
                    ->acceptedFileTypes(['text/csv', 'text/plain', '.csv'])
                    ->maxSize(10240), // 10MB

                Select::make('import_format')
                    ->label('Import Format')
                    ->options([
                        'standard_csv' => 'Standard CSV (date, reference, amount, description)',
                        'bkash_csv' => 'bKash CSV Format',
                        'nagad_csv' => 'Nagad CSV Format',
                        'sslcommerz_csv' => 'SSLCommerz CSV Format',
                        'cash_ledger' => 'Cash Ledger Format',
                        'reseller_csv' => 'Reseller CSV Format',
                    ])
                    ->default('standard_csv')
                    ->disabled(),

                TextInput::make('tenant_id')
                    ->label('Tenant ID')
                    ->numeric()
                    ->default(fn (): ?int => self::defaultFormTenantId())
                    ->disabled(),

                Select::make('status')
                    ->label('Initial Reconciliation Status')
                    ->options(BankStatement::statuses())
                    ->default(BankStatement::STATUS_UPLOADED),
            ]);
    }

    public function form(Form $form): Form
    {
        return $this->formSchema($form);
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordUrl(null)
            ->emptyStateHeading('No bank statements imported yet')
            ->emptyStateDescription('Upload a bank statement CSV file to begin reconciliation')
            ->columns([
                TextColumn::make('statement_id')
                    ->label('Statement ID')
                    ->searchable()
                    ->sortable()
                    ->limit(20),

                TextColumn::make('tenant.name')
                    ->label('Tenant')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('bank_name')
                    ->label('Bank Name')
                    ->sortable(),

                TextColumn::make('account_number')
                    ->label('Account Number')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('statement_date')
                    ->label('Statement Date')
                    ->date('M d, Y')
                    ->sortable(),

                TextColumn::make('total_credits_bdt')
                    ->label('Total Credits (BDT)')
                    ->money('BDT')
                    ->sortable(),

                TextColumn::make('total_debits_bdt')
                    ->label('Total Debits (BDT)')
                    ->money('BDT')
                    ->sortable(),

                TextColumn::make('lines_count')
                    ->label('Lines')
                    ->getStateUsing(fn (BankStatement $record): int => $record->lines()->count())
                    ->sortable(),

                BadgeColumn::make('reconciliation_status')
                    ->label('Reconciliation Status')
                    ->colors([
                        'primary' => BankStatement::STATUS_UPLOADED,
                        'warning' => BankStatement::STATUS_PARTIALLY_RECONCILED,
                        'success' => BankStatement::STATUS_FULLY_RECONCILED,
                    ])
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        BankStatement::STATUS_UPLOADED => 'Uploaded (pending)',
                        BankStatement::STATUS_PARTIALLY_RECONCILED => 'Partially Reconciled',
                        BankStatement::STATUS_FULLY_RECONCILED => 'Fully Reconciled',
                        default => ucfirst($state),
                    }),

                TextColumn::make('created_at')
                    ->label('Created')
                    ->dateTime('M j, Y H:i')
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('reconciliation_status')
                    ->label('Reconciliation Status')
                    ->options(BankStatement::statuses()),
                SelectFilter::make('tenant_id')
                    ->label('Tenant')
                    ->relationship('tenant', 'name'),
            ])
            ->actions([
                TableAction::make('reconcile')
                    ->label('Auto-Reconcile')
                    ->icon('heroicon-o-arrow-path')
                    ->color('primary')
                    ->action(function (array $records): void {
                        $service = app(BankReconciliationService::class);
                        $reconciled = 0;
                        foreach ($records as $record) {
                            $statement = BankStatement::withoutGlobalScopes()->find($record->getKey());
                            if ($statement !== null) {
                                $result = $service->autoReconcileStatement($statement->statement_id);
                                $reconciled += $result['reconciled'] ?? 0;
                                $this->refreshReconciliationStatus($statement);
                            }
                        }
                        Notification::make()
                            ->title('Auto-Reconciliation Complete')
                            ->body("{$reconciled} line(s) reconciled across selected statements.")
                            ->success()
                            ->send();
                    }),

                TableAction::make('manual-match')
                    ->label('Manual Match')
                    ->icon('heroicon-o-pencil')
                    ->color('warning')
                    ->action(function (array $records): void {
                        foreach ($records as $record) {
                            $this->triggerManualMatch($record);
                        }
                        Notification::make()
                            ->title('Manual Match Triggered')
                            ->body('Review pending lines for the selected statements.')
                            ->warning()
                            ->send();
                    }),

                TableAction::make('view-lines')
                    ->label('View Lines')
                    ->icon('heroicon-o-document-text')
                    ->color('secondary')
                    ->url(function (BankStatement $record): string {
                        return BankStatementLineResource::getUrl('index', ['statement' => $record->statement_id]);
                    }),
            ])
            ->bulkActions([
                BulkActionGroup::make([
                    BulkAction::make('reconcile_selected')
                        ->label('Reconcile Selected')
                        ->icon('heroicon-o-arrow-path')
                        ->color('primary')
                        ->action(function (Collection $records): void {
                            $service = app(BankReconciliationService::class);
                            $reconciled = 0;
                            foreach ($records as $record) {
                                /** @var BankStatement $record */
                                $statement = BankStatement::withoutGlobalScopes()->find($record->getKey());
                                if ($statement instanceof BankStatement) {
                                    $result = $service->autoReconcileStatement($statement->statement_id);
                                    $reconciled += $result['reconciled'] ?? 0;
                                    $this->refreshReconciliationStatus($statement);
                                }
                            }
                            Notification::make()
                                ->title('Reconciliation Batch')
                                ->body("{$reconciled} line(s) reconciled across ".count($records).' statement(s).')
                                ->success()
                                ->send();
                        }),

                    BulkAction::make('manual_match_selected')
                        ->label('Manual Match Selected')
                        ->icon('heroicon-o-pencil')
                        ->color('warning')
                        ->action(function (Collection $records): void {
                            foreach ($records as $record) {
                                $this->triggerManualMatch($record);
                            }
                            Notification::make()
                                ->title('Manual Match Batch')
                                ->body(count($records).' statement(s) require manual review.')
                                ->warning()
                                ->send();
                        }),
                ]),
            ])
            ->defaultSort('created_at', 'desc');
    }

    /**
     * Import the uploaded CSV file into a BankStatement via the service.
     */
    protected function importCsv(array $state): void
    {
        $file = $state['csv_file'] ?? null;
        if (! $file) {
            Notification::make()
                ->title('Import Failed')
                ->body('Please select a CSV file to import.')
                ->danger()
                ->send();

            return;
        }

        $gateway = $state['gateway'] ?? 'bank_transfer';
        $format = $state['import_format'] ?? 'standard_csv';
        $tenantId = self::resolveTenantId();

        $csvContent = $this->readCsvFile((string) $file);
        if ($csvContent === null || $csvContent === '') {
            Notification::make()
                ->title('Import Failed')
                ->body('Could not read the CSV file.')
                ->danger()
                ->send();

            return;
        }

        $lines = $this->parseCsv($csvContent, $format);
        if (empty($lines)) {
            Notification::make()
                ->title('Import Failed')
                ->body('No valid line items found in the CSV file.')
                ->danger()
                ->send();

            return;
        }

        // Idempotency guard: skip duplicate reference numbers
        $existingRefs = BankStatementLine::withoutGlobalScopes()
            ->whereIn('reference_number', array_column($lines, 'reference_number'))
            ->pluck('reference_number')
            ->toArray();

        $duplicateRefs = array_unique(array_filter(
            array_column($lines, 'reference_number'),
            fn ($ref) => in_array($ref, $existingRefs)
        ));

        if (! empty($duplicateRefs)) {
            Notification::make()
                ->title('Duplicate Transactions Detected')
                ->body('The following reference numbers already exist and will be skipped: '.implode(', ', $duplicateRefs).'.')
                ->warning()
                ->send();

            $lines = array_filter($lines, fn ($line) => ! in_array($line['reference_number'], $duplicateRefs));
            if (empty($lines)) {
                return;
            }
        }

        try {
            $service = app(BankReconciliationService::class);
            $statement = $service->ingestStatement(
                $tenantId,
                $gateway,
                'pending_account',
                $state['statement_date'] ?? now()->format('Y-m-d'),
                $lines
            );

            $statement->reconciliation_status = BankStatement::STATUS_UPLOADED;
            $statement->save();

            Notification::make()
                ->title('Import Successful')
                ->body("Bank statement {$statement->statement_id} imported with {$statement->lines->count()} line item(s).")
                ->success()
                ->send();
        } catch (\Throwable $e) {
            Notification::make()
                ->title('Import Failed')
                ->body('Error during import: '.$e->getMessage())
                ->danger()
                ->send();
        }
    }

    /**
     * @param  BankStatement|Collection<int, BankStatement>  $statement
     */
    protected function refreshReconciliationStatus(BankStatement|Collection $statement): void
    {
        $statements = $statement instanceof Collection ? $statement : collect([$statement]);

        foreach ($statements as $stmt) {
            $lines = $stmt->lines;
            $total = $lines->count();
            if ($total === 0) {
                continue;
            }

            $reconciled = $lines->where('match_status', 'reconciled')->count();
            $pending = $lines->whereIn('match_status', ['pending', 'unmatched'])->count();

            $stmt->reconciliation_status = $pending === 0
                ? BankStatement::STATUS_FULLY_RECONCILED
                : ($reconciled > 0 ? BankStatement::STATUS_PARTIALLY_RECONCILED : BankStatement::STATUS_UPLOADED);
            $stmt->save();
        }
    }

    protected function reconcileStatement(mixed $record): void
    {
        $statement = BankStatement::withoutGlobalScopes()->find($record->getKey() ?? $record->statement_id ?? null);
        if (! $statement instanceof BankStatement) {
            return;
        }

        $service = app(BankReconciliationService::class);
        $result = $service->autoReconcileStatement($statement->statement_id);
        $this->refreshReconciliationStatus($statement);

        Notification::make()
            ->title('Statement Reconciled')
            ->body("{$result['reconciled']}/{$result['total_processed']} lines reconciled.")
            ->success()
            ->send();
    }

    protected function triggerManualMatch(mixed $record): void
    {
        $statement = BankStatement::withoutGlobalScopes()->find($record->getKey() ?? $record->statement_id ?? null);
        if (! $statement instanceof BankStatement) {
            return;
        }

        $pendingLines = $statement->lines()->withoutGlobalScopes()
            ->where('match_status', 'pending')
            ->get();

        Notification::make()
            ->title('Manual Match Required')
            ->body("Statement {$statement->statement_id} has {$pendingLines->count()} pending line(s) awaiting manual match.")
            ->warning()
            ->send();
    }

    protected function readCsvFile(string $filePath): ?string
    {
        if (! file_exists($filePath)) {
            return null;
        }

        $size = filesize($filePath);
        if ($size === false || $size < 1) {
            return null;
        }

        $handle = fopen($filePath, 'r');
        if (! $handle) {
            return null;
        }

        $content = fread($handle, $size);
        fclose($handle);

        return is_string($content) ? $content : null;
    }

    protected function parseCsv(string $csvContent, string $format): array
    {
        $lines = [];
        $rows = array_map('str_getcsv', explode("\n", $csvContent));
        $header = array_map(static fn (?string $v): string => trim((string) $v), $rows[0] ?? []);

        foreach ($rows as $index => $row) {
            if ($index === 0) {
                continue;
            }

            $row = array_map(static fn (?string $v): string => trim((string) $v), $row);
            if (empty($row[0])) {
                continue;
            }

            $line = match ($format) {
                'bkash_csv' => $this->parseBkashCsvRow($row),
                'nagad_csv' => $this->parseNagadCsvRow($row),
                'sslcommerz_csv' => $this->parseSslCommerzCsvRow($row),
                'cash_ledger' => $this->parseCashLedgerRow($row),
                'reseller_csv' => $this->parseResellerCsvRow($row),
                default => $this->parseStandardCsvRow($row, $header),
            };

            if ($line && isset($line['amount_bdt'])) {
                $lines[] = $line;
            }
        }

        return $lines;
    }

    protected function parseStandardCsvRow(array $row, array $header): ?array
    {
        $date = '';
        $reference = '';
        $amount = 0.0;
        $description = '';

        $trimmedHeader = array_map('trim', $header);
        $dateIdx = array_search('date', $trimmedHeader, true);
        $refIdx = array_search('reference_number', $trimmedHeader, true);
        $amtIdx = array_search('amount_bdt', $trimmedHeader, true);
        $descIdx = array_search('description', $trimmedHeader, true);

        $dateIdx = is_int($dateIdx) ? $dateIdx : 0;
        $refIdx = is_int($refIdx) ? $refIdx : 1;
        $amtIdx = is_int($amtIdx) ? $amtIdx : 2;
        $descIdx = is_int($descIdx) ? $descIdx : 3;

        if (! in_array('date', $trimmedHeader, true)) {
            $dateIdx = 0;
            $refIdx = 1;
            $amtIdx = 2;
            $descIdx = 3;
        }

        if (isset($row[$dateIdx])) {
            $date = $row[$dateIdx];
        }
        if (isset($row[$refIdx])) {
            $reference = $row[$refIdx];
        }
        if (isset($row[$amtIdx])) {
            $amount = (float) $row[$amtIdx];
        }
        if (isset($row[$descIdx])) {
            $description = $row[$descIdx] ?? '';
        }

        if ($amount === 0.0 && ! isset($row[$amtIdx])) {
            return null;
        }

        return [
            'date' => $date,
            'reference_number' => $reference ?: 'REF-'.Str::random(8),
            'amount_bdt' => $amount,
            'description' => $description,
        ];
    }

    protected function parseBkashCsvRow(array $row): ?array
    {
        $date = $row[0] ?? '';
        $ref = $row[1] ?? '';
        $amount = (float) ($row[2] ?? '0');
        $description = $row[4] ?? '';

        if ($amount === 0.0 && empty($row[2])) {
            return null;
        }

        return [
            'date' => $date,
            'reference_number' => $ref ?: 'REF-'.Str::random(8),
            'amount_bdt' => $amount,
            'description' => $description,
        ];
    }

    protected function parseNagadCsvRow(array $row): ?array
    {
        $date = $row[0] ?? '';
        $ref = $row[1] ?? '';
        $amount = (float) ($row[2] ?? '0');
        $description = $row[4] ?? '';

        if ($amount === 0.0 && empty($row[2])) {
            return null;
        }

        return [
            'date' => $date,
            'reference_number' => $ref ?: 'REF-'.Str::random(8),
            'amount_bdt' => $amount,
            'description' => $description,
        ];
    }

    protected function parseSslCommerzCsvRow(array $row): ?array
    {
        $ref = $row[0] ?? '';
        $amount = (float) ($row[2] ?? '0');
        $date = $row[4] ?? '';
        $description = $row[5] ?? '';

        if ($amount === 0.0 && empty($row[2])) {
            return null;
        }

        return [
            'date' => $date,
            'reference_number' => $ref ?: 'SC-'.Str::random(8),
            'amount_bdt' => $amount,
            'description' => $description,
        ];
    }

    protected function parseCashLedgerRow(array $row): ?array
    {
        $date = $row[0] ?? '';
        $ref = $row[1] ?? '';
        $amount = (float) ($row[2] ?? '0');
        $description = $row[4] ?? '';

        if ($amount === 0.0 && empty($row[2])) {
            return null;
        }

        return [
            'date' => $date,
            'reference_number' => $ref ?: 'CASH-'.Str::random(8),
            'amount_bdt' => $amount,
            'description' => $description,
        ];
    }

    protected function parseResellerCsvRow(array $row): ?array
    {
        $date = $row[0] ?? '';
        $ref = $row[1] ?? '';
        $amount = (float) ($row[2] ?? '0');
        $description = $row[4] ?? '';

        if ($amount === 0.0 && empty($row[2])) {
            return null;
        }

        return [
            'date' => $date,
            'reference_number' => $ref ?: 'RES-'.Str::random(8),
            'amount_bdt' => $amount,
            'description' => $description,
        ];
    }
}
