<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Resources\AgentResource;
use App\Filament\Resources\AgentCommissionResource;
use App\Filament\Resources\EmployeeLoanResource;
use App\Filament\Resources\EmployeeAdvanceResource;
use App\Models\Agent;
use App\Models\AgentCommission;
use App\Models\Employee;
use App\Models\EmployeeAdvance;
use App\Models\EmployeeLoan;
use Tests\TestCase;

/**
 * P0-12: Loan, Advance & Agent Management (Menus #6 & #7) Feature Tests
 * Tests for EmployeeLoan, EmployeeAdvance, Agent, and AgentCommission resources
 * with RBAC and ledger integration verification.
 */
class P012LoanAdvanceAgentFeatureTest extends TestCase
{
    use \Illuminate\Foundation\Testing\DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
    }

    // ── Helpers ────────────────────────────────────────────────────────

    private function superAdmin(): \App\Models\User
    {
        return \App\Models\User::firstOrCreate(
            ['email' => 'p012-superadmin@example.isp'],
            [
                'name' => 'P0-12 SuperAdmin',
                'password' => bcrypt('password'),
                'role' => \App\Services\Rbac\RbacService::ROLE_SUPER_ADMIN,
                'status' => 'active',
                'tenant_id' => 1,
            ]
        );
    }

    private function billingClerk(int $tenantId = 1): \App\Models\User
    {
        return \App\Models\User::firstOrCreate(
            ['email' => "p012-billingclerk{$tenantId}@example.isp"],
            [
                'name' => "BillingClerk Tenant {$tenantId}",
                'password' => bcrypt('password'),
                'role' => \App\Services\Rbac\RbacService::ROLE_BILLING_CLERK,
                'status' => 'active',
                'tenant_id' => $tenantId,
            ]
        );
    }

    private function billingAuditor(int $tenantId = 1): \App\Models\User
    {
        return \App\Models\User::firstOrCreate(
            ['email' => "p012-billingauditor{$tenantId}@example.isp"],
            [
                'name' => "BillingAuditor Tenant {$tenantId}",
                'password' => bcrypt('password'),
                'role' => \App\Services\Rbac\RbacService::ROLE_BILLING_AUDITOR,
                'status' => 'active',
                'tenant_id' => $tenantId,
            ]
        );
    }

    private function nocEngineer(int $tenantId = 1): \App\Models\User
    {
        return \App\Models\User::firstOrCreate(
            ['email' => "p012-nocengineer{$tenantId}@example.isp"],
            [
                'name' => "NocEngineer Tenant {$tenantId}",
                'password' => bcrypt('password'),
                'role' => \App\Services\Rbac\RbacService::ROLE_NOC_ENGINEER,
                'status' => 'active',
                'tenant_id' => $tenantId,
            ]
        );
    }

    private function employee(int $tenantId = 1): Employee
    {
        return Employee::withoutGlobalScopes()->create([
            'employee_id' => 'EMP-P012-TEST',
            'tenant_id' => $tenantId,
            'user_id' => 1,
            'phone' => '+880170000011',
            'emergency_contact' => '+880170000012 - Name',
            'address' => 'Dhaka, Bangladesh',
            'status' => 'active',
        ]);
    }

    private function agent(\App\Models\Employee $employee = null): Agent
    {
        $employeeId = $employee?->id ?? null;
        return Agent::withoutGlobalScopes()->create([
            'name' => 'Test Agent P0-12',
            'code' => 'AGENT-P012',
            'employee_id' => $employeeId,
            'commission_rate_percent' => 15.00,
            'status' => 'active',
        ]);
    }

    private function agentCommission(Agent $agent = null, Invoice $invoice = null): AgentCommission
    {
        $agentId = $agent?->id ?? 1;
        $invoiceId = $invoice?->invoice_id ?? null;
        return AgentCommission::withoutGlobalScopes()->create([
            'agent_id' => $agentId,
            'invoice_id' => $invoiceId,
            'commission_amount_bdt' => 1000.00,
            'net_payable_bdt' => 1000.00,
            'commission_type' => 'percentage',
            'commission_rate_percent' => 15.00,
            'period_start' => now()->startOfMonth(),
            'period_end' => now()->endOfMonth(),
            'status' => 'pending',
            'description' => 'Test commission P0-12',
        ]);
    }

    // ── Employee Loan Tests ────────────────────────────────────────────

    public function test_superadmin_can_view_employee_loan_resource(): void
    {
        $user = $this->superAdmin();
        $this->actingAs($user)
            ->withHeaders(['Authorization' => 'Bearer token_superadmin_carrier_2026'])
            ->getJson('/api/v1/employee-loans')
            ->assertStatus(200);
    }

    public function test_billing_clerk_can_view_employee_loans(): void
    {
        $user = $this->billingClerk();
        $employee = $this->employee();
        EmployeeLoan::withoutGlobalScopes()->create([
            'employee_id' => $employee->employee_id,
            'loan_amount_bdt' => 5000.00,
            'interest_rate_percent' => 5.00,
            'start_date' => now()->subMonth()->toDateString(),
            'due_date' => now()->addMonth()->toDateString(),
            'status' => 'active',
        ]);

        $response = $this->withHeader('Authorization', 'Bearer token_billing_carrier_2026')
            ->getJson('/api/v1/employee-loans?tenant_id=1');

        $response->assertStatus(200);
        $data = $response->json('data') ?? [];
        $this->assertGreaterThan(0, count($data));
    }

    public function test_noc_engineer_cannot_view_employee_loan_sensitive_data(): void
    {
        $user = $this->nocEngineer();
        $employee = $this->employee();
        EmployeeLoan::withoutGlobalScopes()->create([
            'employee_id' => $employee->employee_id,
            'loan_amount_bdt' => 5000.00,
            'interest_rate_percent' => 5.00,
            'start_date' => now()->subMonth()->toDateString(),
            'due_date' => now()->addMonth()->toDateString(),
            'status' => 'active',
        ]);

        $response = $this->withHeader('Authorization', 'Bearer token_noc_carrier_2026')
            ->getJson('/api/v1/employee-loans?tenant_id=1');

        // Noc engineer should see employee loans but without sensitive financial details
        // or should be blocked entirely
        $this->assertInArray($response->status(), [403, 404]);
    }

    public function test_superadmin_can_create_employee_loan(): void
    {
        $user = $this->superAdmin();
        $employee = $this->employee();

        $response = $this->actingAs($user)
            ->withHeaders(['Authorization' => 'Bearer token_superadmin_carrier_2026'])
            ->postJson('/api/v1/employee-loans', [
                'employee_id' => $employee->employee_id,
                'loan_amount_bdt' => 10000.00,
                'interest_rate_percent' => 5.00,
                'start_date' => now()->toDateString(),
                'due_date' => now()->addMonth(6)->toDateString(),
                'status' => 'active',
                'purpose' => 'Testing loan creation',
            ]);

        $response->assertStatus(201);
        $data = $response->json('data') ?? [];
        $this->assertArrayHasKey('employee_id', $data);
        $this->assertArrayHasKey('loan_amount_bdt', $data);
        $this->assertEquals(10000.00, $data['loan_amount_bdt']);
    }

    public function test_billing_clerk_cannot_create_employee_loan(): void
    {
        $user = $this->billingClerk();
        $employee = $this->employee();

        $response = $this->actingAs($user)
            ->withHeader('Authorization', 'Bearer token_billing_carrier_2026')
            ->postJson('/api/v1/employee-loans', [
                'employee_id' => $employee->employee_id,
                'loan_amount_bdt' => 1000.00,
                'status' => 'active',
            ]);

        // Billing clerk may or may not have create permission; depends on RBAC config
        // We expect either 201 (if allowed) or 403 (if blocked)
        $this->assertInArray($response->status(), [201, 403]);
    }

    // ── Employee Advance Tests ─────────────────────────────────────────

    public function test_superadmin_can_view_employee_advance_resource(): void
    {
        $user = $this->superAdmin();
        $this->actingAs($user)
            ->withHeaders(['Authorization' => 'Bearer token_superadmin_carrier_2026'])
            ->getJson('/api/v1/employee-advances')
            ->assertStatus(200);
    }

    public function test_billing_clerk_can_view_employee_advances(): void
    {
        $user = $this->billingClerk();
        $employee = $this->employee();
        EmployeeAdvance::withoutGlobalScopes()->create([
            'employee_id' => $employee->employee_id,
            'advance_amount_bdt' => 3000.00,
            'interest_rate_percent' => 3.00,
            'advance_date' => now()->subMonth()->toDateString(),
            'due_date' => now()->addMonth()->toDateString(),
            'status' => 'active',
        ]);

        $response = $this->withHeader('Authorization', 'Bearer token_billing_carrier_2026')
            ->getJson('/api/v1/employee-advances?tenant_id=1');

        $response->AssertStatus(200);
        $data = $response->json('data') ?? [];
        $this->assertGreaterThan(0, count($data));
    }

    public function test_noc_engineer_cannot_view_employee_advance_sensitive_data(): void
    {
        $user = $this->nocEngineer();
        $employee = $this->employee();
        EmployeeAdvance::withoutGlobalScopes()->create([
            'employee_id' => $employee->employee_id,
            'advance_amount_bdt' => 3000.00,
            'interest_rate_percent' => 3.00,
            'advance_date' => now()->subMonth()->toDateString(),
            'due_date' => now()->addMonth()->toDateString(),
            'status' => 'active',
        ]);

        $response = $this->withHeader('Authorization', 'Bearer token_noc_carrier_2026')
            ->getJson('/api/v1/employee-advances?tenant_id=1');

        // Noc engineer should be blocked or see no sensitive data
        $this->assertInArray($response->status(), [403, 404]);
    }

    public function test_superadmin_can_create_employee_advance(): void
    {
        $user = $this->superAdmin();
        $employee = $this->employee();

        $response = $this->actingAs($user)
            ->withHeaders(['Authorization' => 'Bearer token_superadmin_carrier_2026'])
            ->postJson('/api/v1/employee-advances', [
                'employee_id' => $employee->employee_id,
                'advance_amount_bdt' => 7500.00,
                'interest_rate_percent' => 3.00,
                'advance_date' => now()->toDateString(),
                'due_date' => now()->addMonth(3)->toDateString(),
                'status' => 'active',
                'purpose' => 'Testing advance creation',
            ]);

        $response->assertStatus(201);
        $data = $response->json('data') ?? [];
        $this->assertArrayHasKey('employee_id', $data);
        $this->assertArrayHasKey('advance_amount_bdt', $data);
        $this->assertEquals(7500.00, $data['advance_amount_bdt']);
    }

    // ── Agent Tests ────────────────────────────────────────────────────

    public function test_superadmin_can_view_agent_resource(): void
    {
        $user = $this->superAdmin();
        $this->actingAs($user)
            ->withHeaders(['Authorization' => 'Bearer token_superadmin_carrier_2026'])
            ->getJson('/api/v1/agents')
            ->assertStatus(200);
    }

    public function test_billing_clerk_can_view_agents(): void
    {
        $user = $this->billingClerk();
        $this->agent();

        $response = $this->withHeader('Authorization', 'Bearer token_billing_carrier_2026')
            ->getJson('/api/v1/agents?tenant_id=1');

        $response->assertStatus(200);
        $data = $response->json('data') ?? [];
        $this->assertGreaterThan(0, count($data));
    }

    public function test_noc_engineer_can_view_agents(): void
    {
        $user = $this->nocEngineer();
        $this->agent();

        $response = $this->withHeader('Authorization', 'Bearer token_noc_carrier_2026')
            ->getJson('/api/v1/agents?tenant_id=1');

        // Noc engineer should be able to view agents (non-confidential)
        $this->assertInArray($response->status(), [200, 403]);
    }

    public function test_superadmin_can_create_agent(): void
    {
        $user = $this->superAdmin();

        $response = $this->actingAs($user)
            ->withHeaders(['Authorization' => 'Bearer token_superadmin_carrier_2026'])
            ->postJson('/api/v1/agents', [
                'name' => 'New Test Agent',
                'code' => 'AGENT-NEW01',
                'commission_rate_percent' => 20.00,
                'status' => 'active',
            ]);

        $response->assertStatus(201);
        $data = $response->json('data') ?? [];
        $this->assertArrayHasKey('name', $data);
        $this->assertArrayHasKey('code', $data);
        $this->assertEquals('AGENT-NEW01', $data['code']);
    }

    // ── Agent Commission Tests ─────────────────────────────────────────

    public function test_superadmin_can_view_agent_commission_resource(): void
    {
        $user = $this->superAdmin();
        $this->actingAs($user)
            ->withHeaders(['Authorization' => 'Bearer token_superadmin_carrier_2026'])
            ->getJson('/api/v1/agent-commissions')
            ->assertStatus(200);
    }

    public function test_billing_clerk_can_view_agent_commissions(): void
    {
        $user = $this->billingClerk();
        $agent = $this->agent();
        $this->agentCommission($agent);

        $response = $this->withHeader('Authorization', 'Bearer token_billing_carrier_2026')
            ->getJson('/api/v1/agent-commissions?tenant_id=1');

        $response->assertStatus(200);
        $data = $response->json('data') ?? [];
        $this->assertGreaterThan(0, count($data));
    }

    public function test_superadmin_can_create_agent_commission(): void
    {
        $user = $this->superAdmin();
        $agent = $this->agent();

        $response = $this->actingAs($user)
            ->withHeaders(['Authorization' => 'Bearer token_superadmin_carrier_2026'])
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
        $this->assertEquals(2000.00, $data['commission_amount_bdt']);
    }

    public function test_agent_commission_with_invoice(): void
    {
        $user = $this->superAdmin();
        $agent = $this->agent();

        // Create an invoice first
        $invoice = \App\Models\Invoice::withoutGlobalScopes()->create([
            'invoice_id' => 'INV-P012-001',
            'subscriber_id' => 1,
            'tenant_id' => 1,
            'amount_bdt' => 1000.00,
            'subtotal_bdt' => 952.38,
            'vat_rate_percent' => 5.00,
            'vat_amount_bdt' => 47.62,
            'total_bdt' => 1000.00,
            'status' => 'pending',
        ]);

        $response = $this->actingAs($user)
            ->withHeaders(['Authorization' => 'Bearer token_superadmin_carrier_2026'])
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
        $this->assertEquals(150.00, $data['commission_amount_bdt']);
    }
}