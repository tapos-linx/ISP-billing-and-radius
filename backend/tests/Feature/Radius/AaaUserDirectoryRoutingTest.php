<?php

declare(strict_types=1);

namespace Tests\Feature\Radius;

use App\Services\Radius\RadiusSyncService;
use App\Services\Tenant\PostgresTenantGuc;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class AaaUserDirectoryRoutingTest extends TestCase
{
    use DatabaseTransactions;

    public function test_same_username_across_tenants_is_strictly_isolated(): void
    {
        $service = new RadiusSyncService;
        $sharedUsername = 'shared_aaa_'.Str::lower(Str::random(6));
        $subOne = (string) Str::uuid();
        $subTwo = (string) Str::uuid();

        $service->syncSubscriber([
            'subscriber_id' => $subOne,
            'username' => $sharedUsername,
            'password' => 'TenantOnePass@2026',
            'rate_limit' => '20M/20M',
            'status' => 'active',
            'tenant_id' => 1,
        ]);

        $service->syncSubscriber([
            'subscriber_id' => $subTwo,
            'username' => $sharedUsername,
            'password' => 'TenantTwoPass@2026',
            'rate_limit' => '50M/50M',
            'status' => 'active',
            'tenant_id' => 2,
        ]);

        // Fail-closed with cleared context.
        PostgresTenantGuc::clear();
        $this->assertSame(
            0,
            DB::table('aaa_user_directory')->where('username', $sharedUsername)->count()
        );

        // Tenant 1 sees ONLY tenant 1's subscriber_id and credentials.
        PostgresTenantGuc::set(1);
        $rowsOne = DB::table('aaa_user_directory')->where('username', $sharedUsername)->get();
        $this->assertCount(1, $rowsOne);
        $this->assertSame(1, (int) $rowsOne[0]->tenant_id);
        $this->assertSame($subOne, (string) $rowsOne[0]->subscriber_id);

        $checkOne = DB::table('radcheck')
            ->where('tenant_id', 1)
            ->where('subscriber_id', (string) $rowsOne[0]->subscriber_id)
            ->where('username', $sharedUsername)
            ->get();
        $this->assertCount(1, $checkOne);
        $this->assertSame($subOne, (string) $checkOne[0]->subscriber_id);

        // Tenant 2 sees ONLY tenant 2's subscriber_id and credentials.
        PostgresTenantGuc::set(2);
        $rowsTwo = DB::table('aaa_user_directory')->where('username', $sharedUsername)->get();
        $this->assertCount(1, $rowsTwo);
        $this->assertSame(2, (int) $rowsTwo[0]->tenant_id);
        $this->assertSame($subTwo, (string) $rowsTwo[0]->subscriber_id);

        $checkTwo = DB::table('radcheck')
            ->where('tenant_id', 2)
            ->where('subscriber_id', (string) $rowsTwo[0]->subscriber_id)
            ->where('username', $sharedUsername)
            ->get();
        $this->assertCount(1, $checkTwo);
        $this->assertSame($subTwo, (string) $checkTwo[0]->subscriber_id);
        $this->assertNotSame($checkOne[0]->value, $checkTwo[0]->value);
    }

    public function test_radius_sync_service_maintains_directory_lifecycle(): void
    {
        $service = new RadiusSyncService;
        $subId = (string) Str::uuid();
        $initialUser = 'dir_init_'.Str::lower(Str::random(6));
        $renamedUser = 'dir_ren_'.Str::lower(Str::random(6));

        // 1. Create (active)
        $service->syncSubscriber([
            'subscriber_id' => $subId,
            'username' => $initialUser,
            'password' => 'LifecyclePass@2026',
            'rate_limit' => '20M/20M',
            'status' => 'active',
            'tenant_id' => 1,
        ]);

        PostgresTenantGuc::set(1);
        $row = DB::table('aaa_user_directory')
            ->where('tenant_id', 1)
            ->where('username', $initialUser)
            ->first();
        $this->assertNotNull($row);
        $this->assertSame($subId, (string) $row->subscriber_id);
        $this->assertSame('active', $row->status);

        // 2. Suspend
        $service->syncSubscriber([
            'subscriber_id' => $subId,
            'username' => $initialUser,
            'password' => 'LifecyclePass@2026',
            'rate_limit' => '128k/128k',
            'status' => 'suspended',
            'tenant_id' => 1,
        ]);
        PostgresTenantGuc::set(1);
        $this->assertSame(
            'suspended',
            DB::table('aaa_user_directory')->where('tenant_id', 1)->where('username', $initialUser)->value('status')
        );

        // 3. Restore
        $service->syncSubscriber([
            'subscriber_id' => $subId,
            'username' => $initialUser,
            'password' => 'LifecyclePass@2026',
            'rate_limit' => '20M/20M',
            'status' => 'active',
            'tenant_id' => 1,
        ]);
        PostgresTenantGuc::set(1);
        $this->assertSame(
            'active',
            DB::table('aaa_user_directory')->where('tenant_id', 1)->where('username', $initialUser)->value('status')
        );

        // 4. Rename (old username purged, new username created)
        $service->syncSubscriber([
            'subscriber_id' => $subId,
            'username' => $renamedUser,
            'password' => 'LifecyclePass@2026',
            'rate_limit' => '20M/20M',
            'status' => 'active',
            'tenant_id' => 1,
        ]);
        PostgresTenantGuc::set(1);
        $this->assertSame(
            0,
            DB::table('aaa_user_directory')->where('tenant_id', 1)->where('username', $initialUser)->count()
        );
        $this->assertSame(
            $subId,
            (string) DB::table('aaa_user_directory')->where('tenant_id', 1)->where('username', $renamedUser)->value('subscriber_id')
        );

        // 5. Delete
        $service->removeSubscriberDirectory(1, $subId, $renamedUser);
        PostgresTenantGuc::set(1);
        $this->assertSame(
            0,
            DB::table('aaa_user_directory')->where('tenant_id', 1)->where('subscriber_id', $subId)->count()
        );
    }
}
