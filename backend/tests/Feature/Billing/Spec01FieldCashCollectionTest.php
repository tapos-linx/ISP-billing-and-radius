<?php

declare(strict_types=1);

namespace Tests\Feature\Billing;

use App\Models\CashCollection;
use App\Models\LedgerAccount;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Billing\CashReceiptService;
use App\Services\Billing\FieldCashCollectionService;
use App\Services\Tenant\PostgresTenantGuc;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Tests\TestCase;

final class Spec01FieldCashCollectionTest extends TestCase
{
    use DatabaseTransactions;

    private int $tenantA;

    private int $tenantB;

    private int $collectorA;

    private int $adminA;

    private int $adminB;

    private string $subscriberA;

    private string $usernameA;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenantA = (int) Tenant::query()->create([
            'name' => 'SPEC01 Tenant A',
            'slug' => 'spec01-a-'.Str::random(6),
            'domain' => 'spec01-a-'.Str::random(6).'.test',
            'is_active' => true,
        ])->id;

        $this->tenantB = (int) Tenant::query()->create([
            'name' => 'SPEC01 Tenant B',
            'slug' => 'spec01-b-'.Str::random(6),
            'domain' => 'spec01-b-'.Str::random(6).'.test',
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

        $this->collectorA = $this->seedUser($this->tenantA, 'Collector A');
        $this->adminA = $this->seedUser($this->tenantA, 'Admin A');
        $this->adminB = $this->seedUser($this->tenantB, 'Admin B');

        $this->subscriberA = (string) Str::uuid();
        $this->usernameA = 'spec01_sub_'.Str::random(6);

        DB::transaction(function (): void {
            PostgresTenantGuc::set($this->tenantA);
            DB::table('subscribers')->insert([
                'subscriber_id' => $this->subscriberA,
                'tenant_id' => $this->tenantA,
                'username' => $this->usernameA,
                'bandwidth_profile' => '20M/20M',
                'status' => 'active',
                'created_at' => now(),
            ]);
        });
    }

    private function seedUser(int $tenantId, string $name): int
    {
        return (int) DB::transaction(function () use ($tenantId, $name): int {
            PostgresTenantGuc::set($tenantId);

            return (int) User::withoutGlobalScopes()->create([
                'tenant_id' => $tenantId,
                'name' => $name,
                'email' => Str::slug($name).'-'.Str::random(6).'@spec01.test',
                'password' => bcrypt('Secret@123'),
            ])->id;
        });
    }

    public function test_submit_is_idempotent_and_does_not_post_ledger_before_approval(): void
    {
        $service = app(FieldCashCollectionService::class);

        $first = $service->submit($this->tenantA, $this->collectorA, $this->subscriberA, '1250.50', 'IDEMP-001');
        $this->assertFalse($first['idempotent_replay']);
        $this->assertSame('pending', $first['status']);
        $this->assertSame('1250.50', $first['amount_bdt']);
        $this->assertStringStartsWith('RCP-', $first['receipt_number']);

        // Duplicate submit replays identically.
        $replay = $service->submit($this->tenantA, $this->collectorA, $this->subscriberA, '1250.50', 'IDEMP-001');
        $this->assertTrue($replay['idempotent_replay']);
        $this->assertSame($first['collection_id'], $replay['collection_id']);

        PostgresTenantGuc::set($this->tenantA);
        $this->assertFalse(
            DB::table('journal_entries')
                ->where('tenant_id', $this->tenantA)
                ->where('reference_id', $first['collection_id'])
                ->exists()
        );
    }

    public function test_self_approval_is_forbidden_and_admin_approve_posts_ledger_and_builds_thermal_receipt(): void
    {
        $service = app(FieldCashCollectionService::class);
        $submitted = $service->submit($this->tenantA, $this->collectorA, $this->subscriberA, '750.25', 'IDEMP-002');

        // Self-approval must fail closed.
        try {
            $service->approve($this->tenantA, $submitted['collection_id'], $this->collectorA);
            $this->fail('Expected AuthorizationException on self-approval.');
        } catch (AuthorizationException) {
            // Expected
        }

        // Admin approval posts journal entry.
        $approved = $service->approve($this->tenantA, $submitted['collection_id'], $this->adminA);
        $this->assertFalse($approved['idempotent_replay']);
        $this->assertSame('approved', $approved['status']);
        $this->assertNotNull($approved['journal_entry_id']);
        $this->assertSame('750.25', $approved['amount_bdt']);

        // Idempotent re-approve.
        $reapproved = $service->approve($this->tenantA, $submitted['collection_id'], $this->adminA);
        $this->assertTrue($reapproved['idempotent_replay']);
        $this->assertSame($approved['journal_entry_id'], $reapproved['journal_entry_id']);

        // Thermal POS receipt payload (58mm).
        PostgresTenantGuc::set($this->tenantA);
        $collection = CashCollection::withoutGlobalScopes()
            ->where('tenant_id', $this->tenantA)
            ->where('collection_id', $submitted['collection_id'])
            ->firstOrFail();

        $receipt = app(CashReceiptService::class)->buildThermalPayload($collection, CashReceiptService::PAPER_58MM);
        $this->assertSame('thermal', $receipt['format']);
        $this->assertSame('58mm', $receipt['paper_width']);
        $this->assertSame('750.25', $receipt['amount_bdt']);
        $this->assertSame('approved', $receipt['status']);
        $this->assertSame($this->usernameA, $receipt['subscriber']['name']);
        $this->assertSame('Collector A', $receipt['collector']['name']);
        $this->assertSame('Admin A', $receipt['approver']['name']);
    }

    public function test_admin_approve_with_fifo_allocates_oldest_invoice(): void
    {
        $invoiceId = (string) Str::uuid();
        DB::transaction(function () use ($invoiceId): void {
            PostgresTenantGuc::set($this->tenantA);
            DB::table('invoices')->insert([
                'invoice_id' => $invoiceId,
                'subscriber_id' => $this->subscriberA,
                'tenant_id' => $this->tenantA,
                'amount_bdt' => '500.00',
                'subtotal_bdt' => '500.00',
                'vat_rate_percent' => '0.00',
                'vat_amount_bdt' => '0.00',
                'total_bdt' => '500.00',
                'paid_amount_bdt' => '0.00',
                'status' => 'unpaid',
                'due_date' => Carbon::now()->subDays(15),
                'created_at' => Carbon::now()->subDays(20),
            ]);
        });

        $service = app(FieldCashCollectionService::class);
        $submitted = $service->submit($this->tenantA, $this->collectorA, $this->subscriberA, '500.00', 'IDEMP-FIFO-1');
        $service->approve($this->tenantA, $submitted['collection_id'], $this->adminA, allocateFifo: true);

        PostgresTenantGuc::set($this->tenantA);
        $this->assertSame('paid', DB::table('invoices')->where('invoice_id', $invoiceId)->value('status'));
        $this->assertSame('500.00', (string) DB::table('invoices')->where('invoice_id', $invoiceId)->value('paid_amount_bdt'));
    }

    public function test_admin_reject_records_reason_without_ledger_posting_and_blocks_approve(): void
    {
        $service = app(FieldCashCollectionService::class);
        $submitted = $service->submit($this->tenantA, $this->collectorA, $this->subscriberA, '300.00', 'IDEMP-REJ-1');

        $rejected = $service->reject($this->tenantA, $submitted['collection_id'], $this->adminA, 'Receipt mismatch');
        $this->assertFalse($rejected['idempotent_replay']);
        $this->assertSame('rejected', $rejected['status']);
        $this->assertSame('Receipt mismatch', $rejected['rejection_reason']);

        // Idempotent re-reject
        $rerejected = $service->reject($this->tenantA, $submitted['collection_id'], $this->adminA, 'Retry');
        $this->assertTrue($rerejected['idempotent_replay']);

        PostgresTenantGuc::set($this->tenantA);
        $this->assertFalse(
            DB::table('journal_entries')
                ->where('tenant_id', $this->tenantA)
                ->where('reference_id', $submitted['collection_id'])
                ->exists()
        );

        // Cannot approve after rejection.
        $this->expectException(InvalidArgumentException::class);
        $service->approve($this->tenantA, $submitted['collection_id'], $this->adminA);
    }

    public function test_cross_tenant_approve_and_reject_fail_closed(): void
    {
        $service = app(FieldCashCollectionService::class);
        $submitted = $service->submit($this->tenantA, $this->collectorA, $this->subscriberA, '200.00', 'IDEMP-XTEN-1');

        try {
            $service->approve($this->tenantB, $submitted['collection_id'], $this->adminB);
            $this->fail('Expected ModelNotFoundException on cross-tenant approve.');
        } catch (ModelNotFoundException) {
            // Expected
        }

        $this->expectException(ModelNotFoundException::class);
        $service->reject($this->tenantB, $submitted['collection_id'], $this->adminB, 'Cross-tenant attempt');
    }
}
