<?php

declare(strict_types=1);

namespace Tests\Feature\Radius;

use App\Jobs\SendRadiusCoaJob;
use App\Models\Subscriber;
use App\Services\Network\NasCircuitBreaker;
use App\Services\Radius\ActiveSessionNasResolver;
use App\Services\Radius\RadiusCoaService;
use App\Services\Tenant\PostgresTenantGuc;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\TestCase;

final class ActiveSessionNasResolutionTest extends TestCase
{
    use DatabaseTransactions;

    public function test_only_one_active_session_with_a_tenant_owned_nas_can_resolve(): void
    {
        $tenant = random_int(610000, 619999);
        $identity = [
            'tenant_id' => $tenant,
            'subscriber_id' => (string) Str::uuid(),
            'username' => 'multi_'.Str::random(10),
        ];
        PostgresTenantGuc::set($tenant);
        DB::table('subscribers')->insert($identity);
        $subscriber = Subscriber::withoutGlobalScopes()->where($identity)->sole();
        $resolver = app(ActiveSessionNasResolver::class);
        $device = ['nasname' => '192.0.2.212', 'secret' => Str::random()];
        $id = DB::table('nas')->insertGetId($device + ['tenant_id' => $tenant]);
        $this->assertNull($resolver->resolve($subscriber));

        $session = $identity + ['acctsessionid' => 'active-2', 'nasipaddress' => $device['nasname']];
        DB::table('radacct')->insert($session + ['acctuniqueid' => Str::random(), 'acctstoptime' => now()]);
        $this->assertNull($resolver->resolve($subscriber));
        DB::table('radacct')->insert($session + ['acctuniqueid' => Str::random()]);
        $target = $resolver->resolve($subscriber);
        $this->assertNotNull($target);
        $this->assertSame($id, $target->nasId);
        $this->assertSame('active-2', $target->acctSessionId);

        PostgresTenantGuc::set($tenant + 1);
        DB::table('nas')->insert(['tenant_id' => $tenant + 1, 'nasname' => '192.0.2.213', 'secret' => Str::random()]);
        PostgresTenantGuc::set($tenant);
        DB::table('radacct')->insert($identity + [
            'nasipaddress' => '192.0.2.213', 'acctsessionid' => 'other', 'acctuniqueid' => Str::random(),
        ]);
        $this->assertNull($resolver->resolve($subscriber));
        DB::table('radacct')->where($identity)->where('acctsessionid', 'active-2')->update(['acctstoptime' => now()]);
        $this->assertNull($resolver->resolve($subscriber));

        Log::spy();
        $service = $this->mock(RadiusCoaService::class);
        $service->shouldNotReceive('disconnect', 'disconnectSession');
        $job = new SendRadiusCoaJob($tenant, $identity['subscriber_id'], $identity['username'],
            SendRadiusCoaJob::ACTION_DISCONNECT, nasId: $id, acctSessionId: 'active-2');
        $job->handle($service, app(NasCircuitBreaker::class));
        Log::shouldHaveReceived('warning')->withArgs(
            fn (string $event, array $data) => $event === 'unresolved_session' && $data['reconciliation_required']
        )->once();
    }
}
