<?php

declare(strict_types=1);

namespace Tests\Feature\Payments;

use App\Jobs\SendCashCollectionSmsJob;
use App\Models\CashCollection;
use App\Models\Invoice;
use App\Models\LedgerAccount;
use App\Models\SmsDelivery;
use App\Models\Subscriber;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Billing\CashdeskService;
use App\Services\Rbac\RbacService;
use App\Services\Sms\SmsDeliveryService;
use App\Services\Tenant\PostgresTenantGuc;
use App\Services\Tenant\TenantContext;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

class CashReceiptAndSmsHookTest extends TestCase
{
    /** @var list<string> */
    private array $createdCollectionIds = [];

    /** @var list<string> */
    private array $createdShiftIds = [];

    /** @var list<string> */
    private array $createdInvoiceIds = [];

    /** @var list<string> */
    private array $createdPaymentIds = [];

    /** @var list<string> */
    private array $createdSubscriberIds = [];

    /** @var list<int> */
    private array $createdUserIds = [];

    /** @var list<int> */
    private array $createdTenantIds = [];

    /** @var list<string> */
    private array $cacheKeysToClean = [];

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
        PostgresTenantGuc::setSuperAdmin(true);

        if ($this->createdPaymentIds !== []) {
            DB::table('payments')->whereIn('payment_id', $this->createdPaymentIds)->delete();
            $this->createdPaymentIds = [];
        }

        if ($this->createdCollectionIds !== []) {
            DB::table('cash_collections')->whereIn('collection_id', $this->createdCollectionIds)->delete();
            $this->createdCollectionIds = [];
        }

        if ($this->createdShiftIds !== []) {
            DB::table('cash_shifts')->whereIn('shift_id', $this->createdShiftIds)->delete();
            $this->createdShiftIds = [];
        }

        if ($this->createdInvoiceIds !== []) {
            DB::table('invoices')->whereIn('invoice_id', $this->createdInvoiceIds)->delete();
            $this->createdInvoiceIds = [];
        }

        if ($this->createdSubscriberIds !== []) {
            DB::table('subscribers')->whereIn('subscriber_id', $this->createdSubscriberIds)->delete();
            $this->createdSubscriberIds = [];
        }

        if ($this->createdUserIds !== []) {
            DB::table('users')->whereIn('id', $this->createdUserIds)->delete();
            $this->createdUserIds = [];
        }

        if ($this->createdTenantIds !== []) {
            $tenantIdsWithLedger = DB::table('ledger_entries')
                ->whereIn('tenant_id', $this->createdTenantIds)
                ->pluck('tenant_id')
                ->unique()
                ->map(fn ($id): int => (int) $id)
                ->all();

            $deletableTenantIds = array_values(array_diff($this->createdTenantIds, $tenantIdsWithLedger));
            if ($deletableTenantIds !== []) {
                DB::table('tenants')->whereIn('id', $deletableTenantIds)->delete();
            }
            $this->createdTenantIds = [];
        }

        foreach ($this->cacheKeysToClean as $key) {
            Cache::forget($key);
        }
        $this->cacheKeysToClean = [];

        PostgresTenantGuc::setSuperAdmin(false);
        $tenantContext->setSuperAdmin(false);

        parent::tearDown();
    }

    private function createTenant(string $name): Tenant
    {
        $slug = Str::slug($name).'-'.Str::lower(Str::random(6));
        $tenant = Tenant::query()->create([
            'name' => $name,
            'slug' => $slug,
            'status' => 'active',
            'contact_email' => "support@{$slug}.example.test",
            'contact_phone' => '+8801700000123',
        ]);
        $this->createdTenantIds[] = (int) $tenant->id;

        return $tenant;
    }

    /**
     * @return array{user: User, token: string}
     */
    private function createUserWithToken(int $tenantId, string $role, string $name): array
    {
        $plainToken = 'tok_'.Str::random(40);
        $user = new User;
        $user->forceFill([
            'tenant_id' => $tenantId,
            'name' => $name,
            'email' => Str::slug($name).'-'.Str::lower(Str::random(6)).'@example.test',
            'password' => bcrypt('SecretPass123!'),
            'role' => $role,
            'status' => 'active',
        ]);
        $user->api_token = $plainToken;
        $user->save();
        $this->createdUserIds[] = (int) $user->id;

        return ['user' => $user, 'token' => $plainToken];
    }

    private function createSubscriber(int $tenantId, string $username, string $phone = '01711223344'): Subscriber
    {
        PostgresTenantGuc::set($tenantId);
        $subscriberId = (string) Str::uuid();
        $subscriber = Subscriber::withoutGlobalScopes()->create([
            'subscriber_id' => $subscriberId,
            'tenant_id' => $tenantId,
            'username' => $username,
            'phone_number' => $phone,
            'status' => 'active',
        ]);
        $this->createdSubscriberIds[] = $subscriberId;

        return $subscriber;
    }

    private function createCollection(
        int $tenantId,
        int $collectorId,
        string $subscriberId,
        string $amountBdt = '1500.50',
        ?string $depositReference = 'BANK-DEP-2026-987654',
    ): CashCollection {
        PostgresTenantGuc::set($tenantId);
        $collectionId = (string) Str::uuid();
        $receiptNumber = 'RCP-THM-'.strtoupper(Str::random(8));

        $collection = CashCollection::withoutGlobalScopes()->create([
            'collection_id' => $collectionId,
            'tenant_id' => $tenantId,
            'collector_id' => $collectorId,
            'subscriber_id' => $subscriberId,
            'zone_id' => 7,
            'receipt_number' => $receiptNumber,
            'amount_bdt' => $amountBdt,
            'collected_at' => now(),
            'notes' => 'Field cash receipt test',
        ]);

        if ($depositReference !== null) {
            $collection->forceFill([
                'status' => CashCollection::STATUS_DEPOSITED,
                'deposit_reference' => $depositReference,
                'deposited_at' => now(),
            ])->save();
        }

        $this->createdCollectionIds[] = $collectionId;

        return $collection->fresh() ?? $collection;
    }

    public function test_authorized_tenant_user_retrieves_valid_thermal_receipt_payload(): void
    {
        $this->runMigrations();

        $tenant = $this->createTenant('Dhaka Fiber Net');
        $collectorData = $this->createUserWithToken((int) $tenant->id, RbacService::ROLE_BILLING_CLERK, 'Rahim Collector');
        $clerkData = $this->createUserWithToken((int) $tenant->id, RbacService::ROLE_BILLING_CLERK, 'Karim Clerk');
        $subscriber = $this->createSubscriber((int) $tenant->id, 'sub_dhaka_001');
        $collection = $this->createCollection(
            tenantId: (int) $tenant->id,
            collectorId: (int) $collectorData['user']->id,
            subscriberId: (string) $subscriber->subscriber_id,
            amountBdt: '1500.50',
            depositReference: 'BANK-DEP-2026-987654',
        );

        $response = $this->withHeaders([
            'Authorization' => 'Bearer '.$clerkData['token'],
        ])->getJson("/api/v1/cash-collections/{$collection->collection_id}/receipt?paper_width=58mm");

        $response->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.format', 'thermal')
            ->assertJsonPath('data.paper_width', '58mm')
            ->assertJsonPath('data.line_width', 32)
            ->assertJsonPath('data.header.tenant_id', (int) $tenant->id)
            ->assertJsonPath('data.header.isp_name', 'Dhaka Fiber Net')
            ->assertJsonPath('data.collection_id', $collection->collection_id)
            ->assertJsonPath('data.receipt_number', $collection->receipt_number)
            ->assertJsonPath('data.currency', 'BDT')
            ->assertJsonPath('data.amount_bdt', '1500.50')
            ->assertJsonPath('data.status', 'deposited')
            ->assertJsonPath('data.subscriber.id', $subscriber->subscriber_id)
            ->assertJsonPath('data.subscriber.name', 'sub_dhaka_001')
            ->assertJsonPath('data.collector.id', (int) $collectorData['user']->id)
            ->assertJsonPath('data.collector.name', 'Rahim Collector')
            ->assertJsonPath('data.reference', '********7654');

        // Exact decimal string check (not JSON float/int).
        $this->assertSame('1500.50', $response->json('data.amount_bdt'));
        $this->assertIsString($response->json('data.amount_bdt'));
        $this->assertNotEmpty($response->json('data.collected_at'));
        $this->assertIsArray($response->json('data.lines'));

        // Raw deposit reference & secrets must never be exposed.
        $rawJson = $response->getContent() ?: '';
        $this->assertStringNotContainsString('BANK-DEP-2026-987654', $rawJson);
        $this->assertStringNotContainsString('api_token', $rawJson);
        $this->assertStringNotContainsString('password', $rawJson);
    }

    public function test_cross_tenant_and_unauthorized_users_are_blocked(): void
    {
        $this->runMigrations();

        $tenantA = $this->createTenant('Tenant A ISP');
        $tenantB = $this->createTenant('Tenant B ISP');

        $clerkA = $this->createUserWithToken((int) $tenantA->id, RbacService::ROLE_BILLING_CLERK, 'Clerk A');
        $clerkB = $this->createUserWithToken((int) $tenantB->id, RbacService::ROLE_BILLING_CLERK, 'Clerk B');
        $nocViewerA = $this->createUserWithToken((int) $tenantA->id, RbacService::ROLE_NOC_ENGINEER, 'NOC A');

        $subscriberA = $this->createSubscriber((int) $tenantA->id, 'sub_tenant_a');
        $collectionA = $this->createCollection(
            tenantId: (int) $tenantA->id,
            collectorId: (int) $clerkA['user']->id,
            subscriberId: (string) $subscriberA->subscriber_id,
            amountBdt: '999.00',
        );

        // Unauthenticated -> 401
        $this->getJson("/api/v1/cash-collections/{$collectionA->collection_id}/receipt")
            ->assertStatus(401);

        // Cross-tenant user requesting Tenant A's collection -> 404 (tenant-scoped query hides record)
        $this->withHeaders([
            'Authorization' => 'Bearer '.$clerkB['token'],
        ])->getJson("/api/v1/cash-collections/{$collectionA->collection_id}/receipt")
            ->assertStatus(404);

        // Cross-tenant user attempting X-Tenant-ID impersonation -> 403
        $this->withHeaders([
            'Authorization' => 'Bearer '.$clerkB['token'],
            'X-Tenant-ID' => (string) $tenantA->id,
        ])->getJson("/api/v1/cash-collections/{$collectionA->collection_id}/receipt")
            ->assertStatus(403);

        // Same-tenant user lacking cash_collections.view permission -> 403
        $this->withHeaders([
            'Authorization' => 'Bearer '.$nocViewerA['token'],
        ])->getJson("/api/v1/cash-collections/{$collectionA->collection_id}/receipt")
            ->assertStatus(403);

        // Invalid paper_width -> 422
        $this->withHeaders([
            'Authorization' => 'Bearer '.$clerkA['token'],
        ])->getJson("/api/v1/cash-collections/{$collectionA->collection_id}/receipt?paper_width=120mm")
            ->assertStatus(422);
    }

    public function test_sms_confirmation_job_dispatched_async_on_cash_collection_with_tenant_scope_and_idempotency(): void
    {
        $this->runMigrations();
        Queue::fake();

        $tenant = $this->createTenant('SMS Hook ISP');
        $cashier = $this->createUserWithToken((int) $tenant->id, RbacService::ROLE_BILLING_CLERK, 'Cashier One');
        $subscriber = $this->createSubscriber((int) $tenant->id, 'sub_sms_001', '01712345678');

        PostgresTenantGuc::set((int) $tenant->id);
        foreach ([
            ['code' => LedgerAccount::CODE_CASH_MFS_CLEARING, 'name' => 'Cash & MFS Clearing', 'type' => 'asset', 'normal_balance' => 'debit'],
            ['code' => LedgerAccount::CODE_ACCOUNTS_RECEIVABLE, 'name' => 'Accounts Receivable', 'type' => 'asset', 'normal_balance' => 'debit'],
        ] as $account) {
            LedgerAccount::updateOrInsert(
                ['tenant_id' => (int) $tenant->id, 'code' => $account['code']],
                array_merge($account, ['tenant_id' => (int) $tenant->id, 'is_active' => true])
            );
        }
        $invoiceId = (string) Str::uuid();
        Invoice::withoutGlobalScopes()->create([
            'invoice_id' => $invoiceId,
            'tenant_id' => (int) $tenant->id,
            'subscriber_id' => (string) $subscriber->subscriber_id,
            'amount_bdt' => '1200.25',
            'vat_bdt' => '0.00',
            'total_bdt' => '1200.25',
            'status' => 'unpaid',
            'due_date' => now()->addDays(7)->toDateString(),
        ]);
        $this->createdInvoiceIds[] = $invoiceId;

        $cashdesk = app(CashdeskService::class);
        $shift = $cashdesk->openShift((int) $tenant->id, (int) $cashier['user']->id, 500.0);
        $this->createdShiftIds[] = (string) $shift->shift_id;

        $collection = $cashdesk->collectCashPayment(
            shiftId: (string) $shift->shift_id,
            subscriberId: (string) $subscriber->subscriber_id,
            invoiceId: $invoiceId,
            amountBdt: 1200.25,
        );
        $this->createdCollectionIds[] = (string) $collection->collection_id;
        $this->createdPaymentIds = array_merge(
            $this->createdPaymentIds,
            DB::table('payments')
                ->where('tenant_id', (int) $tenant->id)
                ->where('invoice_id', $invoiceId)
                ->pluck('payment_id')
                ->all()
        );

        Queue::assertPushed(SendCashCollectionSmsJob::class, 1);
        Queue::assertPushed(SendCashCollectionSmsJob::class, function (SendCashCollectionSmsJob $job) use ($tenant, $collection, $subscriber): bool {
            return $job->tenantId === (int) $tenant->id
                && $job->collectionId === (string) $collection->collection_id
                && $job->receiptNumber === (string) $collection->receipt_number
                && $job->amountBdt === '1200.25'
                && $job->recipientMobile === '01712345678'
                && $job->subscriberId === (string) $subscriber->subscriber_id
                && $job->uniqueId() === "cash-collection-sms:{$tenant->id}:{$collection->collection_id}";
        });
    }

    public function test_sms_job_idempotency_prevents_duplicate_send_and_never_logs_secrets(): void
    {
        $tenantId = 900455;
        $collectionId = (string) Str::uuid();
        $idempotencyKey = "cash-collection-sms:{$tenantId}:{$collectionId}";
        $this->cacheKeysToClean = [
            "sms:sent:{$idempotencyKey}",
            "sms:claim:{$idempotencyKey}",
        ];

        $delivery = new SmsDelivery;
        $delivery->forceFill([
            'sms_delivery_id' => 'sms_test_001',
            'status' => 'sent',
        ]);

        $smsService = Mockery::mock(SmsDeliveryService::class);
        $smsService->shouldReceive('send')
            ->once()
            ->with(
                null,
                '01712345678',
                'Payment received: BDT 750.00. Receipt: RCP-IDEM-001. Thank you.',
                'cash_collection_confirmation',
                [
                    'tenant_id' => $tenantId,
                    'collection_id' => $collectionId,
                    'idempotency_key' => $idempotencyKey,
                ]
            )
            ->andReturn($delivery);

        $loggedContexts = [];
        Log::spy();

        $job = new SendCashCollectionSmsJob(
            tenantId: $tenantId,
            collectionId: $collectionId,
            receiptNumber: 'RCP-IDEM-001',
            amountBdt: '750.00',
            recipientMobile: '01712345678',
        );

        // First execution sends SMS and stores idempotency marker.
        $job->handle($smsService);
        // Second execution MUST skip sending (Mockery ->once() enforces this).
        $job->handle($smsService);

        $this->assertTrue(Cache::has("sms:sent:{$idempotencyKey}"));

        Log::shouldHaveReceived('info')->withArgs(function (string $message, array $context = []) use (&$loggedContexts): bool {
            $loggedContexts[] = $context;
            $serialized = json_encode($context) ?: '';

            return ! str_contains($serialized, 'api_key')
                && ! str_contains($serialized, 'secret')
                && ! str_contains($serialized, 'password');
        })->atLeast()->once();

        $this->assertNotEmpty($loggedContexts);
    }
}
