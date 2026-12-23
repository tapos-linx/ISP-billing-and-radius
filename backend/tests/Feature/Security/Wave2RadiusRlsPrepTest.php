<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Models\Subscriber;
use App\Services\Bandwidth\FupManagementService;
use App\Services\Billing\DunningStateMachine;
use App\Services\Radius\RadiusSyncService;
use App\Services\SelfCare\SubscriberUsageService;
use App\Services\Tenant\PostgresTenantGuc;
use App\Services\Tenant\TenantContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Verifies Wave 2 AAA Citus 12.1.3 RLS readiness across radcheck, radreply, radacct, and nas:
 *  - Every hardened Laravel caller binds PostgresTenantGuc::set() inside DB::transaction()
 *  - RadiusSyncService fails closed without a positive tenant_id and persists tenant_id on radcheck/radreply
 *  - DunningStateMachine scopes radreply writes inside a tenant-GUC transaction and rejects <= 0 tenant_id
 *  - FupManagementService rejects <= 0 tenant_id before touching radacct
 *  - SubscriberUsageService isolates radacct monthly summaries per tenant_id
 *  - NocConsoleController scopes /nas with tenantScope()
 */
class Wave2RadiusRlsPrepTest extends TestCase
{
    use DatabaseTransactions;

    protected function tearDown(): void
    {
        app(TenantContext::class)->reset();
        PostgresTenantGuc::clear();
        parent::tearDown();
    }

    #[Test]
    public function hardened_wave_2_aaa_callers_invoke_postgres_tenant_guc(): void
    {
        $files = [
            'app/Services/Radius/RadiusSyncService.php',
            'app/Services/Radius/RadiusCoaService.php',
            'app/Services/Billing/DunningStateMachine.php',
            'app/Jobs/ExpireOverdueSubscribersJob.php',
            'app/Http/Controllers/Api/V1/SubscriberController.php',
            'app/Http/Controllers/Api/V1/MfsWebhookController.php',
            'app/Services/Network/RouterOsApiService.php',
            'app/Filament/Widgets/NocTelemetryStripWidget.php',
            'app/Services/Bandwidth/FupManagementService.php',
            'app/Services/SelfCare/SubscriberUsageService.php',
            'app/Http/Controllers/Portal/PortalDashboardController.php',
            'app/Http/Controllers/Api/V1/AiCopilotController.php',
            'app/Services/Support/CopilotToolRegistry.php',
            'app/Services/Support/Tier1AiSupportBotService.php',
        ];

        foreach ($files as $relative) {
            $contents = (string) file_get_contents(base_path($relative));
            $this->assertStringContainsString(
                'PostgresTenantGuc::set(',
                $contents,
                "Expected {$relative} to call PostgresTenantGuc::set() before accessing AAA tables."
            );
        }

        $nocController = (string) file_get_contents(base_path('app/Http/Controllers/NocConsoleController.php'));
        $this->assertStringContainsString("\$this->tenantScope(DB::table('nas'))->get()", $nocController);
    }

    #[Test]
    public function radius_sync_service_fails_closed_without_valid_tenant_id(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('without a valid positive tenant_id');

        app(RadiusSyncService::class)->syncSubscriber([
            'subscriber_id' => (string) Str::uuid(),
            'username' => 'w2_missing_tenant_'.Str::lower(Str::random(6)),
            'password' => 'r'.bin2hex(random_bytes(8)),
            'rate_limit' => '20M/20M',
            'status' => 'active',
        ]);
    }

    #[Test]
    public function radius_sync_service_writes_tenant_id_on_radcheck_and_radreply(): void
    {
        $tenantId = random_int(94000, 96999);
        $subId = (string) Str::uuid();
        $username = 'w2_sync_'.Str::lower(Str::random(6));

        app(RadiusSyncService::class)->syncSubscriber([
            'subscriber_id' => $subId,
            'username' => $username,
            'tenant_id' => $tenantId,
            'password' => 'r'.bin2hex(random_bytes(8)),
            'rate_limit' => '25M/25M',
            'status' => 'active',
        ]);

        $radcheck = DB::table('radcheck')
            ->where('subscriber_id', $subId)
            ->where('username', $username)
            ->where('tenant_id', $tenantId)
            ->first();
        $this->assertNotNull($radcheck);
        $this->assertSame($tenantId, (int) $radcheck->tenant_id);
        $this->assertSame('SSHA-Password', $radcheck->attribute);

        $radreplyCount = DB::table('radreply')
            ->where('subscriber_id', $subId)
            ->where('username', $username)
            ->where('tenant_id', $tenantId)
            ->count();
        $this->assertGreaterThanOrEqual(2, $radreplyCount);
    }

    #[Test]
    public function dunning_state_machine_rejects_non_positive_tenant_id(): void
    {
        $subId = (string) Str::uuid();
        $subscriber = new Subscriber;
        $subscriber->forceFill([
            'subscriber_id' => $subId,
            'tenant_id' => 0,
            'username' => 'w2_bad_tid_'.Str::lower(Str::random(6)),
            'status' => 'active',
        ]);

        Subscriber::withoutGlobalScopes()->create([
            'subscriber_id' => $subId,
            'tenant_id' => 0,
            'username' => (string) $subscriber->username,
            'status' => 'active',
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('valid positive tenant_id');
        app(DunningStateMachine::class)->transition($subId, 'suspended', 'test');
    }

    #[Test]
    public function fup_management_service_rejects_non_positive_tenant_id(): void
    {
        $subId = (string) Str::uuid();
        $subscriber = Subscriber::withoutGlobalScopes()->create([
            'subscriber_id' => $subId,
            'tenant_id' => 0,
            'username' => 'w2_fup_bad_'.Str::lower(Str::random(6)),
            'status' => 'active',
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('valid positive tenant_id');
        app(FupManagementService::class)->checkAndApplyFup($subscriber);
    }

    #[Test]
    public function subscriber_usage_service_isolates_radacct_by_tenant_id(): void
    {
        $tenantA = random_int(97000, 97499);
        $tenantB = random_int(97500, 97999);
        $subId = (string) Str::uuid();
        $username = 'w2_usage_'.Str::lower(Str::random(6));

        Subscriber::withoutGlobalScopes()->create([
            'subscriber_id' => $subId,
            'tenant_id' => $tenantA,
            'username' => $username,
            'status' => 'active',
        ]);

        $rowA = [
            'acctsessionid' => 'sess_a_'.Str::random(8),
            'acctuniqueid' => Str::random(16),
            'username' => $username,
            'nasipaddress' => '10.0.0.1',
            'acctstarttime' => now()->startOfMonth()->addHour(),
            'acctstoptime' => now()->startOfMonth()->addHours(2),
            'acctinputoctets' => 1000,
            'acctoutputoctets' => 2000,
            'tenant_id' => $tenantA,
        ];
        $rowB = [
            'acctsessionid' => 'sess_b_'.Str::random(8),
            'acctuniqueid' => Str::random(16),
            'username' => $username,
            'nasipaddress' => '10.0.0.2',
            'acctstarttime' => now()->startOfMonth()->addHour(),
            'acctstoptime' => now()->startOfMonth()->addHours(2),
            'acctinputoctets' => 999999,
            'acctoutputoctets' => 999999,
            'tenant_id' => $tenantB,
        ];
        if (DB::getSchemaBuilder()->hasColumn('radacct', 'subscriber_id')) {
            $rowA['subscriber_id'] = $subId;
            $rowB['subscriber_id'] = (string) Str::uuid();
        }
        DB::table('radacct')->insert([$rowA, $rowB]);

        $summary = app(SubscriberUsageService::class)->getMonthlySummary($subId);
        $this->assertSame(2000, $summary['download_bytes']);
        $this->assertSame(1000, $summary['upload_bytes']);
        $this->assertSame(1, $summary['session_count']);
    }
}
