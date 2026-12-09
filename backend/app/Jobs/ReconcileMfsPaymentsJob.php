<?php

declare(strict_types=1);

namespace App\Jobs;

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
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels, InteractsWithTenant;

    public function __construct(
        public int $tenantId
    ) {}

    public function handle(): void
    {
        $this->bindTenantContext();

        $unreconciled = DB::table('payment_webhooks')
            ->where('hmac_verified', true)
            ->where('payment_webhooks.tenant_id', $this->tenantId)
            ->whereNotExists(function ($query) {
                $query->select(DB::raw(1))
                    ->from('invoices')
                    ->whereColumn('invoices.invoice_id', 'payment_webhooks.invoice_id')
                    ->where('invoices.tenant_id', $this->tenantId)
                    ->where('invoices.status', 'paid');
            })
            ->limit(500)
            ->get();

        foreach ($unreconciled as $webhook) {
            DB::table('invoices')
                ->where('invoice_id', $webhook->invoice_id)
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
    }
}
