<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Services\Tenant\PostgresTenantGuc;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * SPEC-02: Tenant-scoped read-only walled-garden self-service pay summary.
 * Uses exact NUMERIC(14,2) bcmath string arithmetic and strict tenant isolation.
 */
final class WalledGardenPayService
{
    /**
     * @return array{
     *   tenant_id: int,
     *   subscriber_id: string,
     *   username: string,
     *   status: string,
     *   in_walled_garden: bool,
     *   unpaid_balance_bdt: numeric-string,
     *   credit_balance_bdt: numeric-string,
     *   oldest_due_date: string|null,
     *   payment_options: list<string>,
     *   invoices: list<array{invoice_id: string, status: string, due_date: string|null, total_bdt: numeric-string, paid_amount_bdt: numeric-string, outstanding_bdt: numeric-string}>
     * }
     */
    public function getSummary(int $tenantId, string $username): array
    {
        if ($tenantId <= 0) {
            throw new InvalidArgumentException('Walled-garden pay lookup requires a valid positive tenant_id.');
        }

        $username = trim($username);
        if ($username === '') {
            throw new InvalidArgumentException('Walled-garden pay lookup requires a non-empty username.');
        }

        return DB::transaction(function () use ($tenantId, $username): array {
            PostgresTenantGuc::set($tenantId);

            $subscriber = DB::table('subscribers')
                ->where('tenant_id', $tenantId)
                ->where('username', $username)
                ->first(['subscriber_id', 'username', 'status', 'credit_balance_bdt']);

            if ($subscriber === null) {
                throw new ModelNotFoundException("Subscriber '{$username}' not found for tenant {$tenantId}.");
            }

            $subscriberId = (string) $subscriber->subscriber_id;

            $inWalledGarden = ((string) $subscriber->status === 'expired') || DB::table('radreply')
                ->where('tenant_id', $tenantId)
                ->where('subscriber_id', $subscriberId)
                ->where('attribute', 'Framed-Pool')
                ->where('value', 'walled_garden_pool')
                ->exists();

            $rows = DB::table('invoices')
                ->where('tenant_id', $tenantId)
                ->where('subscriber_id', $subscriberId)
                ->whereIn('status', ['unpaid', 'partial'])
                ->orderBy('due_date', 'asc')
                ->orderBy('created_at', 'asc')
                ->get(['invoice_id', 'status', 'due_date', 'total_bdt', 'paid_amount_bdt']);

            $unpaidBalance = '0.00';
            $oldestDueDate = null;
            $invoiceList = [];

            foreach ($rows as $row) {
                $total = FifoPaymentAllocationService::normalizeDecimal((string) ($row->total_bdt ?? '0.00'));
                $paid = FifoPaymentAllocationService::normalizeDecimal((string) ($row->paid_amount_bdt ?? '0.00'));
                $outstanding = bcsub($total, $paid, 2);

                if (bccomp($outstanding, '0.00', 2) <= 0) {
                    continue;
                }

                $unpaidBalance = bcadd($unpaidBalance, $outstanding, 2);
                $dueDate = $row->due_date !== null ? (string) $row->due_date : null;
                if ($oldestDueDate === null && $dueDate !== null) {
                    $oldestDueDate = $dueDate;
                }

                $invoiceList[] = [
                    'invoice_id' => (string) $row->invoice_id,
                    'status' => (string) $row->status,
                    'due_date' => $dueDate,
                    'total_bdt' => $total,
                    'paid_amount_bdt' => $paid,
                    'outstanding_bdt' => $outstanding,
                ];
            }

            return [
                'tenant_id' => $tenantId,
                'subscriber_id' => $subscriberId,
                'username' => (string) $subscriber->username,
                'status' => (string) $subscriber->status,
                'in_walled_garden' => $inWalledGarden,
                'unpaid_balance_bdt' => $unpaidBalance,
                'credit_balance_bdt' => FifoPaymentAllocationService::normalizeDecimal((string) ($subscriber->credit_balance_bdt ?? '0.00')),
                'oldest_due_date' => $oldestDueDate,
                'payment_options' => ['bkash', 'nagad', 'cash_agent'],
                'invoices' => $invoiceList,
            ];
        });
    }
}
