<?php

declare(strict_types=1);

namespace Tests\Feature\Radius;

use App\Jobs\SendRadiusCoaJob;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;
use Throwable;

class TransactionalCoaAfterCommitTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->configureRedisQueue();
        $this->flushRadiusCoaQueue();
    }

    protected function tearDown(): void
    {
        try {
            $this->flushRadiusCoaQueue();
        } catch (Throwable) {
            // ignore cleanup failures
        }

        parent::tearDown();
    }

    public function test_redis_and_database_queue_connections_enable_after_commit(): void
    {
        $this->assertTrue(config('queue.connections.redis.after_commit'));
        $this->assertTrue(config('queue.connections.database.after_commit'));
    }

    public function test_rollback_discards_dispatched_coa_job_before_it_reaches_the_queue(): void
    {
        $payload = $this->jobPayload('rollback');

        try {
            DB::transaction(function () use ($payload): void {
                SendRadiusCoaJob::dispatch(...$payload);
                throw new RuntimeException('force rollback');
            });
            $this->fail('Expected RuntimeException to roll back the transaction.');
        } catch (RuntimeException $e) {
            $this->assertSame('force rollback', $e->getMessage());
        }

        // Real non-sync Redis connection: after_commit must prevent any push on rollback.
        $this->assertSame(0, Queue::connection('redis')->size(SendRadiusCoaJob::QUEUE_NAME));
    }

    public function test_commit_pushes_coa_job_onto_radius_coa_queue_exactly_once(): void
    {
        Queue::fake([SendRadiusCoaJob::class]);

        $payload = $this->jobPayload('commit-fake');

        DB::transaction(function () use ($payload): void {
            SendRadiusCoaJob::dispatch(...$payload);
        });

        Queue::assertPushed(SendRadiusCoaJob::class, 1);
        Queue::assertPushedOn(SendRadiusCoaJob::QUEUE_NAME, SendRadiusCoaJob::class, function (SendRadiusCoaJob $job) use ($payload): bool {
            $this->assertSame($payload['tenantId'], $job->tenantId);
            $this->assertSame($payload['subscriberId'], $job->subscriberId);
            $this->assertSame($payload['username'], $job->username);
            $this->assertSame($payload['action'], $job->action);

            return true;
        });
    }

    public function test_commit_defers_real_redis_push_until_transaction_commits(): void
    {
        $payload = $this->jobPayload('commit-real');

        DB::transaction(function () use ($payload): void {
            SendRadiusCoaJob::dispatch(...$payload);

            // Still inside the transaction: after_commit must hold the push back.
            $this->assertSame(0, Queue::connection('redis')->size(SendRadiusCoaJob::QUEUE_NAME));
        });

        $this->assertSame(1, Queue::connection('redis')->size(SendRadiusCoaJob::QUEUE_NAME));
    }

    /**
     * @return array{tenantId: int, subscriberId: string, username: string, action: string, nasId: int|null, rateLimit: string|null, reason: string, version: string}
     */
    private function jobPayload(string $prefix): array
    {
        return [
            'tenantId' => 1,
            'subscriberId' => 'tx-coa-'.Str::lower(Str::random(8)),
            'username' => 'tx_coa_'.Str::lower(Str::random(6)),
            'action' => SendRadiusCoaJob::ACTION_DISCONNECT,
            'nasId' => null,
            'rateLimit' => null,
            'reason' => 'transactional_after_commit_test',
            'version' => $prefix.'-'.Str::uuid()->toString(),
        ];
    }

    private function configureRedisQueue(): void
    {
        config([
            'queue.default' => 'redis',
            'queue.connections.redis.after_commit' => true,
        ]);

        try {
            Redis::connection('default')->ping();
        } catch (Throwable) {
            // Local test Redis runs without requirepass while .env may still carry a password.
            config(['database.redis.default.password' => null]);
            Redis::purge('default');
            Redis::connection('default')->ping();
        }
    }

    private function flushRadiusCoaQueue(): void
    {
        $redis = Redis::connection('default');
        $queue = SendRadiusCoaJob::QUEUE_NAME;

        foreach ([
            "queues:{$queue}",
            "queues:{$queue}:reserved",
            "queues:{$queue}:delayed",
            "queues:{$queue}:notify",
        ] as $key) {
            $redis->del($key);
        }
    }
}
