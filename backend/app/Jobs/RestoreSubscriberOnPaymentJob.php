<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Contracts\Billing\DunningStateMachineInterface;
use App\Services\Tenant\PostgresTenantGuc;
use App\Traits\InteractsWithTenant;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class RestoreSubscriberOnPaymentJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, InteractsWithTenant, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 5;

    public function __construct(
        public string $subscriberId,
        public string $invoiceId,
        public string $gateway,
        public float $amountBdt,
        public int $tenantId
    ) {
        $this->onQueue('critical');
    }

    public function handle(DunningStateMachineInterface $dunningService): void
    {
        $this->withTenantContext(function () use ($dunningService): void {
            $startTime = microtime(true);

            DB::transaction(function (): void {
                PostgresTenantGuc::set($this->tenantId);

                // 1. Mark invoice as paid
                DB::table('invoices')
                    ->where('invoice_id', $this->invoiceId)
                    ->where('tenant_id', $this->tenantId)
                    ->update([
                        'status' => 'paid',
                        'paid_at' => now(),
                    ]);

                // 2. Extend subscriber expiration by 30 days
                DB::table('subscribers')
                    ->where('subscriber_id', $this->subscriberId)
                    ->where('tenant_id', $this->tenantId)
                    ->update([
                        'expires_at' => now()->addDays(30),
                        'grace_until' => null,
                    ]);
            });

            // 3. Transition dunning state back to 'active' (removes walled garden + kicks CoA session)
            $dunningService->transition(
                $this->subscriberId,
                'active',
                "Payment received via {$this->gateway} for invoice {$this->invoiceId} (BDT {$this->amountBdt})"
            );

            $elapsedMs = round((microtime(true) - $startTime) * 1000, 2);
            Log::info("RestoreSubscriberOnPaymentJob unblocked {$this->subscriberId} in {$elapsedMs}ms (<3s SLA) for tenant {$this->tenantId}");
        });
    }
}
