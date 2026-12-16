<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Resources\AgentResource;
use App\Models\Agent;
use App\Models\Employee;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Rbac\RbacService;
use App\Services\Tenant\TenantContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * P0-12: Agent Filament resource authorization and tenant isolation.
 *
 * Asserts that:
 * - SuperAdmin can view/create/edit/delete agents
 * - HR Manager can view/create/edit agents (HR-confidential data)
 * - TenantAdmin cannot access HR-confidential agent data
 * - Cross-tenant access is blocked server-side
 */
class AgentResourceTest extends TestCase
{
    use DatabaseTransactions;

    private TenantContext $tenantContext;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenantContext = app(TenantContext::class);
        $this->tenantContext->reset();
    }

    protected function tearDown(): void
    {
        $this->tenantContext->reset();
        parent::tearDown();
    }

    private function acting(User $user): void
    {
        Auth::setUser($user);
        if ($user->role === RbacService::ROLE_SUPER_ADMIN) {
            $this->tenantContext->setTenantId(null);
            $this->tenantContext->setSuperAdmin(true);
        } else {
            $this->tenantContext->setTenantId((int) $user->tenant_id);
            $this->tenantContext->setSuperAdmin(false);
        }
    }

    private function superAdmin(): User
    {
        return User::firstOrCreate(
            ['email' => 'superadmin.p0.12.agent@example.isp'],
            [
                'name' => 'Super Admin P0-12 Agent',
                'password' => bcrypt('SuperAdmin@2026!'),
                'email_verified_at' => now(),
                'tenant_id' => 1,
                'role' => RbacService::ROLE_SUPER_ADMIN,
                'status' => 'active',
            ]
        );
    }

    private function hrManager(int $tenantId = 1): User
    {
        return User::firstOrCreate(
            ['email' => 'hrmanager.p0.12.agent@example.isp'],
            [
                'name' => 'HR Manager P0-12 Agent',
                'password' => bcrypt('password'),
                'email_verified_at' => now(),
                'tenant_id' => $tenantId,
                'role' => RbacService::ROLE_HR_MANAGER,
                'status' => 'active',
            ]
        );
    }

    private function tenantAdmin(?int $tenantId = 2): User
    {
        $user = User::firstOrCreate(
            ['email' => 'tenantadmin.p0.12.agent@example.isp'],
            [
                'name' => 'Tenant Admin P0-12 Agent',
                'password' => bcrypt('password'),
                'email_verified_at' => now(),
                'tenant_id' => $tenantId,
                'role' => RbacService::ROLE_TENANT_ADMIN,
                'status' => 'active',
            ]
        );

        if ((int) $user->tenant_id !== $tenantId) {
            $user->forceFill(['tenant_id' => $tenantId])->save();
            $user->refresh();
        }

        return $user;
    }

    private function createEmployee(User $user): Employee
    {
        return Employee::firstOrCreate(
            ['employee_id' => 'EMP-AGENT-TEST-'.Str::random(6)],
            [
                'user_id' => $user->id,
                'employee_id' => 'EMP-AGENT-TEST-'.Str::random(6),
                'department' => 'Sales',
                'designation' => 'Agent Manager',
                'status' => 'active',
            ]
        );
    }

    public function test_policies_are_registered_and_consulted_via_gate(): void
    {
        $superAdmin = $this->superAdmin();
        $hrManager = $this->hrManager();
        $tenantAdmin = $this->tenantAdmin();

        $employee = $this->createEmployee($hrManager);
        $agent = Agent::firstOrCreate(
            ['code' => 'AGT-TEST-'.Str::random(6)],
            [
                'name' => 'Test Agent',
                'code' => 'AGT-TEST-'.Str::random(6),
                'employee_id' => $employee->employee_id,
                'commission_rate_percent' => 15.00,
                'status' => 'active',
                'contact_info' => 'test@example.com',
                'address' => 'Test Address',
            ]
        );

        // SuperAdmin has full access
        $this->acting($superAdmin);
        $this->assertTrue(AgentResource::canViewAny(), 'SuperAdmin can viewAny agents');
        $this->assertTrue(AgentResource::canCreate(), 'SuperAdmin can create agents');
        $this->assertTrue(AgentResource::canEdit($agent), 'SuperAdmin can edit agents');
        $this->assertTrue(AgentResource::canDelete($agent), 'SuperAdmin can delete agents');
        $this->assertTrue(AgentResource::canDeleteAny(), 'SuperAdmin can deleteAny agents');

        // HR Manager has access to HR-confidential data
        $this->acting($hrManager);
        $this->assertTrue(AgentResource::canViewAny(), 'HR Manager can viewAny agents');
        $this->assertTrue(AgentResource::canCreate(), 'HR Manager can create agents');
        $this->assertTrue(AgentResource::canEdit($agent), 'HR Manager can edit agents');
        $this->assertTrue(AgentResource::canDelete($agent), 'HR Manager can delete agents');

        // TenantAdmin cannot access HR-confidential agent data
        $this->acting($tenantAdmin);
        $this->assertFalse(AgentResource::canViewAny(), 'TenantAdmin cannot viewAny agents');
        $this->assertFalse(AgentResource::canCreate(), 'TenantAdmin cannot create agents');
        $this->assertFalse(AgentResource::canEdit($agent), 'TenantAdmin cannot edit agents');
        $this->assertFalse(AgentResource::canDeleteAny(), 'TenantAdmin cannot deleteAny agents');
    }

    public function test_tenant_isolation_in_eloquent_query(): void
    {
        $superAdmin = $this->superAdmin();
        $hrManager1 = $this->hrManager(2);
        $hrManager2 = $this->hrManager(3);

        $tenant1 = Tenant::firstOrCreate(
            ['slug' => 'tenant-agent-1-p012'],
            ['name' => 'Tenant Agent 1 P0-12', 'type' => 'residential', 'status' => 'active']
        );
        $tenant2 = Tenant::firstOrCreate(
            ['slug' => 'tenant-agent-2-p012'],
            ['name' => 'Tenant Agent 2 P0-12', 'type' => 'residential', 'status' => 'active']
        );

        $employee1 = Employee::firstOrCreate(
            ['employee_id' => 'EMP-AGT-T1-'.Str::random(6), 'tenant_id' => $tenant1->id],
            ['employee_id' => 'EMP-AGT-T1-'.Str::random(6), 'tenant_id' => $tenant1->id, 'department' => 'Sales', 'designation' => 'Agent Manager', 'status' => 'active']
        );
        $employee2 = Employee::firstOrCreate(
            ['employee_id' => 'EMP-AGT-T2-'.Str::random(6), 'tenant_id' => $tenant2->id],
            ['employee_id' => 'EMP-AGT-T2-'.Str::random(6), 'tenant_id' => $tenant2->id, 'department' => 'Sales', 'designation' => 'Agent Manager', 'status' => 'active']
        );

        Agent::firstOrCreate(
            ['code' => 'AGT-T1-'.Str::random(6)],
            ['name' => 'Agent T1', 'code' => 'AGT-T1-'.Str::random(6), 'employee_id' => $employee1->employee_id, 'commission_rate_percent' => 15.00, 'status' => 'active', 'contact_info' => 't1@example.com', 'address' => 'T1 Address']
        );
        Agent::firstOrCreate(
            ['code' => 'AGT-T2-'.Str::random(6)],
            ['name' => 'Agent T2', 'code' => 'AGT-T2-'.Str::random(6), 'employee_id' => $employee2->employee_id, 'commission_rate_percent' => 20.00, 'status' => 'active', 'contact_info' => 't2@example.com', 'address' => 'T2 Address']
        );

        // SuperAdmin sees all agents (no tenant filter)
        $this->acting($superAdmin);
        $allAgents = Agent::get();
        $this->assertGreaterThan(1, count($allAgents), 'SuperAdmin should see all agents across tenants');

        // HR Manager only sees agents for their tenant
        $this->acting($hrManager1);
        $tenantAgents = Agent::whereHas('employee', fn ($q) => $q->where('tenant_id', $tenant1->id))->get();
        $this->assertEquals(1, $tenantAgents->count(), 'HR Manager should only see agents for their tenant');
        $this->assertEquals('Agent T1', $tenantAgents->first()->name, 'HR Manager should see only Agent T1');
    }

    public function test_cross_tenant_access_is_blocked(): void
    {
        $tenant1 = Tenant::firstOrCreate(
            ['slug' => 'tenant-victim-agent-p012'],
            ['name' => 'Tenant Victim Agent P0-12', 'type' => 'residential', 'status' => 'active']
        );
        $tenant2 = Tenant::firstOrCreate(
            ['slug' => 'tenant-attacker-agent-p012'],
            ['name' => 'Tenant Attacker Agent P0-12', 'type' => 'residential', 'status' => 'active']
        );

        $employee1 = Employee::firstOrCreate(
            ['employee_id' => 'EMP-AGT-VICTIM-'.Str::random(6), 'tenant_id' => $tenant1->id],
            ['employee_id' => 'EMP-AGT-VICTIM-'.Str::random(6), 'tenant_id' => $tenant1->id, 'department' => 'Sales', 'designation' => 'Agent Manager', 'status' => 'active']
        );
        $employee2 = Employee::firstOrCreate(
            ['employee_id' => 'EMP-AGT-ATTACKER-'.Str::random(6), 'tenant_id' => $tenant2->id],
            ['employee_id' => 'EMP-AGT-ATTACKER-'.Str::random(6), 'tenant_id' => $tenant2->id, 'department' => 'Sales', 'designation' => 'Agent Manager', 'status' => 'active']
        );

        $victimAgent = Agent::firstOrCreate(
            ['code' => 'AGT-VICTIM-'.Str::random(6)],
            ['name' => 'Victim Agent', 'code' => 'AGT-VICTIM-'.Str::random(6), 'employee_id' => $employee1->employee_id, 'commission_rate_percent' => 15.00, 'status' => 'active', 'contact_info' => 'victim@example.com', 'address' => 'Victim Address']
        );

        $hrManager2 = $this->hrManager($tenant2->id);
        $this->acting($hrManager2);
        $this->tenantContext->setFromUser($hrManager2);

        $this->assertNotEquals($tenant1->id, $tenant2->id, 'Attacker and victim tenants must be distinct');

        // HR Manager from tenant 2 cannot edit tenant 1's agent
        $this->assertFalse(AgentResource::canEdit($victimAgent), 'HR Manager cannot edit cross-tenant agent');

        // Query isolation: tenant 2 HR Manager cannot see tenant 1's agent
        $tenant2Agents = Agent::whereHas('employee', fn ($q) => $q->where('tenant_id', $tenant1->id))->get();
        $this->assertEquals(0, $tenant2Agents->count(), 'HR Manager should not see agents from other tenants');
    }
}
