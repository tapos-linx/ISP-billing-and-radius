<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Pages\ExecutiveDashboard;
use App\Filament\Resources\Customer360Resource\Pages\ListCustomer360;
use App\Filament\Widgets\ExecutiveKpiOverviewWidget;
use App\Filament\Widgets\RevenueTrendChartWidget;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Subscriber;
use App\Models\Tariff;
use App\Models\Tenant;
use App\Models\Ticket;
use App\Models\User;
use App\Services\Dashboard\ExecutiveKpiProjectionService;
use App\Services\Rbac\RbacService;
use App\Services\Tenant\TenantContext;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Closure;
use Filament\Facades\Filament;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Mockery;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/**
 * Crimson Obsidian Phase 2A — Executive KPI projection, cache isolation,
 * RADIUS freshness, Dhaka month boundaries, and Customer 360 authorization.
 */
class CrimsonObsidianPhase2ATest extends TestCase
{
    private int $tenantSequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        app(TenantContext::class)->reset();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        app(TenantContext::class)->reset();
        parent::tearDown();
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    private function makeUser(string $role, ?int $tenantId): User
    {
        return User::create([
            'name' => "{$role} P2A",
            'email' => strtolower($role).'.'.Str::random(10).'@example.isp',
            'password' => bcrypt('P2A@2026!'),
            'tenant_id' => $tenantId,
            'role' => $role,
            'status' => 'active',
        ]);
    }

    private function newTenant(string $label): Tenant
    {
        $this->tenantSequence++;

        return Tenant::create([
            'name' => "P2A {$label} {$this->tenantSequence}",
            'slug' => 'p2a-'.strtolower($label).'-'.Str::random(8),
            'type' => 'residential',
            'status' => 'active',
        ]);
    }

    private function superAdminContext(): void
    {
        app(TenantContext::class)->setSuperAdmin(true);
    }

    private function actingAsTenant(User $user): void
    {
        $this->actingAs($user);
        app(TenantContext::class)->setTenantId((int) $user->tenant_id);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function insertInvoice(int $tenantId, array $overrides = []): void
    {
        $this->superAdminContext();

        $row = array_merge([
            'invoice_id' => (string) Str::uuid(),
            'tenant_id' => $tenantId,
            'subscriber_id' => (string) Str::uuid(),
            'amount_bdt' => '100.00',
            'subtotal_bdt' => '100.00',
            'vat_rate_percent' => '0.00',
            'vat_amount_bdt' => '0.00',
            'total_bdt' => '100.00',
            'paid_amount_bdt' => '0.00',
            'status' => 'unpaid',
            'due_date' => now()->addDays(5),
            'created_at' => now(),
            'updated_at' => now(),
        ], $overrides);

        DB::table('invoices')->insert($row);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function insertPayment(int $tenantId, array $overrides = []): void
    {
        $this->superAdminContext();

        $row = array_merge([
            'tenant_id' => $tenantId,
            'subscriber_id' => (string) Str::uuid(),
            'invoice_id' => null,
            'amount_bdt' => '50.00',
            'gateway' => 'bkash',
            'trx_id' => 'TRX-'.Str::random(16),
            'status' => 'completed',
            'paid_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ], $overrides);

        DB::table('payments')->insert($row);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function insertRadacct(int $tenantId, array $overrides = []): void
    {
        $this->superAdminContext();

        $row = array_merge([
            'subscriber_id' => (string) Str::uuid(),
            'acctsessionid' => 'sess-'.Str::random(12),
            'acctuniqueid' => Str::random(16),
            'username' => 'user_'.Str::random(6),
            'nasipaddress' => '192.0.2.10',
            'acctstarttime' => now()->subHour(),
            'acctupdatetime' => now()->subMinutes(1),
            'acctstoptime' => null,
            'tenant_id' => $tenantId,
        ], $overrides);

        DB::table('radacct')->insert($row);
    }

    // ------------------------------------------------------------------
    // Cache isolation
    // ------------------------------------------------------------------

    public function test_tenant_a_to_b_and_b_to_a_cache_isolation(): void
    {
        $tenantA = $this->newTenant('A');
        $tenantB = $this->newTenant('B');

        $this->insertInvoice($tenantA->id, ['total_bdt' => '100.00', 'amount_bdt' => '100.00']);
        $this->insertInvoice($tenantB->id, ['total_bdt' => '250.00', 'amount_bdt' => '250.00']);

        $userA = $this->makeUser(RbacService::ROLE_TENANT_ADMIN, $tenantA->id);
        $userB = $this->makeUser(RbacService::ROLE_TENANT_ADMIN, $tenantB->id);

        $service = app(ExecutiveKpiProjectionService::class);

        $this->actingAsTenant($userA);
        $firstA = $service->getMonthlyBilled();
        $this->assertSame('ok', $firstA['status']);
        $this->assertSame('100.00', $firstA['value']);
        $this->assertFalse($firstA['cache_hit']);

        $this->actingAsTenant($userB);
        $firstB = $service->getMonthlyBilled();
        $this->assertSame('ok', $firstB['status']);
        $this->assertSame('250.00', $firstB['value']);
        $this->assertFalse($firstB['cache_hit'], 'Tenant B must not hit Tenant A cache');

        $this->actingAsTenant($userA);
        $secondA = $service->getMonthlyBilled();
        $this->assertSame('ok', $secondA['status']);
        $this->assertSame('100.00', $secondA['value']);
        $this->assertTrue($secondA['cache_hit'], 'Tenant A must hit its own cache after B');

        $keyA = ExecutiveKpiProjectionService::cacheKey((int) $tenantA->id, null, ExecutiveKpiProjectionService::KPI_MONTHLY_BILLED);
        $keyB = ExecutiveKpiProjectionService::cacheKey((int) $tenantB->id, null, ExecutiveKpiProjectionService::KPI_MONTHLY_BILLED);
        $this->assertNotSame($keyA, $keyB);
        $this->assertStringContainsString(':t'.$tenantA->id.':', $keyA);
        $this->assertStringContainsString(':t'.$tenantB->id.':', $keyB);
    }

    public function test_authorized_and_unauthorized_same_tenant_do_not_share_cache(): void
    {
        $tenant = $this->newTenant('Auth');
        $this->insertInvoice($tenant->id, ['total_bdt' => '777.00', 'amount_bdt' => '777.00']);

        $authorized = $this->makeUser(RbacService::ROLE_TENANT_ADMIN, $tenant->id);
        $unauthorized = $this->makeUser(RbacService::ROLE_NOC_ENGINEER, $tenant->id);

        $service = app(ExecutiveKpiProjectionService::class);

        $this->actingAsTenant($authorized);
        $ok = $service->getMonthlyBilled();
        $this->assertSame('ok', $ok['status']);
        $this->assertSame('777.00', $ok['value']);

        // Same tenant, same cache key, but NOC engineer lacks invoices.view.
        $this->actingAsTenant($unauthorized);
        $forbidden = $service->getMonthlyBilled();
        $this->assertSame('forbidden', $forbidden['status']);
        $this->assertNull($forbidden['value']);
        $this->assertFalse($forbidden['cache_hit']);

        // Subscriber policy still allows NOC engineer to read RADIUS KPIs.
        $inflight = $service->getOnlineSubscribers();
        $this->assertSame('ok', $inflight['status']);

        // Authorized user still sees the cached value, unchanged by the denied user.
        $this->actingAsTenant($authorized);
        $again = $service->getMonthlyBilled();
        $this->assertSame('ok', $again['status']);
        $this->assertSame('777.00', $again['value']);
        $this->assertTrue($again['cache_hit']);
    }

    public function test_branch_location_scope_keys_are_isolated_and_pii_free(): void
    {
        $tenant = $this->newTenant('Scope');
        $this->insertInvoice($tenant->id, ['total_bdt' => '10.00', 'amount_bdt' => '10.00']);

        $user = $this->makeUser(RbacService::ROLE_TENANT_ADMIN, $tenant->id);
        $this->actingAsTenant($user);

        $scopeBranchA = 'branch:'.Str::random(6);
        $scopeBranchB = 'location:'.Str::random(6);

        $keyA = ExecutiveKpiProjectionService::cacheKey((int) $tenant->id, $scopeBranchA, ExecutiveKpiProjectionService::KPI_MONTHLY_BILLED);
        $keyB = ExecutiveKpiProjectionService::cacheKey((int) $tenant->id, $scopeBranchB, ExecutiveKpiProjectionService::KPI_MONTHLY_BILLED);

        $this->assertNotSame($keyA, $keyB);
        $this->assertMatchesRegularExpression('/^co:p2a:v1:t\d+:s[0-9a-f]{16}:monthly_billed$/', $keyA);
        $this->assertStringNotContainsString($scopeBranchA, $keyA, 'Raw scope must not appear in cache key');

        $service = app(ExecutiveKpiProjectionService::class);

        $first = $service->getMonthlyBilled($scopeBranchA);
        $this->assertSame('ok', $first['status']);
        $this->assertFalse($first['cache_hit']);

        $other = $service->getMonthlyBilled($scopeBranchB);
        $this->assertSame('ok', $other['status']);
        $this->assertFalse($other['cache_hit'], 'Different scope must not hit the other scope cache');

        $repeat = $service->getMonthlyBilled($scopeBranchA);
        $this->assertSame('ok', $repeat['status']);
        $this->assertTrue($repeat['cache_hit']);
    }

    // ------------------------------------------------------------------
    // Fail-closed / cache failure behavior
    // ------------------------------------------------------------------

    public function test_missing_tenant_context_fails_closed(): void
    {
        // users.tenant_id is NOT NULL: use an unsaved in-memory user for the
        // missing-tenant fail-closed assertion.
        $user = new User([
            'name' => 'TenantAdmin P2A',
            'email' => 'tenantadmin.'.Str::random(10).'@example.isp',
            'password' => bcrypt('P2A@2026!'),
            'tenant_id' => null,
            'role' => RbacService::ROLE_TENANT_ADMIN,
            'status' => 'active',
        ]);

        $service = app(ExecutiveKpiProjectionService::class);

        $this->actingAs($user);
        app(TenantContext::class)->reset();

        $result = $service->getMonthlyBilled();
        $this->assertSame('forbidden', $result['status']);
        $this->assertNull($result['value']);
        $this->assertFalse($result['cache_hit']);

        auth()->logout();
        $guest = $service->getMonthlyBilled();
        $this->assertSame('forbidden', $guest['status']);
        $this->assertNull($guest['value']);
    }

    public function test_cache_unavailability_is_handled_gracefully(): void
    {
        $tenant = $this->newTenant('CacheDown');
        $this->insertInvoice($tenant->id, ['total_bdt' => '321.00', 'amount_bdt' => '321.00']);

        $user = $this->makeUser(RbacService::ROLE_TENANT_ADMIN, $tenant->id);
        $this->actingAsTenant($user);

        Cache::shouldReceive('get')
            ->once()
            ->andThrow(new RuntimeException('redis unavailable'));

        $result = app(ExecutiveKpiProjectionService::class)->getMonthlyBilled();

        $this->assertSame('ok', $result['status'], 'Must fall back to a direct bounded read');
        $this->assertSame('321.00', $result['value']);
        $this->assertFalse($result['cache_hit']);
    }

    public function test_lock_contention_returns_unavailable_without_db_stampede(): void
    {
        $tenant = $this->newTenant('Lock');
        $user = $this->makeUser(RbacService::ROLE_TENANT_ADMIN, $tenant->id);
        $this->actingAsTenant($user);

        $freshKey = ExecutiveKpiProjectionService::cacheKey(
            (int) $tenant->id,
            null,
            ExecutiveKpiProjectionService::KPI_MONTHLY_BILLED,
        );
        $staleKey = ExecutiveKpiProjectionService::staleCacheKey(
            (int) $tenant->id,
            null,
            ExecutiveKpiProjectionService::KPI_MONTHLY_BILLED,
        );

        $lock = Mockery::mock(Lock::class);
        $lock->shouldReceive('block')
            ->once()
            ->andThrow(new LockTimeoutException);

        Cache::shouldReceive('get')->with($freshKey)->twice()->andReturn(null);
        Cache::shouldReceive('get')->with($staleKey)->once()->andReturn(null);
        Cache::shouldReceive('lock')->once()->andReturn($lock);
        Cache::shouldReceive('put')->never();

        $result = app(ExecutiveKpiProjectionService::class)->getMonthlyBilled();

        $this->assertSame('unavailable', $result['status']);
        $this->assertNull($result['value']);
        $this->assertFalse($result['cache_hit']);
    }

    public function test_failed_query_is_not_cached_as_zero(): void
    {
        $tenant = $this->newTenant('Fail');
        $this->insertInvoice($tenant->id, ['total_bdt' => '40.00', 'amount_bdt' => '40.00']);

        $user = $this->makeUser(RbacService::ROLE_TENANT_ADMIN, $tenant->id);
        $this->actingAsTenant($user);

        DB::beforeExecuting(function (string $sql): void {
            if (str_contains($sql, 'FROM invoices')) {
                throw new RuntimeException('simulated query failure');
            }
        });

        $result = app(ExecutiveKpiProjectionService::class)->getMonthlyBilled();

        $this->assertSame('unavailable', $result['status']);
        $this->assertNull($result['value'], 'Failed query must not become 0.00');

        $cacheKey = ExecutiveKpiProjectionService::cacheKey(
            (int) $tenant->id,
            null,
            ExecutiveKpiProjectionService::KPI_MONTHLY_BILLED,
        );
        $this->assertNull(Cache::get($cacheKey), 'Failed query must never be cached');
    }

    // ------------------------------------------------------------------
    // Exact monetary + Dhaka boundary behavior
    // ------------------------------------------------------------------

    public function test_partial_invoice_paid_amount_reconciles_receivables(): void
    {
        $tenant = $this->newTenant('Recv');

        $this->insertInvoice($tenant->id, [
            'status' => 'unpaid',
            'total_bdt' => '1000.00',
            'amount_bdt' => '1000.00',
            'paid_amount_bdt' => '0.00',
        ]);
        $this->insertInvoice($tenant->id, [
            'status' => 'partial',
            'total_bdt' => '1250.75',
            'amount_bdt' => '1250.75',
            'paid_amount_bdt' => '250.25',
        ]);
        $this->insertInvoice($tenant->id, [
            'status' => 'overdue',
            'total_bdt' => '500.00',
            'amount_bdt' => '500.00',
            'paid_amount_bdt' => '700.00',
        ]);
        $this->insertInvoice($tenant->id, [
            'status' => 'paid',
            'total_bdt' => '900.00',
            'amount_bdt' => '900.00',
            'paid_amount_bdt' => '900.00',
        ]);
        $this->insertInvoice($tenant->id, [
            'status' => 'void',
            'total_bdt' => '450.00',
            'amount_bdt' => '450.00',
            'paid_amount_bdt' => '0.00',
        ]);

        $user = $this->makeUser(RbacService::ROLE_TENANT_ADMIN, $tenant->id);
        $this->actingAsTenant($user);

        $result = app(ExecutiveKpiProjectionService::class)->getOutstandingReceivables();

        $this->assertSame('ok', $result['status']);
        // 1000.00 + (1250.75 - 250.25) + 0.00 (overpaid clamped) = 2000.50
        $this->assertSame('2000.50', $result['value']);
    }

    public function test_dhaka_month_and_year_boundary_map_to_utc_ranges(): void
    {
        $tenant = $this->newTenant('Boundary');

        // Freeze at 2027-01-01 02:00 Asia/Dhaka = 2026-12-31 20:00 UTC.
        $frozen = Carbon::parse('2027-01-01 02:00:00', 'Asia/Dhaka');
        Carbon::setTestNow($frozen);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2027-01-01 02:00:00', 'Asia/Dhaka'));

        // 2026-12-31 19:00 UTC = 2027-01-01 01:00 Dhaka -> belongs to January 2027 (Dhaka).
        $this->insertInvoice($tenant->id, [
            'total_bdt' => '111.00',
            'amount_bdt' => '111.00',
            'created_at' => '2026-12-31 19:00:00',
        ]);
        // 2026-12-31 17:30 UTC = 2026-12-31 23:30 Dhaka -> belongs to December 2026.
        $this->insertInvoice($tenant->id, [
            'total_bdt' => '222.00',
            'amount_bdt' => '222.00',
            'created_at' => '2026-12-31 17:30:00',
        ]);
        // 2027-01-15 10:00 UTC -> January 2027 (Dhaka).
        $this->insertInvoice($tenant->id, [
            'total_bdt' => '333.00',
            'amount_bdt' => '333.00',
            'created_at' => '2027-01-15 10:00:00',
        ]);
        // Void invoice in January must be excluded.
        $this->insertInvoice($tenant->id, [
            'status' => 'void',
            'total_bdt' => '999.00',
            'amount_bdt' => '999.00',
            'created_at' => '2027-01-10 10:00:00',
        ]);

        $user = $this->makeUser(RbacService::ROLE_TENANT_ADMIN, $tenant->id);
        $this->actingAsTenant($user);

        $result = app(ExecutiveKpiProjectionService::class)->getMonthlyBilled();

        $this->assertSame('ok', $result['status']);
        $this->assertSame('444.00', $result['value']);
    }

    // ------------------------------------------------------------------
    // RADIUS freshness
    // ------------------------------------------------------------------

    public function test_radius_freshness_window_distinguishes_online_active_and_stale(): void
    {
        $tenant = $this->newTenant('Radius');
        $otherTenant = $this->newTenant('RadiusB');

        $service = app(ExecutiveKpiProjectionService::class);
        $this->assertSame(2100, $service->freshSeconds(), 'Default freshness must be 2x900s + 300s = 2100s');
        $this->assertSame(3600, (new ExecutiveKpiProjectionService(3600))->freshSeconds());

        $now = now();

        // Fresh (within 2100s; older than 1800s proves the 2100s window, not 2x900s alone).
        $this->insertRadacct($tenant->id, [
            'username' => 'radius_u1',
            'acctupdatetime' => $now->copy()->subSeconds(600),
        ]);
        $this->insertRadacct($tenant->id, [
            'username' => 'radius_u1',
            'acctupdatetime' => $now->copy()->subSeconds(1200),
        ]);
        $this->insertRadacct($tenant->id, [
            'username' => 'radius_u2',
            'acctupdatetime' => $now->copy()->subSeconds(2000),
        ]);

        // Stale: outside 2100s window.
        $this->insertRadacct($tenant->id, [
            'username' => 'radius_u3',
            'acctupdatetime' => $now->copy()->subSeconds(2200),
        ]);
        $this->insertRadacct($tenant->id, [
            'username' => 'radius_u4',
            'acctupdatetime' => null,
        ]);

        // Stopped session: excluded from all three metrics.
        $this->insertRadacct($tenant->id, [
            'username' => 'radius_u5',
            'acctupdatetime' => $now->copy()->subSeconds(60),
            'acctstoptime' => $now->copy()->subSeconds(30),
        ]);

        // Other tenant fresh session: must not leak into tenant metrics.
        $this->insertRadacct($otherTenant->id, [
            'username' => 'radius_other',
            'acctupdatetime' => $now->copy()->subSeconds(30),
        ]);

        $user = $this->makeUser(RbacService::ROLE_TENANT_ADMIN, $tenant->id);
        $this->actingAsTenant($user);

        $online = $service->getOnlineSubscribers();
        $active = $service->getActiveRadiusSessions();
        $stale = $service->getStaleRadiusSessions();

        $this->assertSame('ok', $online['status']);
        $this->assertSame(2, $online['value'], 'Distinct usernames with fresh sessions (radius_u1, radius_u2)');

        $this->assertSame('ok', $active['status']);
        $this->assertSame(3, $active['value'], 'Fresh open sessions (u1 x2 + u2)');

        $this->assertSame('ok', $stale['status']);
        $this->assertSame(2, $stale['value'], 'Open sessions outside the 2100s window (u3 + null update)');

        // N-02: freshnessSeconds is part of the RADIUS KPI cache key so threshold changes never collide.
        $key2100 = ExecutiveKpiProjectionService::cacheKey(
            (int) $tenant->id,
            null,
            ExecutiveKpiProjectionService::KPI_ONLINE_SUBSCRIBERS,
            2100,
        );
        $key3600 = ExecutiveKpiProjectionService::cacheKey(
            (int) $tenant->id,
            null,
            ExecutiveKpiProjectionService::KPI_ONLINE_SUBSCRIBERS,
            3600,
        );
        $this->assertNotSame($key2100, $key3600);
        $this->assertStringEndsWith(':f2100', $key2100);
        $this->assertStringEndsWith(':f3600', $key3600);
    }

    // ------------------------------------------------------------------
    // B-02: Explicit KPI stale state (service + widgets)
    // ------------------------------------------------------------------

    public function test_stale_fallback_preserves_last_known_authorized_value_and_timestamps(): void
    {
        $tenant = $this->newTenant('Stale');
        $this->insertInvoice($tenant->id, ['total_bdt' => '543.21', 'amount_bdt' => '543.21']);

        $authorized = $this->makeUser(RbacService::ROLE_TENANT_ADMIN, $tenant->id);
        $unauthorized = $this->makeUser(RbacService::ROLE_NOC_ENGINEER, $tenant->id);

        $service = app(ExecutiveKpiProjectionService::class);
        $this->actingAsTenant($authorized);

        // First call populates both fresh and stale keys.
        $live = $service->getMonthlyBilled();
        $this->assertSame('ok', $live['status']);
        $this->assertSame('543.21', $live['value']);

        $freshKey = ExecutiveKpiProjectionService::cacheKey(
            (int) $tenant->id,
            null,
            ExecutiveKpiProjectionService::KPI_MONTHLY_BILLED,
        );
        Cache::forget($freshKey);

        // Force the DB refresh query to fail after the fresh cache expires.
        DB::beforeExecuting(function (string $sql): void {
            if (str_contains($sql, 'FROM invoices')) {
                throw new RuntimeException('simulated refresh outage');
            }
        });

        $stale = $service->getMonthlyBilled();
        $this->assertSame('stale', $stale['status']);
        $this->assertSame('543.21', $stale['value']);
        $this->assertSame($live['as_of_utc'], $stale['as_of_utc']);
        $this->assertSame($live['as_of_dhaka'], $stale['as_of_dhaka']);
        $this->assertTrue($stale['cache_hit']);

        // Unauthorized user in the same tenant must NEVER read the stale cache entry.
        $this->actingAsTenant($unauthorized);
        $forbidden = $service->getMonthlyBilled();
        $this->assertSame('forbidden', $forbidden['status']);
        $this->assertNull($forbidden['value']);
    }

    public function test_overview_and_trend_widgets_surface_explicit_stale_state(): void
    {
        $tenant = $this->newTenant('StaleWidget');
        $user = $this->makeUser(RbacService::ROLE_TENANT_ADMIN, $tenant->id);
        $this->actingAsTenant($user);

        $staleEnvelope = [
            'status' => 'stale',
            'value' => '99999999.99',
            'as_of_utc' => '2027-01-01T00:00:00Z',
            'as_of_dhaka' => '2027-01-01T06:00:00+06:00',
            'ttl_seconds' => 60,
            'cache_hit' => true,
        ];
        $staleTrend = [
            'status' => 'stale',
            'value' => [
                ['month' => '2026-12', 'billed_bdt' => '99999999.95', 'collected_bdt' => '0.04'],
            ],
            'as_of_utc' => '2027-01-01T00:00:00Z',
            'as_of_dhaka' => '2027-01-01T06:00:00+06:00',
            'ttl_seconds' => 300,
            'cache_hit' => true,
        ];

        $this->app->instance(
            ExecutiveKpiProjectionService::class,
            new class($staleEnvelope, $staleTrend)
            {
                /**
                 * @param  array<string, mixed>  $envelope
                 * @param  array<string, mixed>  $trend
                 */
                public function __construct(
                    private array $envelope,
                    private array $trend,
                ) {}

                /** @return array<string, array<string, mixed>> */
                public function getOverview(?string $scope = null): array
                {
                    return [
                        ExecutiveKpiProjectionService::KPI_MONTHLY_BILLED => $this->envelope,
                        ExecutiveKpiProjectionService::KPI_MONTHLY_COLLECTED => $this->envelope,
                        ExecutiveKpiProjectionService::KPI_OUTSTANDING_RECEIVABLES => $this->envelope,
                        ExecutiveKpiProjectionService::KPI_ONLINE_SUBSCRIBERS => array_merge($this->envelope, ['value' => 42]),
                        ExecutiveKpiProjectionService::KPI_ACTIVE_RADIUS_SESSIONS => array_merge($this->envelope, ['value' => 45]),
                        ExecutiveKpiProjectionService::KPI_STALE_RADIUS_SESSIONS => array_merge($this->envelope, ['value' => 3]),
                    ];
                }

                /** @return array<string, mixed> */
                public function getRevenueTrend(?string $scope = null): array
                {
                    return $this->trend;
                }
            },
        );

        $overviewWidget = new ExecutiveKpiOverviewWidget;
        $statsMethod = new ReflectionMethod($overviewWidget, 'getStats');
        $statsMethod->setAccessible(true);
        /** @var array<int, Stat> $stats */
        $stats = $statsMethod->invoke($overviewWidget);

        $this->assertNotEmpty($stats);
        $this->assertSame('৳ 99,999,999.99', $stats[0]->getValue());
        $this->assertStringContainsString(__('crimson_obsidian.state.stale'), (string) $stats[0]->getDescription());
        $this->assertSame('warning', $stats[0]->getColor());
        $this->assertSame('42', $stats[3]->getValue());
        $this->assertStringContainsString(__('crimson_obsidian.state.stale'), (string) $stats[3]->getDescription());

        $trendWidget = new RevenueTrendChartWidget;
        $this->assertStringContainsString(__('crimson_obsidian.state.stale'), (string) $trendWidget->getDescription());

        $dataMethod = new ReflectionMethod($trendWidget, 'getData');
        $dataMethod->setAccessible(true);
        /** @var array{datasets: list<array{data: list<mixed>}>, labels: list<string>} $chartData */
        $chartData = $dataMethod->invoke($trendWidget);

        $this->assertSame('99999999.95', $chartData['datasets'][0]['data'][0]);
        $this->assertIsString($chartData['datasets'][0]['data'][0]);
        $this->assertSame('0.04', $chartData['datasets'][1]['data'][0]);
        $this->assertIsString($chartData['datasets'][1]['data'][0]);
    }

    // ------------------------------------------------------------------
    // B-03: Exact BCMath decimal precision (zero PHP float math)
    // ------------------------------------------------------------------

    public function test_exact_bcmath_monetary_precision_preserves_large_bdt_strings(): void
    {
        $this->assertSame(
            '99999999.99',
            ExecutiveKpiProjectionService::sumDecimals(['99999999.95', '0.04']),
        );
        $this->assertSame(
            '123456789012.34',
            ExecutiveKpiProjectionService::normalizeDecimal('123456789012.34'),
        );
        $this->assertSame(
            '0.00',
            ExecutiveKpiProjectionService::normalizeDecimal('invalid'),
        );
    }

    // ------------------------------------------------------------------
    // B-01: Mounted Filament/Livewire Customer 360 table registers all 9 actions
    // ------------------------------------------------------------------

    public function test_mounted_customer_360_table_registers_all_9_actions(): void
    {
        $tenant = $this->newTenant('C360Mount');
        $superAdmin = $this->makeUser(RbacService::ROLE_SUPER_ADMIN, $tenant->id);
        $this->actingAsTenant($superAdmin);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($tenant);
        URL::defaults(['tenant' => $tenant->getRouteKey()]);

        $component = Livewire::test(ListCustomer360::class);
        $table = $component->instance()->getTable();
        $actionNames = array_values(array_map(
            static fn ($action): string => (string) $action->getName(),
            $table->getActions(),
        ));

        $expected = [
            'sync_radius',
            'coa_bandwidth_change',
            'pod_disconnect',
            'view_package_details',
            'change_plan',
            'issue_credit_note',
            'process_refund',
            'set_vacation_mode',
            'view_billing_history',
        ];

        $this->assertCount(9, $actionNames);
        $this->assertSame($expected, $actionNames);
    }

    // ------------------------------------------------------------------
    // B-04: Explicit tariff tenant matching in Customer 360 Plan Change
    // ------------------------------------------------------------------

    public function test_customer_360_plan_change_rejects_cross_tenant_tariff(): void
    {
        $tenantA = $this->newTenant('TariffA');
        $tenantB = $this->newTenant('TariffB');

        $this->superAdminContext();
        $tariffA = Tariff::withoutGlobalScopes()->create([
            'tenant_id' => $tenantA->id,
            'name' => 'Plan A',
            'rate_limit' => '20M/20M',
            'price_bdt' => '1000.00',
        ]);
        $tariffB = Tariff::withoutGlobalScopes()->create([
            'tenant_id' => $tenantB->id,
            'name' => 'Plan B',
            'rate_limit' => '50M/50M',
            'price_bdt' => '2000.00',
        ]);
        $subscriberA = Subscriber::withoutGlobalScopes()->create([
            'subscriber_id' => (string) Str::uuid(),
            'tenant_id' => $tenantA->id,
            'tariff_id' => $tariffA->tariff_id,
            'username' => 'plan_chg_a_'.Str::random(6),
            'status' => 'active',
            'created_at' => now(),
        ]);

        $tenantAdminA = $this->makeUser(RbacService::ROLE_TENANT_ADMIN, $tenantA->id);
        $this->actingAsTenant($tenantAdminA);

        $actions = ListCustomer360::getQuickActions();
        $changePlan = null;
        foreach ($actions as $action) {
            if ($action->getName() === 'change_plan') {
                $changePlan = $action;
                break;
            }
        }
        $this->assertNotNull($changePlan);

        $property = new ReflectionProperty($changePlan, 'action');
        $property->setAccessible(true);
        /** @var Closure $handler */
        $handler = $property->getValue($changePlan);

        try {
            $handler(['new_tariff_id' => $tariffB->tariff_id], $subscriberA);
            $this->fail('Expected HTTP 403 when attempting cross-tenant tariff plan change.');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }

        $this->superAdminContext();
        $this->assertSame(
            (int) $tariffA->tariff_id,
            (int) Subscriber::withoutGlobalScopes()->where('subscriber_id', $subscriberA->subscriber_id)->value('tariff_id'),
        );
    }

    // ------------------------------------------------------------------
    // Filament registration + Customer 360 authorization
    // ------------------------------------------------------------------

    public function test_executive_dashboard_and_widgets_are_registered_and_fail_closed(): void
    {
        auth()->logout();
        $this->assertFalse(ExecutiveDashboard::canAccess());
        $this->assertFalse(ExecutiveKpiOverviewWidget::canView());
        $this->assertFalse(RevenueTrendChartWidget::canView());

        $reseller = $this->makeUser(RbacService::ROLE_RESELLER_AGENT, 1);
        $this->actingAs($reseller);
        $this->assertFalse(ExecutiveDashboard::canAccess());
        $this->assertFalse(ExecutiveKpiOverviewWidget::canView());
        $this->assertFalse(RevenueTrendChartWidget::canView());

        // users.tenant_id is NOT NULL: use an unsaved in-memory user for the
        // missing-tenant fail-closed assertion.
        $noTenantTenantAdmin = new User([
            'name' => 'TenantAdmin P2A',
            'email' => 'tenantadmin.'.Str::random(10).'@example.isp',
            'password' => bcrypt('P2A@2026!'),
            'tenant_id' => null,
            'role' => RbacService::ROLE_TENANT_ADMIN,
            'status' => 'active',
        ]);
        $this->actingAs($noTenantTenantAdmin);
        $this->assertFalse(ExecutiveDashboard::canAccess());

        $superAdmin = $this->makeUser(RbacService::ROLE_SUPER_ADMIN, 1);
        $this->actingAs($superAdmin);
        $this->assertTrue(ExecutiveDashboard::canAccess());
        $this->assertTrue(ExecutiveKpiOverviewWidget::canView());
        $this->assertTrue(RevenueTrendChartWidget::canView());
    }

    public function test_customer_360_actions_enforce_per_entity_and_cross_tenant_authorization(): void
    {
        $tenantA = $this->newTenant('C360A');
        $tenantB = $this->newTenant('C360B');

        $this->superAdminContext();
        $subscriberA = Subscriber::withoutGlobalScopes()->create([
            'subscriber_id' => (string) Str::uuid(),
            'tenant_id' => $tenantA->id,
            'username' => 'c360_a_'.Str::random(6),
            'status' => 'active',
            'created_at' => now(),
        ]);
        $subscriberB = Subscriber::withoutGlobalScopes()->create([
            'subscriber_id' => (string) Str::uuid(),
            'tenant_id' => $tenantB->id,
            'username' => 'c360_b_'.Str::random(6),
            'status' => 'active',
            'created_at' => now(),
        ]);

        $authorizations = $this->customer360Authorizations();
        $this->assertCount(9, $authorizations);

        // TenantAdmin A: all subscriber + invoice + payment actions allowed on own tenant.
        $tenantAdminA = $this->makeUser(RbacService::ROLE_TENANT_ADMIN, $tenantA->id);
        $this->actingAsTenant($tenantAdminA);
        foreach ($authorizations as $name => $authorization) {
            $this->assertTrue(
                $this->evaluateAuthorization($authorization, $subscriberA),
                "TenantAdmin A should be authorized for {$name} on own tenant",
            );
        }
        // Cross-tenant record: every action must deny.
        foreach ($authorizations as $name => $authorization) {
            $this->assertFalse(
                $this->evaluateAuthorization($authorization, $subscriberB),
                "TenantAdmin A must be denied {$name} on Tenant B subscriber",
            );
        }

        // NOC engineer: subscriber/RADIUS actions allowed, invoice/payment actions denied.
        $nocA = $this->makeUser(RbacService::ROLE_NOC_ENGINEER, $tenantA->id);
        $this->actingAsTenant($nocA);
        $this->assertTrue($this->evaluateAuthorization($authorizations['view_package_details'], $subscriberA));
        $this->assertTrue($this->evaluateAuthorization($authorizations['sync_radius'], $subscriberA));
        $this->assertFalse($this->evaluateAuthorization($authorizations['issue_credit_note'], $subscriberA));
        $this->assertFalse($this->evaluateAuthorization($authorizations['view_billing_history'], $subscriberA));
        $this->assertFalse($this->evaluateAuthorization($authorizations['process_refund'], $subscriberA));

        // Permitting Subscriber must NOT implicitly authorize related ticket/invoice/payment records.
        $this->assertTrue(Gate::forUser($nocA)->allows('view', $subscriberA));
        $this->assertFalse(Gate::forUser($nocA)->allows('viewAny', Invoice::class));
        $this->assertFalse(Gate::forUser($nocA)->allows('viewAny', Payment::class));
        $this->assertFalse(Gate::forUser($nocA)->allows('viewAny', Ticket::class));

        $foreignInvoice = new Invoice;
        $foreignInvoice->forceFill(['tenant_id' => $tenantB->id]);
        $foreignPayment = new Payment;
        $foreignPayment->forceFill(['tenant_id' => $tenantB->id]);
        $foreignTicket = new Ticket;
        $foreignTicket->forceFill(['tenant_id' => $tenantB->id]);

        $this->assertFalse(Gate::forUser($tenantAdminA)->allows('view', $foreignInvoice));
        $this->assertFalse(Gate::forUser($tenantAdminA)->allows('view', $foreignPayment));
        $this->assertFalse(Gate::forUser($tenantAdminA)->allows('view', $foreignTicket));

        // BillingClerk: invoice read allowed, subscriber mutation/radius denied.
        $clerkA = $this->makeUser(RbacService::ROLE_BILLING_CLERK, $tenantA->id);
        $this->actingAsTenant($clerkA);
        $this->assertTrue($this->evaluateAuthorization($authorizations['view_billing_history'], $subscriberA));
        $this->assertFalse($this->evaluateAuthorization($authorizations['sync_radius'], $subscriberA));
        $this->assertFalse($this->evaluateAuthorization($authorizations['pod_disconnect'], $subscriberA));
    }

    /**
     * @return array<string, Closure|array<mixed>>
     */
    private function customer360Authorizations(): array
    {
        $actions = ListCustomer360::getQuickActions();

        $result = [];
        foreach ($actions as $action) {
            $nameMethod = new ReflectionMethod($action, 'getName');
            $nameMethod->setAccessible(true);
            $name = (string) $nameMethod->invoke($action);

            $property = new ReflectionProperty($action, 'authorization');
            $property->setAccessible(true);
            /** @var Closure|array<mixed>|null $authorization */
            $authorization = $property->getValue($action);

            $this->assertNotNull($authorization, "Customer 360 action {$name} must declare explicit authorization");
            $result[$name] = $authorization;
        }

        return $result;
    }

    /**
     * @param  Closure|array<mixed>|null  $authorization
     */
    private function evaluateAuthorization(Closure|array|null $authorization, Subscriber $record): bool
    {
        if ($authorization === null) {
            return false;
        }

        if ($authorization instanceof Closure) {
            return (bool) $authorization($record);
        }

        $abilities = $authorization['abilities'] ?? [];
        $arguments = $authorization['arguments'] ?? $record;
        $type = $authorization['type'] ?? null;

        if ($type === 'any') {
            return Gate::any($abilities, $arguments);
        }

        return Gate::check($abilities, $arguments);
    }
}
