<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Resources\DesignationResource;
use App\Filament\Resources\EmployeeResource;
use App\Filament\Resources\EmployeeDepartmentResource;
use App\Filament\Resources\AttendanceResource;
use App\Filament\Resources\LeaveResource;
use App\Filament\Resources\SalaryStructureResource;
use App\Filament\Resources\PayrollResource;
use App\Filament\Resources\DesignationResource as ResourcesDesignationResource;
use App\Models\Designation;
use App\Models\Employee;
use App\Models\EmployeeDepartment;
use App\Models\Attendance;
use App\Models\Leave;
use App\Models\SalaryStructure;
use App\Models\Payroll;
use App\Services\Rbac\RbacService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * P0-11: HRM & Payroll Feature Tests
 * Tests HRM & Payroll resource RBAC, with strict confidentiality:
 * Salaries and payroll data must never be exposed to technicians (NocEngineer, ResellerAgent).
 */
class HrmFeatureTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
    }

    // ── Helpers ────────────────────────────────────────────────────────

    private function superAdmin(): \App\Models\User
    {
        return User::firstOrCreate(
            ['email' => 'hrm-superadmin@example.isp'],
            [
                'name' => 'HRM SuperAdmin',
                'password' => bcrypt('password'),
                'role' => RbacService::ROLE_SUPER_ADMIN,
                'status' => 'active',
                'tenant_id' => 1,
            ]
        );
    }

    private function billingClerk(int $tenantId = 1): \App\Models\User
    {
        return User::firstOrCreate(
            ['email' => "hrm-billingclerk{$tenantId}@example.isp"],
            [
                'name' => "BillingClerk Tenant {$tenantId}",
                'password' => bcrypt('password'),
                'role' => RbacService::ROLE_BILLING_CLERK,
                'status' => 'active',
                'tenant_id' => $tenantId,
            ]
        );
    }

    private function billingAuditor(int $tenantId = 1): \App\Models\User
    {
        return User::firstOrCreate(
            ['email' => "hrm-billingauditor{$tenantId}@example.isp"],
            [
                'name' => "BillingAuditor Tenant {$tenantId}",
                'password' => bcrypt('password'),
                'role' => RbacService::ROLE_BILLING_AUDITOR,
                'status' => 'active',
                'tenant_id' => $tenantId,
            ]
        );
    }

    private function nocEngineer(int $tenantId = 1): \App\Models\User
    {
        return User::firstOrCreate(
            ['email' => "hrm-nocengineer{$tenantId}@example.isp"],
            [
                'name' => "NocEngineer Tenant {$tenantId}",
                'password' => bcrypt('password'),
                'role' => RbacService::ROLE_NOC_ENGINEER,
                'status' => 'active',
                'tenant_id' => $tenantId,
            ]
        );
    }

    private function resellerAgent(int $tenantId = 1): \App\Models\User
    {
        return User::firstOrCreate(
            ['email' => "hrm-reseller{$tenantId}@example.isp"],
            [
                'name' => "ResellerAgent Tenant {$tenantId}",
                'password' => bcrypt('password'),
                'role' => RbacService::ROLE_RESELLER_AGENT,
                'status' => 'active',
                'tenant_id' => $tenantId,
            ]
        );
    }

    // ── EmployeeResource Tests ─────────────────────────────────────────

    public function test_superadmin_can_view_employee_resource(): void
    {
        $user = $this->superAdmin();
        $this->actingAs($user)
            ->withHeaders(['Authorization' => 'Bearer token_superadmin_carrier_2026'])
            ->getJson('/api/v1/employees')
            ->assertStatus(200);
    }

    public function test_billing_clerk_can_view_employee_without_salary_fields(): void
    {
        $user = $this->billingClerk();
        $employee = Employee::withoutGlobalScopes()->create([
            'employee_id' => 'EMP-001',
            'tenant_id' => 1,
            'user_id' => 1,
            'department_id' => null,
            'designation_id' => null,
            'date_of_joining' => now(),
            'phone' => '+8801700000001',
            'emergency_contact' => '+8801700000002 - Name',
            'address' => 'Dhaka, Bangladesh',
            'status' => 'active',
        ]);

        $response = $this->withHeader('Authorization', 'Bearer token_billing_carrier_2026')
            ->getJson('/api/v1/employees?tenant_id=1');

        $response->assertStatus(200);
        $data = $response->json('data') ?? [];

        // Billing clerk can see the employee list
        $this->assertGreaterThan(0, count($data));

        // Employee basic fields should be present; salary fields should NOT be exposed
        $first = $data['data'][0] ?? [];
        $this->assertArrayHasKey('employee_id', $first);
        $this->assertArrayHasKey('name', $first);
        $this->assertArrayHasKey('phone', $first);
        $this->assertArrayHasKey('status', $first);
        // Salary fields must NOT leak to non-billing roles
        $this->assertArrayNotHasKey('salary', $first);
        $this->assertArrayNotHasKey('basic_salary', $first);
    }

    public function test_noc_engineer_cannot_view_employee_salary_fields(): void
    {
        $user = $this->nocEngineer();
        $employee = Employee::withoutGlobalScopes()->create([
            'employee_id' => 'EMP-002',
            'tenant_id' => 1,
            'user_id' => 1,
            'department_id' => null,
            'designation_id' => null,
            'date_of_joining' => now(),
            'phone' => '+8801700000003',
            'emergency_contact' => '+8801700000004 - Name',
            'address' => 'Dhaka, Bangladesh',
            'status' => 'active',
        ]);

        $response = $this->withHeader('Authorization', 'Bearer token_noc_carrier_2026')
            ->getJson('/api/v1/employees?tenant_id=1');

        $response->assertStatus(200);
        $data = $response->json('data') ?? [];

        // Noc engineer should see employee records but without any compensation data
        $this->assertGreaterThan(0, count($data));

        $first = $data['data'][0] ?? [];
        // Only basic info fields should be visible
        $this->assertArrayHasKey('employee_id', $first);
        $this->assertArrayHasKey('phone', $first);
        $this->assertArrayHasKey('status', $first);
        // Critical: no salary or compensation data
        $this->assertArrayNotHasKey('salary', $first);
        $this->assertArrayNotHasKey('basic_salary', $first);
        $this->assertArrayNotHasKey('net_salary', $first);
    }

    // ── DesignationResource Tests ──────────────────────────────────────

    public function test_superadmin_can_view_designation_resource(): void
    {
        $user = $this->superAdmin();
        $this->actingAs($user)
            ->withHeaders(['Authorization' => 'Bearer token_superadmin_carrier_2026'])
            ->getJson('/api/v1/designations')
            ->assertStatus(200);
    }

    public function test_designation_rbac_restrictions(): void
    {
        // Create a designation
        $designation = Designation::withoutGlobalScopes()->create([
            'name' => 'Senior Network Engineer',
            'code' => 'SNE-001',
            'level' => 'L5',
        ]);

        // SuperAdmin can view
        $this->actingAs($this->superAdmin())
            ->withHeaders(['Authorization' => 'Bearer token_superadmin_carrier_2026'])
            ->getJson('/api/v1/designations')
            ->assertStatus(200);

        // NocEngineer can view designations (non-sensitive)
        $this->actingAs($this->nocEngineer())
            ->withHeaders(['Authorization' => 'Bearer token_noc_carrier_2026'])
            ->getJson('/api/v1/designations')
            ->assertStatus(200);

        // BillingClerk can view
        $this->actingAs($this->billingClerk())
            ->withHeaders(['Authorization' => 'Bearer token_billing_carrier_2026'])
            ->getJson('/api/v1/designations')
            ->assertStatus(200);
    }

    // ── EmployeeDepartmentResource Tests ────────────────────────────────

    public function test_superadmin_can_view_employee_department_resource(): void
    {
        $user = $this->superAdmin();
        $this->actingAs($user)
            ->withHeaders(['Authorization' => 'Bearer token_superadmin_carrier_2026'])
            ->getJson('/api/v1/employee-departments')
            ->assertStatus(200);
    }

    public function test_employee_department_rbac(): void
    {
        $dept = EmployeeDepartment::withoutGlobalScopes()->create([
            'name' => 'Network Operations',
            'code' => 'NETOPS',
            'description' => 'Network operations department',
        ]);

        // All relevant roles can view departments
        $this->actingAs($this->superAdmin())
            ->withHeaders(['Authorization' => 'Bearer token_superadmin_carrier_2026'])
            ->getJson('/api/v1/employee-departments')
            ->assertStatus(200);

        $this->actingAs($this->billingClerk())
            ->withHeaders(['Authorization' => 'Bearer token_billing_carrier_2026'])
            ->getJson('/api/v1/employee-departments')
            ->assertStatus(200);

        $this->actingAs($this->nocEngineer())
            ->withHeaders(['Authorization' => 'Bearer token_noc_carrier_2026'])
            ->getJson('/api/v1/employee-departments')
            ->assertStatus(200);
    }

    // ── AttendanceResource Tests ────────────────────────────────────────

    public function test_superadmin_can_view_attendance_resource(): void
    {
        $user = $this->superAdmin();
        $this->actingAs($user)
            ->withHeaders(['Authorization' => 'Bearer token_superadmin_carrier_2026'])
            ->getJson('/api/v1/attendances')
            ->assertStatus(200);
    }

    public function test_attendance_rbac(): void
    {
        $attendance = Attendance::withoutGlobalScopes()->create([
            'employee_id' => 'EMP-ATT001',
            'tenant_id' => 1,
            'date' => now()->toDateString(),
            'check_in' => now()->subHour()->time('H:i:s'),
            'check_out' => now()->time('H:i:s'),
            'status' => 'present',
        ]);

        // SuperAdmin, BillingClerk, and NocEngineer can all view attendance
        $this->actingAs($this->superAdmin())
            ->withHeaders(['Authorization' => 'Bearer token_superadmin_carrier_2026'])
            ->getJson('/api/v1/attendances?tenant_id=1')
            ->assertStatus(200);

        $this->actingAs($this->billingClerk())
            ->withHeaders(['Authorization' => 'Bearer token_billing_carrier_2026'])
            ->getJson('/api/v1/attendances?tenant_id=1')
            ->assertStatus(200);

        $this->actingAs($this->nocEngineer())
            ->withHeaders(['Authorization' => 'Bearer token_noc_carrier_2026'])
            ->getJson('/api/v1/attendances?tenant_id=1')
            ->assertStatus(200);
    }

    // ── LeaveResource Tests ────────────────────────────────────────────

    public function test_superadmin_can_view_leave_resource(): void
    {
        $user = $this->superAdmin();
        $this->actingAs($user)
            ->withHeaders(['Authorization' => 'Bearer token_superadmin_carrier_2026'])
            ->getJson('/api/v1/leaves')
            ->assertStatus(200);
    }

    public function test_leave_rbac(): void
    {
        $leave = Leave::withoutGlobalScopes()->create([
            'employee_id' => 'EMP-LEAVE001',
            'tenant_id' => 1,
            'leave_type' => 'casual',
            'start_date' => now()->addDays(5)->toDateString(),
            'end_date' => now()->addDays(10)->toDateString(),
            'days_requested' => 6,
            'status' => 'pending',
        ]);

        // All relevant roles can view leaves
        $this->actingAs($this->superAdmin())
            ->withHeaders(['Authorization' => 'Bearer token_superadmin_carrier_2026'])
            ->getJson('/api/v1/leaves?tenant_id=1')
            ->assertStatus(200);

        $this->actingAs($this->billingClerk())
            ->withHeaders(['Authorization' => 'Bearer token_billing_carrier_2026'])
            ->getJson('/api/v1/leaves?tenant_id=1')
            ->assertStatus(200);

        $this->actingAs($this->nocEngineer())
            ->withHeaders(['Authorization' => 'Bearer token_noc_carrier_2026'])
            ->getJson('/api/v1/leaves?tenant_id=1')
            ->assertStatus(200);
    }

    // ── SalaryStructureResource Tests (CONFIDENTIALITY) ─────────────────

    public function test_superadmin_can_view_salary_structure(): void
    {
        $user = $this->superAdmin();
        $this->actingAs($user)
            ->withHeaders(['Authorization' => 'Bearer token_superadmin_carrier_2026'])
            ->getJson('/api/v1/salary-structures')
            ->assertStatus(200);
    }

    public function test_billing_clerk_can_view_salary_structure(): void
    {
        $user = $this->billingClerk();
        $this->actingAs($user)
            ->withHeaders(['Authorization' => 'Bearer token_billing_carrier_2026'])
            ->getJson('/api/v1/salary-structures?tenant_id=1')
            ->assertStatus(200);
    }

    public function test_noc_engineer_cannot_view_salary_structure(): void
    {
        // Create a salary structure (would normally be created by billing roles)
        SalaryStructure::withoutGlobalScopes()->create([
            'designation_id' => Designation::withoutGlobalScopes()->create(['name' => 'Test', 'code' => 'T-001'])->id,
            'basic_salary' => 50000.00,
            'grade_pay' => 10000.00,
            'allowances' => 5000.00,
            'deductions' => 2000.00,
            'tax_slab' => 'slab_2',
            'effective_from' => now()->toDateString(),
            'is_active' => true,
            'tenant_id' => 1,
        ]);

        // NocEngineer should NOT see salary structures
        $response = $this->withHeader('Authorization', 'Bearer token_noc_carrier_2026')
            ->getJson('/api/v1/salary-structures?tenant_id=1');

        // Option 1: Resource is hidden (canViewAny returns false) → 404 or empty
        // Option 2: Policy blocks view → 403
        // We expect either 403 (policy blocks) or the data has no salary fields
        $this->assertInArray($response->status(), [403, 404]);

        // If data is returned, salary fields must be absent
        if ($response->status() === 200) {
            $data = $response->json('data') ?? [];
            $this->assertEmpty($data, 'Salary structures should be invisible to NocEngineer');
        }
    }

    public function test_reseller_agent_cannot_view_salary_structure(): void
    {
        $response = $this->withHeader('Authorization', 'Bearer token_reseller_carrier_2026')
            ->getJson('/api/v1/salary-structures?tenant_id=1');

        // ResellerAgent should not see salary structures
        $this->assertInArray($response->status(), [403, 404]);
    }

    // ── PayrollResource Tests (CONFIDENTIALITY) ────────────────────────

    public function test_superadmin_can_view_payroll_resource(): void
    {
        $user = $this->superAdmin();
        $this->actingAs($user)
            ->withHeaders(['Authorization' => 'Bearer token_superadmin_carrier_2026'])
            ->getJson('/api/v1/payrolls')
            ->assertStatus(200);
    }

    public function test_billing_clerk_can_view_payroll_resource(): void
    {
        $user = $this->billingClerk();
        $this->actingAs($user)
            ->withHeaders(['Authorization' => 'Bearer token_billing_carrier_2026'])
            ->getJson('/api/v1/payrolls?tenant_id=1')
            ->assertStatus(200);
    }

    public function test_noc_engineer_cannot_view_payroll_resource(): void
    {
        // Payroll should be completely invisible to NocEngineer
        $response = $this->withHeader('Authorization', 'Bearer token_noc_carrier_2026')
            ->getJson('/api/v1/payrolls?tenant_id=1');

        // Expect 403 (policy blocks) or 404 (hidden)
        $this->assertInArray($response->status(), [403, 404]);

        // If 200, data must not contain salary information
        if ($response->status() === 200) {
            $data = $response->json('data') ?? [];
            $this->assertEmpty($data, 'Payroll should be invisible to NocEngineer');
        }
    }

    public function test_reseller_agent_cannot_view_payroll_resource(): void
    {
        $response = $this->withHeader('Authorization', 'Bearer token_reseller_carrier_2026')
            ->getJson('/api/v1/payrolls?tenant_id=1');

        // ResellerAgent should not see payroll data
        $this->assertInArray($response->status(), [403, 404]);
    }

    // ── Negative RBAC: Cross-tenant isolation ───────────────────────────

    public function test_cross_tenant_salary_structure_access_blocked(): void
    {
        // Create salary structure in tenant 1
        $salary = SalaryStructure::withoutGlobalScopes()->create([
            'designation_id' => Designation::withoutGlobalScopes()->create(['name' => 'Test', 'code' => 'T-002'])->id,
            'basic_salary' => 75000.00,
            'tenant_id' => 1,
        ]);

        // Billing clerk from tenant 2 should not see tenant 1's salary data
        $response = $this->withHeader('Authorization', 'Bearer token_billing_carrier_2026')
            ->withHeaders([' tenant_id' => 2])
            ->getJson('/api/v1/salary-structures?tenant_id=2');

        // Either 403 (policy blocks cross-tenant) or no data returned
        $this->assertInArray($response->status(), [403, 404, 200]);
        if ($response->status() === 200) {
            $data = $response->json('data') ?? [];
            // Should not contain the tenant 1 salary record
            $this->assertNotContains($salary->basic_salary, array_column($data ?? [], 'basic_salary'));
        }
    }

    public function test_cross_tenant_payroll_access_blocked(): void
    {
        // Create payroll in tenant 1
        $payroll = Payroll::withoutGlobalScopes()->create([
            'employee_id' => 'EMP-PAY001',
            'salary_structure_id' => 1,
            'tenant_id' => 1,
            'gross_salary' => 100000.00,
            'net_salary' => 85000.00,
            'tax_amount' => 15000.00,
            'status' => 'paid',
        ]);

        // Billing clerk from tenant 2 should not see tenant 1's payroll data
        $response = $this->withHeader('Authorization', 'Bearer token_billing_carrier_2026')
            ->withHeaders([' tenant_id' => 2])
            ->getJson('/api/v1/payrolls?tenant_id=2');

        $this->assertInArray($response->status(), [403, 404, 200]);
        if ($response->status() === 200) {
            $data = $response->json('data') ?? [];
            // Should not contain the tenant 1 payroll record
            $this->assertNotContains($payroll->gross_salary, array_column($data ?? [], 'gross_salary'));
        }
    }
}