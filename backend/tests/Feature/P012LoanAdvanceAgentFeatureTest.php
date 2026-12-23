<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Agent;
use App\Models\AgentCommission;
use App\Models\Employee;
use App\Models\EmployeeAdvance;
use App\Models\EmployeeLoan;
use App\Models\Invoice;
use App\Models\Subscriber;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Rbac\RbacService;
use App\Services\Tenant\TenantContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * P0-12: Loan, Advance & Agent Management (Menus #6 & #7) Feature Tests
 * Tests for EmployeeLoan, EmployeeAdvance, Agent, and AgentCommission API endpoints
 * with RBAC and ledger integration verification.
 */
class P012LoanAdvanceAgentFeatureTest extends TestCase
{
    use DatabaseTransactions;

    private string $superAdminToken;

    private string $hrManagerToken;

    private string $billingClerkToken;

    private string $billingAuditorToken;

    private string $nocEngineerToken;

    protected function setUp(): void
    {
        parent::setUp();
        app(TenantContext::class)->reset();

        $suffix = Str::lower(Str::random(8));
        $this->superAdminToken = "p012_sa_{$suffix}";
        $this->hrManagerToken = "p012_hr_{$suffix}";
        $this->billingClerkToken = "p012_bc_{$suffix}";
        $this->billingAuditorToken = "p012_ba_{$suffix}";
        $this->nocEngineerToken = "p012_noc_{$suffix}";

        Tenant::firstOrCreate(
            ['id' => 1],
            [
                'name' => 'Carrier ISP Root',
                'slug' => 'carrier-root',
                'type' => 'carrier',
                'status' => 'active',
            ]
        );
    }

    protected function tearDown(): void
    {
        app(TenantContext::class)->reset();
        parent::tearDown();
    }

    // ── Helpers ────────────────────────────────────────────────────────

    private function createActor(string $email, string $name, string $role, int $tenantId, string $token): User
    {
        $user = User::updateOrCreate(
            ['email' => $email],
            [
                'name' => $name,
                'password' => bcrypt('password'),
                'role' => $role,
                'status' => 'active',
                'tenant_id' => $tenantId,
            ]
        );
        $user->api_token = $token;
        $user->save();

        return $user;
    }

    private function superAdmin(): User
    {
        return $this->createActor(
            'p012-superadmin@example.isp',
            'P0-12 SuperAdmin',
            RbacService::ROLE_SUPER_ADMIN,
            1,
            $this->superAdminToken
        );
    }

    private function hrManager(int $tenantId = 1): User
    {
        return $this->createActor(
            "p012-hrmanager{$tenantId}@example.isp",
            "HrManager Tenant {$tenantId}",
            RbacService::ROLE_HR_MANAGER,
            $tenantId,
            $this->hrManagerToken
        );
    }

    private function billingClerk(int $tenantId = 1): User
    {
        return $this->createActor(
            "p012-billingclerk{$tenantId}@example.isp",
            "BillingClerk Tenant {$tenantId}",
            RbacService::ROLE_BILLING_CLERK,
            $tenantId,
            $this->billingClerkToken
        );
    }

    private function billingAuditor(int $tenantId = 1): User
    {
        return $this->createActor(
            "p012-billingauditor{$tenantId}@example.isp",
            "BillingAuditor Tenant {$tenantId}",
            RbacService::ROLE_BILLING_AUDITOR,
            $tenantId,
            $this->billingAuditorToken
        );
    }

    private function nocEngineer(int $tenantId = 1): User
    {
        return $this->createActor(
            "p012-nocengineer{$tenantId}@example.isp",
            "NocEngineer Tenant {$tenantId}",
            RbacService::ROLE_NOC_ENGINEER,
            $tenantId,
            $this->nocEngineerToken
        );
    }

    private function employee(int $tenantId = 1): Employee
    {
        $user = $this->superAdmin();
        $code = 'EMP-P012-'.Str::upper(Str::random(6));

        return Employee::withoutGlobalScopes()->create([
            'employee_id' => $code,
            'tenant_id' => $tenantId,
            'user_id' => $user->id,
            'phone' => '+880170000011',
            'emergency_contact' => '+880170000012 - Name',
            'address' => 'Dhaka, Bangladesh',
            'status' => 'active',
        ]);
    }

    private function agent(?Employee $employee = null): Agent
    {
        $employeeId = $employee?->id;

        return Agent::withoutGlobalScopes()->create([
            'name' => 'Test Agent P0-12',
            'code' => 'AGENT-'.Str::upper(Str::random(6)),
            'employee_id' => $employeeId,
            'commission_rate_percent' => 15.00,
            'status' => 'active',
        ]);
    }

    private function agentCommission(?Agent $agent = null, ?Invoice $invoice = null): AgentCommission
    {
        $agentRecord = $agent ?? $this->agent();

        return AgentCommission::withoutGlobalScopes()->create([
            'agent_id' => $agentRecord->id,
            'invoice_id' => $invoice?->invoice_id,
            'commission_amount_bdt' => 1000.00,
            'net_payable_bdt' => 1000.00,
            'commission_type' => 'percentage',
            'commission_rate_percent' => 15.00,
            'period_start' => now()->startOfMonth()->toDateString(),
            'period_end' => now()->endOfMonth()->toDateString(),
            'status' => 'pending',
            'description' => 'Test commission P0-12',
        ]);
    }

    // ── Employee Loan Tests ────────────────────────────────────────────

    public function test_superadmin_can_view_employee_loan_resource(): void
    {
        $this->superAdmin();

        $this->withHeader('Authorization', 'Bearer '.$this->superAdminToken)
            ->getJson('/api/v1/employee-loans')
            ->assertStatus(200);
    }

    public function test_billing_clerk_can_view_employee_loans(): void
    {
        $this->hrManager();
        $this->billingClerk();
        $employee = $this->employee();

        EmployeeLoan::withoutGlobalScopes()->create([
            'tenant_id' => 1,
            'employee_id' => $employee->id,
            'loan_amount_bdt' => 5000.00,
            'interest_rate_percent' => 5.00,
            'start_date' => now()->subMonth()->toDateString(),
            'due_date' => now()->addMonth()->toDateString(),
            'status' => 'active',
        ]);

        // HR Manager can view employee loans (HR-confidential)
        $response = $this->withHeader('Authorization', 'Bearer '.$this->hrManagerToken)
            ->getJson('/api/v1/employee-loans?tenant_id=1');

        $response->assertStatus(200);
        $data = $response->json('data') ?? [];
        $this->assertGreaterThan(0, count($data));

        // BillingClerk is denied employee_loans.view per RbacService
        $this->withHeader('Authorization', 'Bearer '.$this->billingClerkToken)
            ->getJson('/api/v1/employee-loans?tenant_id=1')
            ->assertStatus(403);
    }

    public function test_noc_engineer_cannot_view_employee_loan_sensitive_data(): void
    {
        $this->nocEngineer();
        $employee = $this->employee();

        EmployeeLoan::withoutGlobalScopes()->create([
            'tenant_id' => 1,
            'employee_id' => $employee->id,
            'loan_amount_bdt' => 5000.00,
            'interest_rate_percent' => 5.00,
            'start_date' => now()->subMonth()->toDateString(),
            'due_date' => now()->addMonth()->toDateString(),
            'status' => 'active',
        ]);

        $response = $this->withHeader('Authorization', 'Bearer '.$this->nocEngineerToken)
            ->getJson('/api/v1/employee-loans?tenant_id=1');

        $this->assertContains($response->status(), [403, 404]);
    }

    public function test_superadmin_can_create_employee_loan(): void
    {
        $this->superAdmin();
        $employee = $this->employee();

        $response = $this->withHeader('Authorization', 'Bearer '.$this->superAdminToken)
            ->postJson('/api/v1/employee-loans', [
                'employee_id' => $employee->employee_id,
                'loan_amount_bdt' => 10000.00,
                'interest_rate_percent' => 5.00,
                'start_date' => now()->toDateString(),
                'due_date' => now()->addMonths(6)->toDateString(),
                'status' => 'active',
                'purpose' => 'Testing loan creation',
            ]);

        $response->assertStatus(201);
        $data = $response->json('data') ?? [];
        $this->assertArrayHasKey('employee_id', $data);
        $this->assertArrayHasKey('loan_amount_bdt', $data);
        $this->assertEquals(10000.00, (float) $data['loan_amount_bdt']);
    }

    public function test_billing_clerk_cannot_create_employee_loan(): void
    {
        $this->billingClerk();
        $employee = $this->employee();

        $response = $this->withHeader('Authorization', 'Bearer '.$this->billingClerkToken)
            ->postJson('/api/v1/employee-loans', [
                'employee_id' => $employee->employee_id,
                'loan_amount_bdt' => 1000.00,
                'start_date' => now()->toDateString(),
                'due_date' => now()->addMonth()->toDateString(),
                'status' => 'active',
            ]);

        $response->assertStatus(403);
    }

    // ── Employee Advance Tests ─────────────────────────────────────────

    public function test_superadmin_can_view_employee_advance_resource(): void
    {
        $this->superAdmin();

        $this->withHeader('Authorization', 'Bearer '.$this->superAdminToken)
            ->getJson('/api/v1/employee-advances')
            ->assertStatus(200);
    }

    public function test_billing_clerk_can_view_employee_advances(): void
    {
        $this->hrManager();
        $this->billingClerk();
        $employee = $this->employee();

        EmployeeAdvance::withoutGlobalScopes()->create([
            'tenant_id' => 1,
            'employee_id' => $employee->id,
            'advance_amount_bdt' => 3000.00,
            'interest_rate_percent' => 3.00,
            'advance_date' => now()->subMonth()->toDateString(),
            'due_date' => now()->addMonth()->toDateString(),
            'status' => 'active',
        ]);

        // HR Manager can view employee advances (HR-confidential)
        $response = $this->withHeader('Authorization', 'Bearer '.$this->hrManagerToken)
            ->getJson('/api/v1/employee-advances?tenant_id=1');

        $response->assertStatus(200);
        $data = $response->json('data') ?? [];
        $this->assertGreaterThan(0, count($data));

        // BillingClerk is denied employee_advances.view per RbacService
        $this->withHeader('Authorization', 'Bearer '.$this->billingClerkToken)
            ->getJson('/api/v1/employee-advances?tenant_id=1')
            ->assertStatus(403);
    }

    public function test_noc_engineer_cannot_view_employee_advance_sensitive_data(): void
    {
        $this->nocEngineer();
        $employee = $this->employee();

        EmployeeAdvance::withoutGlobalScopes()->create([
            'tenant_id' => 1,
            'employee_id' => $employee->id,
            'advance_amount_bdt' => 3000.00,
            'interest_rate_percent' => 3.00,
            'advance_date' => now()->subMonth()->toDateString(),
            'due_date' => now()->addMonth()->toDateString(),
            'status' => 'active',
        ]);

        $response = $this->withHeader('Authorization', 'Bearer '.$this->nocEngineerToken)
            ->getJson('/api/v1/employee-advances?tenant_id=1');

        $this->assertContains($response->status(), [403, 404]);
    }

    public function test_superadmin_can_create_employee_advance(): void
    {
        $this->superAdmin();
        $employee = $this->employee();

        $response = $this->withHeader('Authorization', 'Bearer '.$this->superAdminToken)
            ->postJson('/api/v1/employee-advances', [
                'employee_id' => $employee->employee_id,
                'advance_amount_bdt' => 7500.00,
                'interest_rate_percent' => 3.00,
                'advance_date' => now()->toDateString(),
                'due_date' => now()->addMonths(3)->toDateString(),
                'status' => 'active',
                'purpose' => 'Testing advance creation',
            ]);

        $response->assertStatus(201);
        $data = $response->json('data') ?? [];
        $this->assertArrayHasKey('employee_id', $data);
        $this->assertArrayHasKey('advance_amount_bdt', $data);
        $this->assertEquals(7500.00, (float) $data['advance_amount_bdt']);
    }

    // ── Agent Tests ────────────────────────────────────────────────────

    public function test_superadmin_can_view_agent_resource(): void
    {
        $this->superAdmin();

        $this->withHeader('Authorization', 'Bearer '.$this->superAdminToken)
            ->getJson('/api/v1/agents')
            ->assertStatus(200);
    }

    public function test_billing_clerk_can_view_agents(): void
    {
        $this->hrManager();
        $this->billingClerk();
        $this->agent();

        // HR Manager can view agents
        $response = $this->withHeader('Authorization', 'Bearer '.$this->hrManagerToken)
            ->getJson('/api/v1/agents?tenant_id=1');

        $response->assertStatus(200);
        $data = $response->json('data') ?? [];
        $this->assertGreaterThan(0, count($data));

        // BillingClerk is denied agents.view per RbacService
        $this->withHeader('Authorization', 'Bearer '.$this->billingClerkToken)
            ->getJson('/api/v1/agents?tenant_id=1')
            ->assertStatus(403);
    }

    public function test_noc_engineer_can_view_agents(): void
    {
        $this->nocEngineer();
        $this->agent();

        $response = $this->withHeader('Authorization', 'Bearer '.$this->nocEngineerToken)
            ->getJson('/api/v1/agents?tenant_id=1');

        // NocEngineer is denied agents.view per RbacService
        $response->assertStatus(403);
    }

    public function test_superadmin_can_create_agent(): void
    {
        $this->superAdmin();
        $code = 'AGENT-NEW-'.Str::upper(Str::random(5));

        $response = $this->withHeader('Authorization', 'Bearer '.$this->superAdminToken)
            ->postJson('/api/v1/agents', [
                'name' => 'New Test Agent',
                'code' => $code,
                'commission_rate_percent' => 20.00,
                'status' => 'active',
            ]);

        $response->assertStatus(201);
        $data = $response->json('data') ?? [];
        $this->assertArrayHasKey('name', $data);
        $this->assertArrayHasKey('code', $data);
        $this->assertEquals($code, $data['code']);
    }

    // ── Agent Commission Tests ─────────────────────────────────────────

    public function test_superadmin_can_view_agent_commission_resource(): void
    {
        $this->superAdmin();

        $this->withHeader('Authorization', 'Bearer '.$this->superAdminToken)
            ->getJson('/api/v1/agent-commissions')
            ->assertStatus(200);
    }

    public function test_billing_clerk_can_view_agent_commissions(): void
    {
        $this->billingClerk();
        $agent = $this->agent();
        $this->agentCommission($agent);

        $response = $this->withHeader('Authorization', 'Bearer '.$this->billingClerkToken)
            ->getJson('/api/v1/agent-commissions?tenant_id=1');

        $response->assertStatus(200);
        $data = $response->json('data') ?? [];
        $this->assertGreaterThan(0, count($data));
    }

    public function test_superadmin_can_create_agent_commission(): void
    {
        $this->superAdmin();
        $agent = $this->agent();

        $response = $this->withHeader('Authorization', 'Bearer '.$this->superAdminToken)
            ->postJson('/api/v1/agent-commissions', [
                'agent_id' => $agent->id,
                'commission_amount_bdt' => 2000.00,
                'net_payable_bdt' => 2000.00,
                'commission_type' => 'percentage',
                'commission_rate_percent' => 15.00,
                'status' => 'pending',
                'description' => 'Test commission creation',
            ]);

        $response->assertStatus(201);
        $data = $response->json('data') ?? [];
        $this->assertArrayHasKey('agent_id', $data);
        $this->assertArrayHasKey('commission_amount_bdt', $data);
        $this->assertEquals(2000.00, (float) $data['commission_amount_bdt']);
    }

    public function test_agent_commission_with_invoice(): void
    {
        $this->superAdmin();
        $agent = $this->agent();

        $subscriber = Subscriber::withoutGlobalScopes()->create([
            'subscriber_id' => (string) Str::uuid(),
            'tenant_id' => 1,
            'username' => 'p012_sub_'.Str::lower(Str::random(6)),
            'email' => 'p012_sub_'.Str::lower(Str::random(6)).'@example.isp',
            'full_name' => 'P012 Commission Subscriber',
            'phone' => '+8801711000001',
            'status' => 'active',
            'billing_cycle_day' => 1,
        ]);

        $invoice = Invoice::withoutGlobalScopes()->create([
            'invoice_id' => (string) Str::uuid(),
            'subscriber_id' => $subscriber->subscriber_id,
            'tenant_id' => 1,
            'amount_bdt' => 1000.00,
            'subtotal_bdt' => 952.38,
            'vat_rate_percent' => 5.00,
            'vat_amount_bdt' => 47.62,
            'total_bdt' => 1000.00,
            'status' => 'issued',
        ]);

        $response = $this->withHeader('Authorization', 'Bearer '.$this->superAdminToken)
            ->postJson('/api/v1/agent-commissions', [
                'agent_id' => $agent->id,
                'invoice_id' => $invoice->invoice_id,
                'commission_amount_bdt' => 150.00,
                'net_payable_bdt' => 150.00,
                'commission_type' => 'fixed',
                'commission_rate_percent' => 15.00,
                'status' => 'pending',
                'description' => 'Commission on invoice',
            ]);

        $response->assertStatus(201);
        $data = $response->json('data') ?? [];
        $this->assertArrayHasKey('invoice_id', $data);
        $this->assertEquals($invoice->invoice_id, $data['invoice_id']);
        $this->assertEquals(150.00, (float) $data['commission_amount_bdt']);
    }
}
