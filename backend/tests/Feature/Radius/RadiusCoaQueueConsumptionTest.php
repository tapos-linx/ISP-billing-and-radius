<?php

declare(strict_types=1);

namespace Tests\Feature\Radius;

use App\Jobs\SendRadiusCoaJob;
use App\Models\Nas;
use App\Models\Subscriber;
use App\Models\Tenant;
use App\Services\Network\NasCircuitBreaker;
use App\Services\Radius\RadiusCoaService;
use App\Services\Tenant\PostgresTenantGuc;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

class RadiusCoaQueueConsumptionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['mikrotik.mock' => true]);
    }

    public function test_coa_job_is_dispatched_to_radius_coa_queue_and_consumed_with_mock_transport(): void
    {
        PostgresTenantGuc::setSuperAdmin(true);

        $tenant = null;
        $nas = null;
        $subscriber = null;

        try {
            $tenant = Tenant::create([
                'name' => 'CoA Queue Tenant',
                'slug' => 'coa-queue-'.Str::lower(Str::random(6)),
                'btrc_license_number' => 'BTRC-'.Str::upper(Str::random(6)),
                'status' => 'active',
            ]);

            $nas = Nas::withoutGlobalScopes()->create([
                'tenant_id' => (int) $tenant->id,
                'nasname' => '192.0.2.'.random_int(10, 250),
                'shortname' => 'coa-queue-nas',
                'type' => 'other',
                'ports' => 0,
                'secret' => 'coa-queue-secret',
                'coa_port' => 3799,
                'description' => 'Test CoA Queue NAS',
                'vendor' => 'mikrotik',
                'vendor_type' => 'mikrotik',
            ]);

            $subscriber = Subscriber::withoutGlobalScopes()->create([
                'subscriber_id' => (string) Str::uuid(),
                'tenant_id' => (int) $tenant->id,
                'username' => 'coa_queue_user_'.Str::lower(Str::random(4)),
                'phone_number' => '01700000000',
                'bandwidth_profile' => '10M/10M',
                'status' => 'active',
                'expires_at' => now()->addDays(15),
                'created_at' => now(),
                'nas_id' => (int) $nas->id,
            ]);

            $mockCoa = Mockery::mock(RadiusCoaService::class);
            $mockCoa->shouldReceive('changeBandwidth')
                ->once()
                ->andReturn(true);
            $this->app->instance(RadiusCoaService::class, $mockCoa);

            $circuitBreaker = Mockery::mock(NasCircuitBreaker::class);
            $circuitBreaker->shouldReceive('isOpen')->andReturn(false);
            $this->app->instance(NasCircuitBreaker::class, $circuitBreaker);

            $job = new SendRadiusCoaJob(
                tenantId: (int) $tenant->id,
                subscriberId: (string) $subscriber->subscriber_id,
                username: (string) $subscriber->username,
                action: SendRadiusCoaJob::ACTION_COA_RATE_CHANGE,
                nasId: (int) $nas->id,
                rateLimit: '50M/50M',
                version: 'queue-consumption-v1',
            );

            $this->assertSame(SendRadiusCoaJob::QUEUE_NAME, $job->queue);

            // Sync queue connection executes the job immediately (consumption) with mock transport.
            /** @var RadiusCoaService&MockInterface $mockCoa */
            /** @var NasCircuitBreaker&MockInterface $circuitBreaker */
            $job->handle($mockCoa, $circuitBreaker);

            // Also assert dispatch targets the isolated queue.
            Queue::fake();
            SendRadiusCoaJob::dispatch(
                tenantId: (int) $tenant->id,
                subscriberId: (string) $subscriber->subscriber_id,
                username: (string) $subscriber->username,
                action: SendRadiusCoaJob::ACTION_COA_RATE_CHANGE,
                nasId: (int) $nas->id,
                rateLimit: '50M/50M',
                version: 'queue-consumption-v2',
            )->onQueue(SendRadiusCoaJob::QUEUE_NAME);

            Queue::assertPushedOn(SendRadiusCoaJob::QUEUE_NAME, SendRadiusCoaJob::class);
        } finally {
            if ($subscriber !== null) {
                Subscriber::withoutGlobalScopes()->where('subscriber_id', $subscriber->subscriber_id)->delete();
            }

            if ($nas !== null) {
                Nas::withoutGlobalScopes()->where('id', $nas->id)->delete();
            }

            if ($tenant !== null) {
                Tenant::query()->where('id', $tenant->id)->delete();
            }
        }
    }
}
