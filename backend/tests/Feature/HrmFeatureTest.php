<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\Designation;
use App\Models\Employee;
use App\Models\EmployeeDepartment;
use App\Models\Leave;
use App\Models\Payroll;
use App\Models\SalaryStructure;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Rbac\RbacService;
use App\Services\Tenant\TenantContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * P0-11: HRM & Payroll Feature Tests
 * Tests HRM & Payroll API RBAC, with strict confidentiality:
 * Salaries and payroll data must never be exposed to technicians (NocEngineer, ResellerAgent).
 */
class HrmFeatureTest extends TestCase
{
    use DatabaseTransactions;

    private string $superAdminToken;

    private string $billingClerkToken;

    private string $billingClerkTenant2Token;

    private string $billingAuditorToken;

    private string $nocEngineerToken;

    private string $resellerAgentToken;

    private int $tenant2Id;

    protected function setUp(): void
    {
        parent::setUp();
        app(TenantContext::class)->reset();

        $suffix = Str::lower(Str::random(8));
        $this->superAdminToken = "hrm_sa_{$suffix}";
        $this->billingClerkToken = "hrm_bc1_{$suffix}";
        $this->billingClerkTenant2Token = "hrm_bc2_{$suffix}";
        $this->billingAuditorToken = "hrm_ba_{$suffix}";
        $this->nocEngineerToken = "hrm_noc_{$suffix}";
        $this->resellerAgentToken = "hrm_res_{$suffix}";

        Tenant::firstOrCreate(
            ['id' => 1],
            [
                'name' => 'Carrier ISP Root',
                'slug' => 'carrier-root',
                'type' => 'carrier',
                'status' => 'active',
            ]
        );

        $tenant2 = Tenant::firstOrCreate(
            ['slug' => 'hrm-isolation-tenant-2'],
            [
                'name' => 'HRM Isolation Tenant 2',
                'type' => 'reseller',
                'status' => 'active',
            ]
        );
        $this->tenant2Id = (int) $tenant2->id;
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
            'hrm-superadmin@example.isp',
            'HRM SuperAdmin',
            RbacService::ROLE_SUPER_ADMIN,
            1,
            $this->superAdminToken
        );
    }

    private function billingClerk(int $tenantId = 1): User
    {
        $token = $tenantId === 1 ? $this->billingClerkToken : $this->billingClerkTenant2Token;

        return $this->createActor(
            "hrm-billingclerk{$tenantId}@example.isp",
            "BillingClerk Tenant {$tenantId}",
            RbacService::ROLE_BILLING_CLERK,
            $tenantId,
            $token
        );
    }

    private function billingAuditor(int $tenantId = 1): User
    {
        return $this->createActor(
            "hrm-billingauditor{$tenantId}@example.isp",
            "BillingAuditor Tenant {$tenantId}",
            RbacService::ROLE_BILLING_AUDITOR,
            $tenantId,
            $this->billingAuditorToken
        );
    }

    private function nocEngineer(int $tenantId = 1): User
    {
        return $this->createActor(
            "hrm-nocengineer{$tenantId}@example.isp",
            "NocEngineer Tenant {$tenantId}",
            RbacService::ROLE_NOC_ENGINEER,
            $tenantId,
            $this->nocEngineerToken
        );
    }

    private function resellerAgent(int $tenantId = 1): User
    {
        return $this->createActor(
            "hrm-reseller{$tenantId}@example.isp",
            "ResellerAgent Tenant {$tenantId}",
            RbacService::ROLE_RESELLER_AGENT,
            $tenantId,
            $this->resellerAgentToken
        );
    }

    private function createEmployee(User $user, string $code, int $tenantId = 1): Employee
    {
        return Employee::withoutGlobalScopes()->create([
            'employee_id' => $code,
            'tenant_id' => $tenantId,
            'user_id' => $user->id,
            'department_id' => null,
            'designation_id' => null,
            'date_of_joining' => now()->toDateString(),
            'phone' => '+8801700000001',
            'emergency_contact' => '+8801700000002 - Name',
            'address' => 'Dhaka, Bangladesh',
            'status' => 'active',
        ]);
    }

    // ── EmployeeResource Tests ─────────────────────────────────────────

    public function test_superadmin_can_view_employee_resource(): void
    {
        $this->superAdmin();

        $this->withHeader('Authorization', 'Bearer '.$this->superAdminToken)
            ->getJson('/api/v1/employees')
            ->assertStatus(200);
    }

    public function test_billing_clerk_can_view_employee_without_salary_fields(): void
    {
        $user = $this->billingClerk();
        $code = 'EMP-'.Str::upper(Str::random(6));
        $this->createEmployee($user, $code, 1);

        $response = $this->withHeader('Authorization', 'Bearer '.$this->billingClerkToken)
            ->getJson('/api/v1/employees?tenant_id=1');

        $response->assertStatus(200);
        $rows = $response->json('data') ?? [];

        $this->assertGreaterThan(0, count($rows));

        $first = $rows[0] ?? [];
        $this->assertArrayHasKey('employee_id', $first);
        $this->assertArrayHasKey('phone', $first);
        $this->assertArrayHasKey('status', $first);
        $this->assertArrayHasKey('user', $first);
        $this->assertArrayHasKey('name', $first['user'] ?? []);
        // Salary fields must NOT leak on Employee resource
        $this->assertArrayNotHasKey('salary', $first);
        $this->assertArrayNotHasKey('basic_salary', $first);
    }

    public function test_noc_engineer_cannot_view_employee_salary_fields(): void
    {
        $user = $this->nocEngineer();
        $code = 'EMP-'.Str::upper(Str::random(6));
        $this->createEmployee($user, $code, 1);

        $response = $this->withHeader('Authorization', 'Bearer '.$this->nocEngineerToken)
            ->getJson('/api/v1/employees?tenant_id=1');

        $response->assertStatus(200);
        $rows = $response->json('data') ?? [];

        $this->assertGreaterThan(0, count($rows));

        $first = $rows[0] ?? [];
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
        $this->superAdmin();

        $this->withHeader('Authorization', 'Bearer '.$this->superAdminToken)
            ->getJson('/api/v1/designations')
            ->assertStatus(200);
    }

    public function test_designation_rbac_restrictions(): void
    {
        $this->superAdmin();
        $this->billingClerk();
        $this->nocEngineer();

        Designation::withoutGlobalScopes()->create([
            'tenant_id' => 1,
            'name' => 'Senior Network Engineer '.Str::random(5),
            'code' => 'SNE-'.Str::upper(Str::random(5)),
            'level' => 5,
        ]);

        // SuperAdmin can view
        $this->withHeader('Authorization', 'Bearer '.$this->superAdminToken)
            ->getJson('/api/v1/designations')
            ->assertStatus(200);

        // BillingClerk can view
        $this->withHeader('Authorization', 'Bearer '.$this->billingClerkToken)
            ->getJson('/api/v1/designations')
            ->assertStatus(200);

        // NocEngineer is blocked from HR designations per RbacService
        $this->withHeader('Authorization', 'Bearer '.$this->nocEngineerToken)
            ->getJson('/api/v1/designations')
            ->assertStatus(403);
    }

    // ── EmployeeDepartmentResource Tests ────────────────────────────────

    public function test_superadmin_can_view_employee_department_resource(): void
    {
        $this->superAdmin();

        $this->withHeader('Authorization', 'Bearer '.$this->superAdminToken)
            ->getJson('/api/v1/employee-departments')
            ->assertStatus(200);
    }

    public function test_employee_department_rbac(): void
    {
        $this->superAdmin();
        $this->billingClerk();
        $this->nocEngineer();

        EmployeeDepartment::withoutGlobalScopes()->create([
            'tenant_id' => 1,
            'name' => 'Network Operations '.Str::random(5),
            'code' => 'NETOPS-'.Str::upper(Str::random(4)),
            'description' => 'Network operations department',
        ]);

        // SuperAdmin and BillingClerk can view departments
        $this->withHeader('Authorization', 'Bearer '.$this->superAdminToken)
            ->getJson('/api/v1/employee-departments')
            ->assertStatus(200);

        $this->withHeader('Authorization', 'Bearer '.$this->billingClerkToken)
            ->getJson('/api/v1/employee-departments')
            ->assertStatus(200);

        // NocEngineer is blocked from HR departments per RbacService
        $this->withHeader('Authorization', 'Bearer '.$this->nocEngineerToken)
            ->getJson('/api/v1/employee-departments')
            ->assertStatus(403);
    }

    // ── AttendanceResource Tests ────────────────────────────────────────

    public function test_superadmin_can_view_attendance_resource(): void
    {
        $this->superAdmin();

        $this->withHeader('Authorization', 'Bearer '.$this->superAdminToken)
            ->getJson('/api/v1/attendances')
            ->assertStatus(200);
    }

    public function test_attendance_rbac(): void
    {
        $sa = $this->superAdmin();
        $this->billingClerk();
        $this->nocEngineer();

        $employee = $this->createEmployee($sa, 'EMP-ATT-'.Str::upper(Str::random(5)), 1);

        Attendance::withoutGlobalScopes()->create([
            'employee_id' => $employee->id,
            'tenant_id' => 1,
            'date' => now()->toDateString(),
            'check_in' => now()->subHour()->format('H:i:s'),
            'check_out' => now()->format('H:i:s'),
            'status' => 'present',
        ]);

        // SuperAdmin, BillingClerk, and NocEngineer can all view attendance
        $this->withHeader('Authorization', 'Bearer '.$this->superAdminToken)
            ->getJson('/api/v1/attendances?tenant_id=1')
            ->assertStatus(200);

        $this->withHeader('Authorization', 'Bearer '.$this->billingClerkToken)
            ->getJson('/api/v1/attendances?tenant_id=1')
            ->assertStatus(200);

        $this->withHeader('Authorization', 'Bearer '.$this->nocEngineerToken)
            ->getJson('/api/v1/attendances?tenant_id=1')
            ->assertStatus(200);
    }

    // ── LeaveResource Tests ────────────────────────────────────────────

    public function test_superadmin_can_view_leave_resource(): void
    {
        $this->superAdmin();

        $this->withHeader('Authorization', 'Bearer '.$this->superAdminToken)
            ->getJson('/api/v1/leaves')
            ->assertStatus(200);
    }

    public function test_leave_rbac(): void
    {
        $sa = $this->superAdmin();
        $this->billingClerk();
        $this->nocEngineer();

        $employee = $this->createEmployee($sa, 'EMP-LVE-'.Str::upper(Str::random(5)), 1);

        Leave::withoutGlobalScopes()->create([
            'employee_id' => $employee->id,
            'tenant_id' => 1,
            'leave_type' => 'casual',
            'start_date' => now()->addDays(5)->toDateString(),
            'end_date' => now()->addDays(10)->toDateString(),
            'days_requested' => 6,
            'status' => 'pending',
        ]);

        // All relevant roles can view leaves
        $this->withHeader('Authorization', 'Bearer '.$this->superAdminToken)
            ->getJson('/api/v1/leaves?tenant_id=1')
            ->assertStatus(200);

        $this->withHeader('Authorization', 'Bearer '.$this->billingClerkToken)
            ->getJson('/api/v1/leaves?tenant_id=1')
            ->assertStatus(200);

        $this->withHeader('Authorization', 'Bearer '.$this->nocEngineerToken)
            ->getJson('/api/v1/leaves?tenant_id=1')
            ->assertStatus(200);
    }

    // ── SalaryStructureResource Tests (CONFIDENTIALITY) ─────────────────

    public function test_superadmin_can_view_salary_structure(): void
    {
        $this->superAdmin();

        $this->withHeader('Authorization', 'Bearer '.$this->superAdminToken)
            ->getJson('/api/v1/salary-structures')
            ->assertStatus(200);
    }

    public function test_billing_clerk_can_view_salary_structure(): void
    {
        $this->billingClerk();

        $this->withHeader('Authorization', 'Bearer '.$this->billingClerkToken)
            ->getJson('/api/v1/salary-structures?tenant_id=1')
            ->assertStatus(200);
    }

    public function test_noc_engineer_cannot_view_salary_structure(): void
    {
        $this->nocEngineer();

        $designation = Designation::withoutGlobalScopes()->create([
            'tenant_id' => 1,
            'name' => 'Salary Test Desig '.Str::random(5),
            'code' => 'STD-'.Str::upper(Str::random(5)),
            'level' => 2,
        ]);

        SalaryStructure::withoutGlobalScopes()->create([
            'designation_id' => $designation->designation_id,
            'basic_salary' => 50000.00,
            'grade_pay' => 10000.00,
            'allowances' => 5000.00,
            'deductions' => 2000.00,
            'tax_slab' => 'slab_2',
            'effective_from' => now()->toDateString(),
            'is_active' => true,
            'tenant_id' => 1,
        ]);

        // NocEngineer must NEVER see salary structures
        $response = $this->withHeader('Authorization', 'Bearer '.$this->nocEngineerToken)
            ->getJson('/api/v1/salary-structures?tenant_id=1');

        $this->assertContains($response->status(), [403, 404]);
    }

    public function test_reseller_agent_cannot_view_salary_structure(): void
    {
        $this->resellerAgent();

        $response = $this->withHeader('Authorization', 'Bearer '.$this->resellerAgentToken)
            ->getJson('/api/v1/salary-structures?tenant_id=1');

        // ResellerAgent must NEVER see salary structures
        $this->assertContains($response->status(), [403, 404]);
    }

    // ── PayrollResource Tests (CONFIDENTIALITY) ────────────────────────

    public function test_superadmin_can_view_payroll_resource(): void
    {
        $this->superAdmin();

        $this->withHeader('Authorization', 'Bearer '.$this->superAdminToken)
            ->getJson('/api/v1/payrolls')
            ->assertStatus(200);
    }

    public function test_billing_clerk_can_view_payroll_resource(): void
    {
        $this->billingClerk();

        $this->withHeader('Authorization', 'Bearer '.$this->billingClerkToken)
            ->getJson('/api/v1/payrolls?tenant_id=1')
            ->assertStatus(200);
    }

    public function test_noc_engineer_cannot_view_payroll_resource(): void
    {
        $this->nocEngineer();

        $response = $this->withHeader('Authorization', 'Bearer '.$this->nocEngineerToken)
            ->getJson('/api/v1/payrolls?tenant_id=1');

        $this->assertContains($response->status(), [403, 404]);
    }

    public function test_reseller_agent_cannot_view_payroll_resource(): void
    {
        $this->resellerAgent();

        $response = $this->withHeader('Authorization', 'Bearer '.$this->resellerAgentToken)
            ->getJson('/api/v1/payrolls?tenant_id=1');

        $this->assertContains($response->status(), [403, 404]);
    }

    // ── Negative RBAC: Cross-tenant isolation ───────────────────────────

    public function test_cross_tenant_salary_structure_access_blocked(): void
    {
        $this->billingClerk($this->tenant2Id);

        $designation = Designation::withoutGlobalScopes()->create([
            'tenant_id' => 1,
            'name' => 'CrossTenant Desig '.Str::random(5),
            'code' => 'CTD-'.Str::upper(Str::random(5)),
            'level' => 3,
        ]);

        $salary = SalaryStructure::withoutGlobalScopes()->create([
            'designation_id' => $designation->designation_id,
            'basic_salary' => 75432.10,
            'grade_pay' => 0.00,
            'allowances' => 0.00,
            'deductions' => 0.00,
            'is_active' => true,
            'tenant_id' => 1,
        ]);

        // Billing clerk from tenant 2 must NOT see tenant 1's salary structure
        $response = $this->withHeader('Authorization', 'Bearer '.$this->billingClerkTenant2Token)
            ->getJson('/api/v1/salary-structures');

        $response->assertStatus(200);
        $rows = $response->json('data') ?? [];
        $this->assertNotContains($salary->id, array_column($rows, 'id'));

        // Explicit cross-tenant impersonation header must be rejected with 403
        $this->withHeader('Authorization', 'Bearer '.$this->billingClerkTenant2Token)
            ->withHeader('X-Tenant-ID', '1')
            ->getJson('/api/v1/salary-structures')
            ->assertStatus(403);
    }

    public function test_cross_tenant_payroll_access_blocked(): void
    {
        $sa = $this->superAdmin();
        $this->billingClerk($this->tenant2Id);

        $employee = $this->createEmployee($sa, 'EMP-PAY-'.Str::upper(Str::random(5)), 1);

        $payroll = Payroll::withoutGlobalScopes()->create([
            'employee_id' => $employee->id,
            'salary_structure_id' => null,
            'tenant_id' => 1,
            'period_start' => now()->startOfMonth()->toDateString(),
            'period_end' => now()->endOfMonth()->toDateString(),
            'gross_salary' => 100000.00,
            'net_salary' => 85000.00,
            'tax_amount' => 15000.00,
            'status' => 'paid',
        ]);

        // Billing clerk from tenant 2 must NOT see tenant 1's payroll data
        $response = $this->withHeader('Authorization', 'Bearer '.$this->billingClerkTenant2Token)
            ->getJson('/api/v1/payrolls');

        $response->assertStatus(200);
        $rows = $response->json('data') ?? [];
        $this->assertNotContains($payroll->id, array_column($rows, 'id'));

        // Explicit cross-tenant impersonation header must be rejected with 403
        $this->withHeader('Authorization', 'Bearer '.$this->billingClerkTenant2Token)
            ->withHeader('X-Tenant-ID', '1')
            ->getJson('/api/v1/payrolls')
            ->assertStatus(403);
    }
}
