<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\ResolvesStrictTenantContext;
use App\Models\BankStatementLine;
use App\Services\Billing\BankReconciliationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Str;

/**
 * P0-10: Bank & Payment Reconciliation Controller
 *
 * Handles CSV import, duplicate detection, partial/manual matching,
 * and idempotent reconciliation for bank statements across multiple gateways:
 * bKash, Nagad, SSLCommerz, bank transfer, cash deposits, and reseller deposits.
 */
class BankReconciliationController extends Controller
{
    use ResolvesStrictTenantContext;

    protected BankReconciliationService $bankService;

    public function __construct(
        protected BankReconciliationService $bankReconciliationService
    ) {
        $this->bankService = $bankReconciliationService;
    }

    /**
     * Import bank statement CSV with gateway-specific parsing.
     *
     * Supports formats:
     * - standard_csv: date,reference_number,amount_bdt,description
     * - bkash_csv: bKash transaction format
     * - nagad_csv: Nagad transaction format
     * - sslcommerz_csv: SSLCommerz transaction format
     * - cash_ledger: Cash ledger deposit format
     * - reseller_csv: Reseller deposit format
     *
     * Includes idempotency guard: duplicate reference numbers are skipped.
     */
    public function importCsv(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'gateway' => 'required|string|in:bkash,nagad,sslcommerz,bank_transfer,cash,reseller',
            'tenant_id' => 'nullable|integer',
            'csv_file' => 'required|file|mimes:csv,txt|max:10240',
            'format' => 'required|string|in:standard_csv,bkash_csv,nagad_csv,sslcommerz_csv,cash_ledger,reseller_csv',
        ]);

        $tenantId = $this->resolveStrictTenantId($request, $validated['tenant_id'] ?? null);
        $gateway = $validated['gateway'];
        $format = $validated['format'];

        // Read and parse the CSV file
        $csvContent = file_get_contents($request->file('csv_file')->getRealPath());
        if ($csvContent === false || empty($csvContent)) {
            return response()->json([
                'success' => false,
                'error' => 'Could not read the CSV file.',
            ], 400);
        }

        $lines = $this->parseCsv($csvContent, $format);

        if (empty($lines)) {
            return response()->json([
                'success' => false,
                'error' => 'No valid line items found in the CSV file.',
            ], 400);
        }

        // Idempotency guard: check for duplicate reference numbers (tenant-agnostic so the same
        // reference cannot be imported twice under any tenant).
        $existingRefs = BankStatementLine::withoutGlobalScopes()->whereIn(
            'reference_number',
            array_column($lines, 'reference_number')
        )->pluck('reference_number')->toArray();

        $duplicateRefs = array_filter(array_unique(array_column($lines, 'reference_number')), function ($ref) use ($existingRefs) {
            return in_array($ref, $existingRefs);
        });

        if (! empty($duplicateRefs)) {
            return response()->json([
                'success' => false,
                'error' => 'Some reference numbers already exist in the database. These duplicate entries will be skipped for idempotency. Duplicates: '.implode(', ', $duplicateRefs),
                'duplicates' => $duplicateRefs,
            ], 422);
        }

        // Import the bank statement using the service
        try {
            $statement = $this->bankService->ingestStatement(
                $tenantId,
                $gateway,
                'pending_account',
                now()->format('Y-m-d'),
                $lines
            );

            $reconciledCount = $statement->lines->where('match_status', 'reconciled')->count();
            $pendingCount = $statement->lines->where('match_status', 'pending')->count();

            return response()->json([
                'success' => true,
                'data' => [
                    'statement_id' => $statement->statement_id,
                    'total_lines' => $statement->lines->count(),
                    'reconciled_lines' => $reconciledCount,
                    'pending_lines' => $pendingCount,
                    'gateway' => $gateway,
                ],
                'message' => "Bank statement {$statement->statement_id} imported successfully with {$statement->lines->count()} line items.",
            ], 201);
        } catch (\Exception $e) {
            report($e);

            return response()->json([
                'success' => false,
                'error' => 'Error during bank statement import. Please try again later.',
            ], 500);
        }
    }

    /**
     * Perform manual match for a bank statement line against an invoice.
     *
     * Allows selecting a specific invoice for matching when auto-reconciliation
     * was unable to find a match. This is useful for partial matches or
     * custom reconciliation logic.
     */
    public function manualMatch(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'line_id' => 'required|string',
            'invoice_id' => 'required|uuid',
        ]);

        $lineId = $validated['line_id'];
        $invoiceId = $validated['invoice_id'];

        try {
            $result = $this->bankService->reconcileLine($lineId, $invoiceId);

            if ($result['reconciled'] ?? false) {
                return response()->json([
                    'success' => true,
                    'data' => $result,
                    'message' => 'Line reconciled successfully against invoice.',
                ], 200);
            } else {
                return response()->json([
                    'success' => false,
                    'error' => $result['reason'] ?? 'Manual match failed.',
                    'line_id' => $lineId,
                ], 422);
            }
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'error' => 'Error during manual reconciliation: '.$e->getMessage(),
            ], 500);
        }
    }

    /**
     * Check for duplicate reference numbers across bank statement lines.
     *
     * Idempotency check: verifies which reference numbers already exist
     * in the database before importing a new CSV file.
     */
    public function checkDuplicates(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'reference_numbers' => 'required|array',
            'reference_numbers.*' => 'string',
        ]);

        $refNumbers = $validated['reference_numbers'];

        // Check which reference numbers already exist
        $existing = BankStatementLine::whereIn(
            'reference_number',
            $refNumbers
        )->pluck('reference_number')->toArray();

        $newRefs = array_diff($refNumbers, $existing);
        $duplicateRefs = array_intersect($refNumbers, $existing);

        return response()->json([
            'success' => true,
            'data' => [
                'total_checked' => count($refNumbers),
                'existing_count' => count($existing),
                'new_count' => count($newRefs),
                'duplicate_reference_numbers' => $duplicateRefs,
                'available_reference_numbers' => $newRefs,
            ],
            'message' => 'Checked '.count($refNumbers).' reference numbers: '.count($newRefs).' available, '.count($duplicateRefs).' duplicates found.',
        ], 200);
    }

    /**
     * Parse CSV content based on the specified format.
     */
    protected function parseCsv(string $csvContent, string $format): array
    {
        $lines = [];
        $rows = array_map('str_getcsv', explode("\n", $csvContent));
        $header = array_map(fn ($v) => trim($v ?? ''), $rows[0] ?? []);

        foreach ($rows as $index => $row) {
            if ($index === 0) {
                // Skip header row
                continue;
            }

            $row = array_map(fn ($v) => trim($v ?? ''), $row);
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

        $dateIdx = array_search('date', array_map('trim', $header)) ?: 0;
        $refIdx = array_search('reference_number', array_map('trim', $header)) ?: 1;
        $amtIdx = array_search('amount_bdt', array_map('trim', $header)) ?: 2;
        $descIdx = array_search('description', array_map('trim', $header)) ?: 3;

        if (! in_array('date', array_map('trim', $header))) {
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
