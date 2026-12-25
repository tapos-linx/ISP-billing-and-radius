<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\ImportBatch;
use App\Models\Subscriber;
use App\Services\Rbac\RbacService;
use App\Services\Tenant\PostgresTenantGuc;
use App\Services\Tenant\TenantContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\AuthenticatesApiUsers;
use Tests\TestCase;

/**
 * P1-15: Bulk customer import & migration (ImportController / ImportService /
 * ImportBatch / ImportSubscriberJob).
 */
class BulkSubscriberImportFeatureTest extends TestCase
{
    use AuthenticatesApiUsers;
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        app(TenantContext::class)->reset();
    }

    protected function tearDown(): void
    {
        app(TenantContext::class)->reset();
        parent::tearDown();
    }

    public function test_import_store_returns_401_when_unauthenticated(): void
    {
        $this->postJson('/api/v1/subscribers/import', [
            'file' => UploadedFile::fake()->create('subscribers.csv', 1),
        ])->assertStatus(401);
    }

    public function test_import_store_returns_403_for_role_without_create_permission(): void
    {
        // BillingAuditor has subscribers.view but not subscribers.create.
        $headers = $this->apiAuthHeaders(RbacService::ROLE_BILLING_AUDITOR, 1);

        $this->postJson('/api/v1/subscribers/import', [
            'file' => UploadedFile::fake()->create('subscribers.csv', 1),
        ], $headers)->assertStatus(403);
    }

    public function test_import_store_returns_422_when_file_is_missing(): void
    {
        $headers = $this->apiAuthHeaders(RbacService::ROLE_TENANT_ADMIN, 1);

        $this->postJson('/api/v1/subscribers/import', [], $headers)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['file']);
    }

    public function test_import_store_returns_422_for_invalid_file_mime(): void
    {
        $headers = $this->apiAuthHeaders(RbacService::ROLE_TENANT_ADMIN, 1);

        $this->postJson('/api/v1/subscribers/import', [
            'file' => UploadedFile::fake()->create('subscribers.txt', 1),
        ], $headers)->assertStatus(422);
    }

    public function test_import_store_and_show_happy_path(): void
    {
        Queue::fake();

        $headers = $this->apiAuthHeaders(RbacService::ROLE_TENANT_ADMIN, 1);

        $this->postJson('/api/v1/subscribers/import', [
            'file' => UploadedFile::fake()->createWithContent(
                'subscribers.csv',
                "username,status\nsub_one,active\n"
            ),
            'migration_mode' => false,
        ], $headers)
            ->assertStatus(202)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.total_rows', 1);

        // Batch row created for tenant 1 and fetchable by its batch_id.
        PostgresTenantGuc::set(1);
        $batch = ImportBatch::withoutGlobalScopes()->where('tenant_id', 1)->first();
        $this->assertNotNull($batch);
        $this->assertSame('pending', $batch->status);

        $this->getJson("/api/v1/subscribers/import/{$batch->batch_id}", $headers)
            ->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.batch_id', $batch->batch_id)
            ->assertJsonPath('data.status', 'pending');
    }

    public function test_import_denies_cross_tenant_access_and_scopes_index(): void
    {
        $tenant1Batch = ImportBatch::withoutGlobalScopes()->create([
            'batch_id' => 'import_tenant1_batch',
            'tenant_id' => 1,
            'file_name' => 'tenants.csv',
            'file_path' => 'subscriber-imports/tenants.csv',
            'status' => 'pending',
            'total_rows' => 2,
        ]);

        ImportBatch::withoutGlobalScopes()->create([
            'batch_id' => 'import_tenant2_batch',
            'tenant_id' => 2,
            'file_name' => 'tenants_t2.csv',
            'file_path' => 'subscriber-imports/tenants_t2.csv',
            'status' => 'pending',
            'total_rows' => 3,
        ]);

        $tenant1Headers = $this->apiAuthHeaders(RbacService::ROLE_TENANT_ADMIN, 1);
        $tenant2Headers = $this->apiAuthHeaders(RbacService::ROLE_TENANT_ADMIN, 2);

        // Tenant 2 cannot fetch tenant 1's batch (404 = not found in tenant 2's scope).
        $this->getJson('/api/v1/subscribers/import/import_tenant1_batch', $tenant2Headers)
            ->assertStatus(404);

        // Tenant 1's index lists only tenant 1 batches.
        $this->getJson('/api/v1/subscribers/import', $tenant1Headers)
            ->assertStatus(200)
            ->assertJsonCount(1, 'data');
    }

    public function test_subscriber_can_be_created_for_import_happy_path(): void
    {
        // Exercises the Subscriber row shape ImportService::importRows() writes.
        $subscriber = Subscriber::withoutGlobalScopes()->create([
            'subscriber_id' => (string) Str::uuid(),
            'tenant_id' => 1,
            'username' => 'sub_'.Str::random(8),
            'status' => 'active',
        ]);

        $this->assertNotNull($subscriber->subscriber_id);
        $this->assertSame(1, (int) $subscriber->tenant_id);
    }
}
