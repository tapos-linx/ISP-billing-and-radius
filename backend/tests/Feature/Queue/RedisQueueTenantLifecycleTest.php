<?php

declare(strict_types=1);

namespace Tests\Feature\Queue;

use App\Jobs\TenantBindingExceptionJob;
use App\Jobs\TenantBindingNullTenantJob;
use App\Jobs\TenantBindingSuccessJob;
use App\Models\Tenant;
use App\Services\Tenant\TenantContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;

final class RedisQueueTenantLifecycleTest extends TestCase
{
    use DatabaseTransactions;

    private TenantContext $tenantContext;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenantContext = app(TenantContext::class);
        $this->tenantContext->reset();

        try {
            $pong = Redis::connection('default')->ping();
            if ($pong !== true && $pong !== 'PONG' && $pong !== '+PONG') {
                if (getenv('CI')) {
                    $this->fail('Redis not reachable in CI environment.');
                } else {
                    $this->markTestSkipped('Redis did not respond to PING.');
                }
            }
        } catch (\Throwable $e) {
            if (getenv('CI')) {
                $this->fail('Redis not available for integration test: '.$e->getMessage());
            } else {
                $this->markTestSkipped('Redis not available for integration test: '.$e->getMessage());
            }
        }

        config(['queue.default' => 'redis']);
        $this->flushRedisQueue();
    }

    protected function tearDown(): void
    {
        $this->tenantContext->reset();
        try {
            $this->flushRedisQueue();
        } catch (\Throwable) {
        }
        parent::tearDown();
    }

    private function flushRedisQueue(): void
    {
        $redis = Redis::connection('default');
        foreach (['queues:default', 'queues:default:reserved', 'queues:default:delayed', 'queues:default:notify'] as $key) {
            $redis->del($key);
        }
    }

    public function test_successful_job_binds_and_resets_tenant_context_via_redis_worker(): void
    {
        $tenantA = Tenant::firstOrCreate(
            ['slug' => 'test-tenant-redis-success'],
            ['name' => 'Test Tenant Success', 'type' => 'enterprise', 'status' => 'active']
        );

        TenantBindingSuccessJob::dispatch((int) $tenantA->id);

        $this->assertSame(1, Queue::connection('redis')->size('default'), 'Job must be queued on Redis before worker execution.');

        $worker = app('queue.worker');
        $worker->runNextJob('redis', 'default', new WorkerOptions(maxTries: 1));

        $this->assertSame(0, Queue::connection('redis')->size('default'), 'Job must be popped from Redis after execution.');
        $this->assertNull($this->tenantContext->getTenantId(), 'TenantContext must be reset to null after job completion.');
    }

    public function test_exception_and_retry_reset_tenant_context_via_redis_worker(): void
    {
        $tenantA = Tenant::firstOrCreate(
            ['slug' => 'test-tenant-redis-exception'],
            ['name' => 'Test Tenant Exception', 'type' => 'enterprise', 'status' => 'active']
        );

        TenantBindingExceptionJob::dispatch((int) $tenantA->id);
        $this->assertSame(1, Queue::connection('redis')->size('default'));

        $worker = app('queue.worker');

        // Attempt 1 throws; finally block must still clear TenantContext
        $worker->runNextJob('redis', 'default', new WorkerOptions(maxTries: 2, sleep: 0));
        $this->assertNull($this->tenantContext->getTenantId(), 'TenantContext must be reset even when job throws an exception.');

        // Drain retry if re-queued and verify context remains clean
        if (Queue::connection('redis')->size('default') > 0) {
            $worker->runNextJob('redis', 'default', new WorkerOptions(maxTries: 2, sleep: 0));
            $this->assertNull($this->tenantContext->getTenantId(), 'TenantContext must remain null after retry.');
        }

        // Subsequent non-tenant job on the same worker must see null TenantContext
        TenantBindingNullTenantJob::dispatch();
        $worker->runNextJob('redis', 'default', new WorkerOptions(maxTries: 1));
        $this->assertNull($this->tenantContext->getTenantId());
    }

    public function test_worker_reuse_across_tenants_never_leaks_context(): void
    {
        $tenant1 = Tenant::firstOrCreate(
            ['slug' => 'test-tenant-redis-worker-1'],
            ['name' => 'Tenant 1', 'type' => 'enterprise', 'status' => 'active']
        );
        $tenant2 = Tenant::firstOrCreate(
            ['slug' => 'test-tenant-redis-worker-2'],
            ['name' => 'Tenant 2', 'type' => 'residential', 'status' => 'active']
        );

        TenantBindingSuccessJob::dispatch((int) $tenant1->id);
        TenantBindingSuccessJob::dispatch((int) $tenant2->id);
        TenantBindingNullTenantJob::dispatch();

        $this->assertSame(3, Queue::connection('redis')->size('default'));

        $worker = app('queue.worker');

        // Job A (Tenant 1)
        $worker->runNextJob('redis', 'default', new WorkerOptions(maxTries: 1));
        $this->assertNull($this->tenantContext->getTenantId(), 'TenantContext must be null after Job A.');

        // Job B (Tenant 2)
        $worker->runNextJob('redis', 'default', new WorkerOptions(maxTries: 1));
        $this->assertNull($this->tenantContext->getTenantId(), 'TenantContext must be null after Job B.');

        // Job C (Non-tenant job)
        $worker->runNextJob('redis', 'default', new WorkerOptions(maxTries: 1));
        $this->assertNull($this->tenantContext->getTenantId(), 'TenantContext must be null after Job C.');
        $this->assertSame(0, Queue::connection('redis')->size('default'));
    }
}
