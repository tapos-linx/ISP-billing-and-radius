<?php

declare(strict_types=1);

namespace Tests\Feature\Billing;

use App\Models\LedgerAccount;
use App\Models\Subscriber;
use App\Models\Tenant;
use App\Services\Billing\DunningPipelineService;
use App\Services\Billing\FifoPaymentAllocationService;
use App\Services\Billing\WalledGardenPayService;
use App\Services\Tenant\PostgresTenantGuc;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Tests\TestCase;

final class Spec02FifoAndExemptionTest extends TestCase
{
    use DatabaseTransactions;

    private int $tenantA;

    private int $tenantB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenantA = (int) Tenant::query()->create([
            'name' => 'SPEC02 Tenant A',
            'slug' => 'spec02-a-'.Str::random(6),
            'domain' => 'spec02-a-'.Str::random(6).'.test',
            'is_active' => true,
        ])->id;

        $this->tenantB = (int) Tenant::query()->create([
            'name' => 'SPEC02 Tenant B',
            'slug' => 'spec02-b-'.Str::random(6),
            'domain' => 'spec02-b-'.Str::random(6).'.test',
            'is_active' => true,
        ])->id;

        foreach ([[LedgerAccount::CODE_CASH_MFS_CLEARING, 'Cash / MFS Clearing', 'asset'], [LedgerAccount::CODE_ACCOUNTS_RECEIVABLE, 'Accounts Receivable', 'asset']] as [$code, $name, $type]) {
            DB::transaction(function () use ($code, $name, $type): void {
                PostgresTenantGuc::set($this->tenantA);
                LedgerAccount::withoutGlobalScopes()->firstOrCreate(
                    ['tenant_id' => $this->tenantA, 'code' => $code],
                    ['name' => $name, 'type' => $type, 'normal_balance' => 'debit', 'is_active' => true]
                );
            });
        }
    }

    private function seedSubscriber(int $tenantId, string $username, array $overrides = []): string
    {
        $subId = (string) Str::uuid();
        DB::transaction(function () use ($tenantId, $subId, $username, $overrides): void {
            PostgresTenantGuc::set($tenantId);
            DB::table('subscribers')->insert(array_merge([
                'subscriber_id' => $subId,
                'tenant_id' => $tenantId,
                'username' => $username,
                'bandwidth_profile' => '20M/20M',
                'status' => 'active',
                'expires_at' => now()->addDays(10),
                'created_at' => now(),
            ], $overrides));
        });

        return $subId;
    }

    private function seedInvoice(int $tenantId, string $subId, string $totalBdt, Carbon $dueDate, string $status = 'unpaid', string $paidBdt = '0.00'): string
    {
        $invoiceId = (string) Str::uuid();
        DB::transaction(function () use ($tenantId, $invoiceId, $subId, $totalBdt, $dueDate, $status, $paidBdt): void {
            PostgresTenantGuc::set($tenantId);
            DB::table('invoices')->insert([
                'invoice_id' => $invoiceId,
                'subscriber_id' => $subId,
                'tenant_id' => $tenantId,
                'amount_bdt' => $totalBdt,
                'subtotal_bdt' => $totalBdt,
                'vat_rate_percent' => '0.00',
                'vat_amount_bdt' => '0.00',
                'total_bdt' => $totalBdt,
                'paid_amount_bdt' => $paidBdt,
                'status' => $status,
                'due_date' => $dueDate,
                'created_at' => $dueDate->copy()->subDays(5),
            ]);
        });

        return $invoiceId;
    }

    public function test_fifo_allocates_oldest_invoices_first_with_exact_bcmath_and_overpayment_credit(): void
    {
        $subId = $this->seedSubscriber($this->tenantA, 'fifo_u_'.Str::random(6));
        $inv1 = $this->seedInvoice($this->tenantA, $subId, '100.10', Carbon::now()->subDays(60));
        $inv2 = $this->seedInvoice($this->tenantA, $subId, '200.20', Carbon::now()->subDays(30));
        $inv3 = $this->seedInvoice($this->tenantA, $subId, '300.30', Carbon::now()->subDays(5));

        $allocator = app(FifoPaymentAllocationService::class);

        // First payment: 250.30 -> pays inv1 (100.10) completely + partial inv2 (150.20)
        $r1 = $allocator->allocatePayment($this->tenantA, $subId, '250.30', 'PAY-FIFO-1', 'bkash');
        $this->assertFalse($r1['idempotent_replay']);
        $this->assertSame('250.30', $r1['allocated_bdt']);
        $this->assertSame('0.00', $r1['overpayment_credit_bdt']);
        $this->assertSame('0.00', $r1['credit_balance_bdt']);
        $this->assertCount(2, $r1['allocations']);
        $this->assertSame($inv1, $r1['allocations'][0]['invoice_id']);
        $this->assertSame('paid', $r1['allocations'][0]['invoice_status']);
        $this->assertSame('100.10', $r1['allocations'][0]['allocated_bdt']);
        $this->assertSame($inv2, $r1['allocations'][1]['invoice_id']);
        $this->assertSame('partial', $r1['allocations'][1]['invoice_status']);
        $this->assertSame('150.20', $r1['allocations'][1]['allocated_bdt']);

        // Idempotent replay of PAY-FIFO-1 must not double-allocate.
        $replay = $allocator->allocatePayment($this->tenantA, $subId, '250.30', 'PAY-FIFO-1', 'bkash');
        $this->assertTrue($replay['idempotent_replay']);
        $this->assertSame('250.30', $replay['allocated_bdt']);

        // Second payment: 400.30 -> closes inv2 (50.00) + inv3 (300.30) + 50.00 overpayment credit
        $r2 = $allocator->allocatePayment($this->tenantA, $subId, '400.30', 'PAY-FIFO-2', 'nagad');
        $this->assertSame('350.30', $r2['allocated_bdt']);
        $this->assertSame('50.00', $r2['overpayment_credit_bdt']);
        $this->assertSame('50.00', $r2['credit_balance_bdt']);

        PostgresTenantGuc::set($this->tenantA);
        $this->assertSame('paid', DB::table('invoices')->where('invoice_id', $inv2)->value('status'));
        $this->assertSame('paid', DB::table('invoices')->where('invoice_id', $inv3)->value('status'));
        $this->assertSame('50.00', (string) DB::table('subscribers')->where('subscriber_id', $subId)->value('credit_balance_bdt'));
    }

    public function test_fractional_repeated_allocations_have_zero_float_drift(): void
    {
        $subId = $this->seedSubscriber($this->tenantA, 'frac_u_'.Str::random(6));
        $invId = $this->seedInvoice($this->tenantA, $subId, '0.30', Carbon::now()->subDays(10));

        $allocator = app(FifoPaymentAllocationService::class);
        $allocator->allocatePayment($this->tenantA, $subId, '0.10', 'FRAC-1', 'cash');
        $allocator->allocatePayment($this->tenantA, $subId, '0.10', 'FRAC-2', 'cash');
        $last = $allocator->allocatePayment($this->tenantA, $subId, '0.10', 'FRAC-3', 'cash');

        $this->assertSame('0.10', $last['allocated_bdt']);
        $this->assertSame('0.00', $last['overpayment_credit_bdt']);
        $this->assertSame('paid', $last['allocations'][0]['invoice_status']);
        $this->assertSame('0.30', $last['allocations'][0]['invoice_paid_bdt']);

        PostgresTenantGuc::set($this->tenantA);
        $this->assertSame('0.30', (string) DB::table('invoices')->where('invoice_id', $invId)->value('paid_amount_bdt'));
    }

    public function test_delinquency_exemption_blocks_dunning_suspension_and_walled_garden(): void
    {
        $subId = $this->seedSubscriber($this->tenantA, 'exempt_u_'.Str::random(6), [
            'status' => 'active',
            'expires_at' => Carbon::now()->subDays(10),
            'grace_until' => Carbon::now()->subDays(5),
            'delinquency_exempt' => true,
            'delinquency_exempt_reason' => 'VIP hospital SLA',
            'delinquency_exempt_until' => Carbon::now()->addDays(15),
        ]);
        $this->seedInvoice($this->tenantA, $subId, '500.00', Carbon::now()->subDays(10));

        $dunning = app(DunningPipelineService::class);
        $dunning->processDunning(Carbon::now());

        PostgresTenantGuc::set($this->tenantA);
        $subscriber = Subscriber::withoutGlobalScopes()->where('subscriber_id', $subId)->firstOrFail();
        $this->assertSame('active', $subscriber->status);
        $this->assertTrue($dunning->isDelinquencyExempt($subscriber, Carbon::now()));
        $this->assertFalse(
            DB::table('radreply')
                ->where('tenant_id', $this->tenantA)
                ->where('subscriber_id', $subId)
                ->where('value', 'walled_garden_pool')
                ->exists()
        );
    }

    public function test_cross_tenant_isolation_on_fifo_and_walled_garden_summary(): void
    {
        $sharedUsername = 'shared_wg_'.Str::random(6);
        $subA = $this->seedSubscriber($this->tenantA, $sharedUsername, ['status' => 'expired']);
        $subB = $this->seedSubscriber($this->tenantB, $sharedUsername, ['status' => 'expired']);

        $this->seedInvoice($this->tenantA, $subA, '111.11', Carbon::now()->subDays(20));
        $this->seedInvoice($this->tenantB, $subB, '999.99', Carbon::now()->subDays(5));

        $wg = app(WalledGardenPayService::class);
        $summaryA = $wg->getSummary($this->tenantA, $sharedUsername);
        $this->assertSame($this->tenantA, $summaryA['tenant_id']);
        $this->assertSame($subA, $summaryA['subscriber_id']);
        $this->assertTrue($summaryA['in_walled_garden']);
        $this->assertSame('111.11', $summaryA['unpaid_balance_bdt']);
        $this->assertSame(['bkash', 'nagad', 'cash_agent'], $summaryA['payment_options']);

        // Cross-tenant FIFO attempt must fail closed.
        $allocator = app(FifoPaymentAllocationService::class);
        $this->expectException(InvalidArgumentException::class);
        $allocator->allocatePayment($this->tenantB, $subA, '50.00', 'CROSS-TENANT-TRY', 'bkash');
    }

    public function test_walled_garden_summary_throws_not_found_for_other_tenant_only_user(): void
    {
        $onlyTenantA = 'only_a_'.Str::random(6);
        $this->seedSubscriber($this->tenantA, $onlyTenantA, ['status' => 'expired']);

        $this->expectException(ModelNotFoundException::class);
        app(WalledGardenPayService::class)->getSummary($this->tenantB, $onlyTenantA);
    }
}
