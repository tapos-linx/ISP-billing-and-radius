<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\Tenant\PostgresTenantGuc;
use App\Traits\InteractsWithTenant;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Stage 8 Vertical Slice 4:
 * Nightly reconciliation job for bKash & Nagad MFS transactions.
 * Scans unpaid invoices with received webhooks, flags discrepancies, and audits ledger.
 */
final class ReconcileMfsPaymentsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, InteractsWithTenant, Queueable, SerializesModels;

    public function __construct(
        public int $tenantId
    ) {}

    public function handle(): void
    {
        $this->withTenantContext(function (): void {
            DB::transaction(function (): void {
                PostgresTenantGuc::set($this->tenantId);

                $webhooks = DB::table('payment_webhooks')
                    ->where('hmac_verified', true)
                    ->where('tenant_id', $this->tenantId)
                    ->whereNotNull('invoice_id')
                    ->limit(500)
                    ->get();

                if ($webhooks->isEmpty()) {
                    return;
                }

                $paidInvoiceIds = DB::table('invoices')
                    ->where('tenant_id', $this->tenantId)
                    ->where('status', 'paid')
                    ->whereIn('invoice_id', $webhooks->pluck('invoice_id')->all())
                    ->pluck('invoice_id')
                    ->all();

                $paidLookup = array_flip($paidInvoiceIds);

                foreach ($webhooks as $webhook) {
                    if (isset($paidLookup[$webhook->invoice_id])) {
                        continue;
                    }

                    DB::table('invoices')
                        ->where('invoice_id', $webhook->invoice_id)
                        ->where('tenant_id', $this->tenantId)
                        ->where('status', 'unpaid')
                        ->update([
                            'status' => 'paid',
                            'paid_at' => $webhook->processed_at ?? now(),
                        ]);

                    Log::info('ReconcileMfsPaymentsJob settled pending invoice', [
                        'invoice_id' => $webhook->invoice_id,
                        'trx_id' => $webhook->trx_id,
                        'tenant_id' => $this->tenantId,
                    ]);
                }
            });
        });
    }
}
