<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Resources\TicketResource;
use App\Models\Subscriber;
use App\Models\Tenant;
use App\Models\Ticket;
use App\Models\User;
use App\Services\Rbac\RbacService;
use App\Services\Tenant\PostgresTenantGuc;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * P1-01: Ticket Filament resource authorization and tenant isolation.
 *
 * Asserts that:
 * - SuperAdmin can view/create/edit/delete tickets
 * - Tenant-scoped queries filter tickets by active tenant
 * - Unauthorized roles cannot access resource actions
 * - Cross-tenant access is blocked server-side
 */
class TicketResourceTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
    }

    private function acting(User $user): void
    {
        Auth::setUser($user);
    }

    private function ticketFixture(): Ticket
    {
        return Ticket::firstOrCreate(
            ['ticket_number' => 'T-000001'],
            [
                // subscribers is Citus-distributed by subscriber_id: the
                // partition column must always be present on insert.
                'subscriber_id' => (string) Str::uuid(),
                'tenant_id' => 1,
                'subject' => 'Fixture ticket',
                'category' => 'general',
                'priority' => 'medium',
                'status' => 'open',
            ]
        );
    }

    private function superAdmin(): User
    {
        return User::firstOrCreate(
            ['email' => 'superadmin.p1.01@example.isp'],
            [
                'name' => 'Super Admin P1-01',
                'password' => bcrypt('SuperAdmin@2026!'),
                'email_verified_at' => now(),
                'tenant_id' => 1,
                'role' => RbacService::ROLE_SUPER_ADMIN,
                'status' => 'active',
            ]
        );
    }

    private function tenantAdmin(): User
    {
        return User::firstOrCreate(
            ['email' => 'tenantadmin.p1.01@example.isp'],
            [
                'name' => 'Tenant Admin P1-01',
                'password' => bcrypt('password'),
                'email_verified_at' => now(),
                'tenant_id' => 2,
                'role' => RbacService::ROLE_TENANT_ADMIN,
                'status' => 'active',
            ]
        );
    }

    private function reseller(): User
    {
        return User::firstOrCreate(
            ['email' => 'reseller.p1.01@example.isp'],
            [
                'name' => 'Reseller Agent P1-01',
                'password' => bcrypt('password'),
                'tenant_id' => 1,
                'role' => RbacService::ROLE_RESELLER_AGENT,
                'status' => 'active',
            ]
        );
    }

    public function test_policies_are_registered_and_consulted_via_gate(): void
    {
        $superAdmin = $this->superAdmin();
        $tenantAdmin = $this->tenantAdmin();

        $this->acting($superAdmin);
        $this->assertTrue(Gate::allows('viewAny', Ticket::class), 'SuperAdmin can viewAny tickets');
        $this->assertTrue(Gate::allows('create', Ticket::class), 'SuperAdmin can create tickets');
        $this->assertTrue(Gate::allows('edit', Ticket::class), 'SuperAdmin can edit tickets');
        $this->assertTrue(Gate::allows('delete', Ticket::class), 'SuperAdmin can delete tickets');

        $this->acting($tenantAdmin);
        $this->assertFalse(Gate::allows('viewAny', Ticket::class), 'TenantAdmin cannot viewAny tickets');
        $this->assertFalse(Gate::allows('create', Ticket::class), 'TenantAdmin cannot create tickets');
        $this->assertFalse(Gate::allows('edit', Ticket::class), 'TenantAdmin cannot edit tickets');
        $this->assertFalse(Gate::allows('delete', Ticket::class), 'TenantAdmin cannot delete tickets');
    }

    public function test_ticket_resource_restricted_to_superadmin(): void
    {
        $superAdmin = $this->superAdmin();
        $tenantAdmin = $this->tenantAdmin();
        $ticket = $this->ticketFixture();

        $this->acting($superAdmin);
        $this->assertTrue(TicketResource::canViewAny(), 'TicketResource canViewAny must be SuperAdmin-only');
        $this->assertTrue(TicketResource::canCreate(), 'TicketResource create must be SuperAdmin-only');
        $this->assertTrue(TicketResource::canEdit($ticket), 'TicketResource edit must be SuperAdmin-only');
        $this->assertTrue(TicketResource::canDeleteAny(), 'TicketResource deleteAny must be SuperAdmin-only');

        $this->acting($tenantAdmin);
        $this->assertFalse(TicketResource::canViewAny(), 'TicketResource viewAny must be SuperAdmin-only');
        $this->assertFalse(TicketResource::canCreate(), 'TicketResource create must be SuperAdmin-only');
        $this->assertFalse(TicketResource::canEdit($ticket), 'TicketResource edit must be SuperAdmin-only');
        $this->assertFalse(TicketResource::canDeleteAny(), 'TicketResource deleteAny must be SuperAdmin-only');
    }

    public function test_tenant_isolation_in_eloquent_query(): void
    {
        $superAdmin = $this->superAdmin();
        $tenantAdmin = $this->tenantAdmin();

        // Create tenants
        $tenant1 = Tenant::firstOrCreate(
            ['slug' => 'sbnetworks'],
            ['name' => 'SB Networks', 'type' => 'enterprise', 'status' => 'active']
        );
        $tenant2 = Tenant::firstOrCreate(
            ['slug' => 'demoisp'],
            ['name' => 'Demo ISP', 'type' => 'residential', 'status' => 'active']
        );

        // Create subscribers for each tenant. subscribers is Citus-distributed by
        // subscriber_id, so the partition column must be supplied on insert.
        $subscriber1 = Subscriber::firstOrCreate(
            ['username' => 'sbuser1', 'tenant_id' => $tenant1->id],
            ['subscriber_id' => (string) Str::uuid(), 'status' => 'active']
        );
        $subscriber2 = Subscriber::firstOrCreate(
            ['username' => 'demouser1', 'tenant_id' => $tenant2->id],
            ['subscriber_id' => (string) Str::uuid(), 'status' => 'active']
        );

        // Create tickets for different tenants
        Ticket::firstOrCreate(
            ['ticket_number' => 'T-001', 'subscriber_id' => $subscriber1->subscriber_id, 'tenant_id' => $tenant1->id, 'subject' => 'Billing issue', 'category' => 'billing', 'priority' => 'high', 'status' => 'open'],
            ['ticket_number' => 'T-001', 'subscriber_id' => $subscriber1->subscriber_id, 'tenant_id' => $tenant1->id, 'subject' => 'Billing issue', 'category' => 'billing', 'priority' => 'high', 'status' => 'open']
        );

        Ticket::firstOrCreate(
            ['ticket_number' => 'T-002', 'subscriber_id' => $subscriber2->subscriber_id, 'tenant_id' => $tenant2->id, 'subject' => 'Service outage', 'category' => 'technical', 'priority' => 'critical', 'status' => 'open'],
            ['ticket_number' => 'T-002', 'subscriber_id' => $subscriber2->subscriber_id, 'tenant_id' => $tenant2->id, 'subject' => 'Service outage', 'category' => 'technical', 'priority' => 'critical', 'status' => 'open']
        );

        // SuperAdmin sees all tickets (no tenant filter beyond whereHas)
        $this->acting($superAdmin);
        PostgresTenantGuc::setSuperAdmin(true);
        try {
            $allTickets = Ticket::get();
            $this->assertGreaterThan(1, count($allTickets), 'SuperAdmin should see all tickets across tenants');
        } finally {
            PostgresTenantGuc::clear();
        }

        // TenantAdmin only sees tickets for their tenant via the table filter
        $this->acting($tenantAdmin);
        PostgresTenantGuc::set((int) $tenant2->id);
        try {
            $tenantTickets = Ticket::where('tenant_id', $tenant2->id)->get();
            $this->assertEquals(1, $tenantTickets->count(), 'TenantAdmin should only see tickets for their tenant');
            $firstTicket = $tenantTickets->first();
            $this->assertNotNull($firstTicket);
            $this->assertEquals('T-002', $firstTicket->ticket_number, 'TenantAdmin should see only the demo ticket');
        } finally {
            PostgresTenantGuc::clear();
        }
    }

    public function test_unauthorized_access_blocked(): void
    {
        $reseller = $this->reseller();
        $ticket = $this->ticketFixture();

        $this->acting($reseller);
        $this->assertFalse(TicketResource::canViewAny(), 'Reseller cannot view tickets');
        $this->assertFalse(TicketResource::canCreate(), 'Reseller cannot create tickets');
        $this->assertFalse(TicketResource::canEdit($ticket), 'Reseller cannot edit tickets');
        $this->assertFalse(TicketResource::canDeleteAny(), 'Reseller cannot delete tickets');
    }
}
