<?php

declare(strict_types=1);

namespace Tests\Feature\Payments;

use App\Models\BillingAuditLog;
use App\Models\CashCollection;
use App\Models\User;
use App\Services\Billing\CashReconciliationService;
use App\Services\Rbac\RbacService;
use App\Services\Tenant\PostgresTenantGuc;
use App\Services\Tenant\TenantContext;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Tests\TestCase;

class CashReconciliationWorkflowTest extends TestCase
{
    private const TABLE = 'cash_collections';

    /** @var list<string> */
    private array $createdCollectionIds = [];

    private function runMigrations(): void
    {
        $m1 = require database_path('migrations/2026_12_26_000002_upgrade_cash_collections_for_field_ledger.php');
        $m1->up();

        $m2 = require database_path('migrations/2026_12_26_000003_add_deposit_audit_fields_to_cash_collections.php');
        $m2->up();
    }

    protected function tearDown(): void
    {
        $tenantContext = app(TenantContext::class);
        $tenantContext->setSuperAdmin(true);
        $tenantContext->setTenantId(null);

        if ($this->createdCollectionIds !== []) {
            PostgresTenantGuc::setSuperAdmin(true);
            DB::table(self::TABLE)->whereIn('collection_id', $this->createdCollectionIds)->delete();
            PostgresTenantGuc::setSuperAdmin(false);
            $this->createdCollectionIds = [];
        }

        $tenantContext->setSuperAdmin(false);

        parent::tearDown();
    }

    private function makeUser(int $id, int $tenantId, string $role): User
    {
        $user = new User;
        $user->forceFill([
            'id' => $id,
            'tenant_id' => $tenantId,
            'role' => $role,
            'name' => "Test {$role} {$id}",
            'email' => "test-{$role}-{$id}@example.test",
        ]);

        return $user;
    }

    private function seedPendingCollection(int $tenantId, int $collectorId, string $amountBdt = '1500.50'): CashCollection
    {
        $tenantContext = app(TenantContext::class);
        $tenantContext->setSuperAdmin(false);
        $tenantContext->setTenantId($tenantId);
        PostgresTenantGuc::set($tenantId);

        $collectionId = (string) Str::uuid();
        $collection = CashCollection::query()->create([
            'collection_id' => $collectionId,
            'collector_id' => $collectorId,
            'subscriber_id' => (string) Str::uuid(),
            'zone_id' => 1,
            'receipt_number' => 'RCP-REC-'.strtoupper(Str::random(8)),
            'amount_bdt' => $amountBdt,
            'collected_at' => now(),
            'notes' => 'Field collection',
            // Attempted mass-assignment of deposit audit columns must be ignored.
            'deposited_by' => 999,
            'deposit_reference' => 'SPOOF-REF',
        ]);

        $this->createdCollectionIds[] = $collectionId;

        return $collection->fresh() ?? $collection;
    }

    public function test_valid_pending_to_verified_to_deposited_flow_writes_audit_trail(): void
    {
        $this->runMigrations();

        $tenantId = 900301;
        $collectorId = 5001;
        $verifier = $this->makeUser(5002, $tenantId, RbacService::ROLE_BILLING_CLERK);
        $admin = $this->makeUser(5003, $tenantId, RbacService::ROLE_TENANT_ADMIN);

        $collection = $this->seedPendingCollection($tenantId, $collectorId, '2250.75');
        $this->assertSame(CashCollection::STATUS_PENDING, $collection->status);
        $this->assertNull($collection->deposited_by);
        $this->assertNull($collection->deposit_reference);

        $service = app(CashReconciliationService::class);

        $verified = $service->verify(
            collectionId: $collection->collection_id,
            actor: $verifier,
            notes: 'Cash counted at branch desk',
            ipAddress: '10.0.0.10',
        );

        $this->assertSame(CashCollection::STATUS_VERIFIED, $verified->status);
        $this->assertSame('2250.75', $verified->amount_bdt);
        $this->assertIsString($verified->amount_bdt);
        $this->assertSame($verifier->id, $verified->verified_by);
        $this->assertNotNull($verified->verified_at);
        $this->assertNull($verified->deposited_by);
        $this->assertNull($verified->deposited_at);
        $this->assertNull($verified->deposit_reference);

        $deposited = $service->deposit(
            collectionId: $collection->collection_id,
            actor: $admin,
            depositReference: 'DBBL-SLIP-20261226-001',
            notes: 'Deposited into corporate account',
            ipAddress: '10.0.0.11',
        );

        $this->assertSame(CashCollection::STATUS_DEPOSITED, $deposited->status);
        $this->assertSame('2250.75', $deposited->amount_bdt);
        $this->assertSame($verifier->id, $deposited->verified_by);
        $this->assertSame($admin->id, $deposited->deposited_by);
        $this->assertNotNull($deposited->deposited_at);
        $this->assertSame('DBBL-SLIP-20261226-001', $deposited->deposit_reference);

        $logs = BillingAuditLog::query()
            ->where('entity_type', 'cash_collection')
            ->where('entity_id', $collection->collection_id)
            ->orderBy('id')
            ->get();

        $this->assertCount(2, $logs);

        /** @var BillingAuditLog $verifyLog */
        $verifyLog = $logs[0];
        $this->assertSame(CashReconciliationService::EVENT_VERIFIED, $verifyLog->event_type);
        $this->assertSame((string) $verifier->id, $verifyLog->actor_id);
        $this->assertSame(RbacService::ROLE_BILLING_CLERK, $verifyLog->actor_type);
        $this->assertSame($tenantId, $verifyLog->new_state['tenant_id'] ?? null);
        $this->assertSame(CashCollection::STATUS_PENDING, $verifyLog->new_state['from_status'] ?? null);
        $this->assertSame(CashCollection::STATUS_VERIFIED, $verifyLog->new_state['to_status'] ?? null);
        $this->assertSame('2250.75', $verifyLog->new_state['amount_bdt'] ?? null);
        $this->assertSame('Cash counted at branch desk', $verifyLog->new_state['notes'] ?? null);
        $this->assertNotEmpty($verifyLog->new_state['transitioned_at'] ?? null);
        $this->assertSame('10.0.0.10', $verifyLog->ip_address);

        /** @var BillingAuditLog $depositLog */
        $depositLog = $logs[1];
        $this->assertSame(CashReconciliationService::EVENT_DEPOSITED, $depositLog->event_type);
        $this->assertSame((string) $admin->id, $depositLog->actor_id);
        $this->assertSame(RbacService::ROLE_TENANT_ADMIN, $depositLog->actor_type);
        $this->assertSame($tenantId, $depositLog->new_state['tenant_id'] ?? null);
        $this->assertSame(CashCollection::STATUS_VERIFIED, $depositLog->new_state['from_status'] ?? null);
        $this->assertSame(CashCollection::STATUS_DEPOSITED, $depositLog->new_state['to_status'] ?? null);
        $this->assertSame('DBBL-SLIP-20261226-001', $depositLog->new_state['deposit_reference'] ?? null);
        $this->assertSame($verifyLog->hash_signature, $depositLog->prev_hash);
    }

    public function test_invalid_state_transitions_and_duplicate_attempts_are_rejected(): void
    {
        $this->runMigrations();

        $tenantId = 900302;
        $collectorId = 5011;
        $verifier = $this->makeUser(5012, $tenantId, RbacService::ROLE_BILLING_CLERK);
        $collection = $this->seedPendingCollection($tenantId, $collectorId, '999.00');
        $service = app(CashReconciliationService::class);

        // 1. Direct pending -> deposited MUST fail.
        try {
            $service->deposit($collection->collection_id, $verifier, 'SKIP-VERIFY-001');
            $this->fail('Expected DomainException for pending -> deposited transition.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('pending', $e->getMessage());
        }

        // 2. Valid pending -> verified.
        $service->verify($collection->collection_id, $verifier);

        // 3. Double-verify (verified -> verified) MUST fail.
        try {
            $service->verify($collection->collection_id, $verifier);
            $this->fail('Expected DomainException for double-verify transition.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('verified', $e->getMessage());
        }

        // 4. Blank deposit reference MUST fail.
        try {
            $service->deposit($collection->collection_id, $verifier, '   ');
            $this->fail('Expected InvalidArgumentException for blank deposit reference.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('Deposit reference', $e->getMessage());
        }

        // 5. Valid verified -> deposited.
        $service->deposit($collection->collection_id, $verifier, 'SLIP-OK-002');

        // 6. Double-deposit (deposited -> deposited) MUST fail.
        try {
            $service->deposit($collection->collection_id, $verifier, 'SLIP-DUP-003');
            $this->fail('Expected DomainException for double-deposit transition.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('deposited', $e->getMessage());
        }

        // 7. Backward transition (deposited -> verified) MUST fail.
        try {
            $service->verify($collection->collection_id, $verifier);
            $this->fail('Expected DomainException for backward deposited -> verified transition.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('deposited', $e->getMessage());
        }

        // Only the 2 valid transitions should have written audit logs.
        $logCount = BillingAuditLog::query()
            ->where('entity_type', 'cash_collection')
            ->where('entity_id', $collection->collection_id)
            ->count();
        $this->assertSame(2, $logCount);
    }

    public function test_collector_self_verification_and_self_deposit_and_unauthorized_roles_are_blocked(): void
    {
        $this->runMigrations();

        $tenantId = 900303;
        $collectorAsClerk = $this->makeUser(5021, $tenantId, RbacService::ROLE_BILLING_CLERK);
        $collectorAsAdmin = $this->makeUser(5022, $tenantId, RbacService::ROLE_TENANT_ADMIN);
        $auditor = $this->makeUser(5023, $tenantId, RbacService::ROLE_BILLING_AUDITOR);
        $noc = $this->makeUser(5024, $tenantId, RbacService::ROLE_NOC_ENGINEER);
        $otherVerifier = $this->makeUser(5025, $tenantId, RbacService::ROLE_BILLING_CLERK);

        $collection = $this->seedPendingCollection($tenantId, $collectorAsClerk->id, '1200.00');
        $service = app(CashReconciliationService::class);

        // Collector holding BillingClerk role cannot self-verify.
        try {
            $service->verify($collection->collection_id, $collectorAsClerk);
            $this->fail('Collector must not self-verify their own cash collection.');
        } catch (AuthorizationException) {
            $this->addToAssertionCount(1);
        }

        // Read-only BillingAuditor and NocEngineer cannot verify.
        $this->assertFalse(Gate::forUser($auditor)->allows('verify', $collection));
        $this->assertFalse(Gate::forUser($noc)->allows('verify', $collection));
        $this->assertTrue(Gate::forUser($auditor)->allows('view', $collection));

        // Another authorized clerk verifies it.
        $verified = $service->verify($collection->collection_id, $otherVerifier);
        $this->assertSame(CashCollection::STATUS_VERIFIED, $verified->status);

        // Collector cannot self-deposit even after another user verified it.
        try {
            $service->deposit($collection->collection_id, $collectorAsClerk, 'SELF-DEP-001');
            $this->fail('Collector must not self-deposit their own cash collection.');
        } catch (AuthorizationException) {
            $this->addToAssertionCount(1);
        }

        // Collector holding TenantAdmin role also cannot self-verify their own row.
        $adminCollection = $this->seedPendingCollection($tenantId, $collectorAsAdmin->id, '800.00');
        $this->assertFalse(Gate::forUser($collectorAsAdmin)->allows('verify', $adminCollection));
        $this->assertFalse(Gate::forUser($collectorAsAdmin)->allows('deposit', $adminCollection));

        $this->assertSame(
            CashCollection::STATUS_VERIFIED,
            CashCollection::withoutGlobalScopes()->where('collection_id', $collection->collection_id)->value('status')
        );
    }

    public function test_cross_tenant_verification_and_deposit_are_blocked(): void
    {
        $this->runMigrations();

        $tenantA = 900311;
        $tenantB = 900312;
        $collectorA = 5031;
        $tenantBAdmin = $this->makeUser(5032, $tenantB, RbacService::ROLE_TENANT_ADMIN);
        $tenantBClerk = $this->makeUser(5033, $tenantB, RbacService::ROLE_BILLING_CLERK);
        $tenantAVerifier = $this->makeUser(5034, $tenantA, RbacService::ROLE_BILLING_CLERK);

        $collection = $this->seedPendingCollection($tenantA, $collectorA, '3100.00');
        $service = app(CashReconciliationService::class);

        // Policy layer strictly denies cross-tenant verify/deposit/view.
        $this->assertFalse(Gate::forUser($tenantBAdmin)->allows('view', $collection));
        $this->assertFalse(Gate::forUser($tenantBAdmin)->allows('verify', $collection));
        $this->assertFalse(Gate::forUser($tenantBAdmin)->allows('deposit', $collection));
        $this->assertFalse(Gate::forUser($tenantBClerk)->allows('verify', $collection));

        // Service layer blocks cross-tenant verify (fail-closed query scoped by actor tenant_id).
        try {
            $service->verify($collection->collection_id, $tenantBAdmin);
            $this->fail('Cross-tenant verify must be blocked.');
        } catch (ModelNotFoundException) {
            $this->addToAssertionCount(1);
        }

        // Verify legitimately under Tenant A, then verify Tenant B cannot deposit it.
        $service->verify($collection->collection_id, $tenantAVerifier);

        try {
            $service->deposit($collection->collection_id, $tenantBAdmin, 'XTENANT-SLIP-001');
            $this->fail('Cross-tenant deposit must be blocked.');
        } catch (ModelNotFoundException) {
            $this->addToAssertionCount(1);
        }

        $reloaded = CashCollection::withoutGlobalScopes()
            ->where('tenant_id', $tenantA)
            ->where('collection_id', $collection->collection_id)
            ->firstOrFail();
        $this->assertSame(CashCollection::STATUS_VERIFIED, $reloaded->status);
        $this->assertNull($reloaded->deposited_at);
        $this->assertNull($reloaded->deposit_reference);
    }
}
