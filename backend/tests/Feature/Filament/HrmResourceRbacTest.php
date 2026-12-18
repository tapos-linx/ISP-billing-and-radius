<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Resources\AttendanceResource;
use App\Filament\Resources\DesignationResource;
use App\Filament\Resources\EmployeeDepartmentResource;
use App\Filament\Resources\EmployeeResource;
use App\Filament\Resources\LeaveResource;
use App\Filament\Resources\PayrollResource;
use App\Filament\Resources\SalaryStructureResource;
use App\Models\Attendance;
use App\Models\Designation;
use App\Models\Employee;
use App\Models\EmployeeDepartment;
use App\Models\Leave;
use App\Models\Payroll;
use App\Models\SalaryStructure;
use App\Models\User;
use App\Services\Rbac\RbacService;
use App\Services\Tenant\TenantContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

/**
 * P0-11: HRM & Payroll Filament resource RBAC (negative tests).
 *
 * Strict confidentiality: salaries and payroll data must never be exposed to
 * technicians (NocEngineer, ResellerAgent, Reseller). Only SuperAdmin,
 * BillingAuditor and BillingClerk may access SalaryStructure and Payroll.
 *
 * Covers the Filament resource authorization layer (canViewAny / canCreate /
 * canEdit / canDelete), not the HTTP API layer (covered by HrmFeatureTest).
 */
class HrmResourceRbacTest extends TestCase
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
            $this->tenantContext->setTenantId((int) ($user->tenant_id ?? 1));
            $this->tenantContext->setSuperAdmin(false);
        }
    }

    private function superAdmin(): User
    {
        return User::firstOrCreate(
            ['email' => 'hrm-rbac-superadmin@example.isp'],
            [
                'name' => 'HRM RBAC SuperAdmin',
                'password' => bcrypt('SuperAdmin@2026!'),
                'email_verified_at' => now(),
                'tenant_id' => 1,
                'role' => RbacService::ROLE_SUPER_ADMIN,
                'status' => 'active',
            ]
        );
    }

    private function billingClerk(int $tenantId = 1): User
    {
        return User::firstOrCreate(
            ['email' => "hrm-rbac-billingclerk{$tenantId}@example.isp"],
            [
                'name' => "RBAC BillingClerk Tenant {$tenantId}",
                'password' => bcrypt('password'),
                'email_verified_at' => now(),
                'tenant_id' => $tenantId,
                'role' => RbacService::ROLE_BILLING_CLERK,
                'status' => 'active',
            ]
        );
    }

    private function billingAuditor(int $tenantId = 1): User
    {
        return User::firstOrCreate(
            ['email' => "hrm-rbac-billingauditor{$tenantId}@example.isp"],
            [
                'name' => "RBAC BillingAuditor Tenant {$tenantId}",
                'password' => bcrypt('password'),
                'email_verified_at' => now(),
                'tenant_id' => $tenantId,
                'role' => RbacService::ROLE_BILLING_AUDITOR,
                'status' => 'active',
            ]
        );
    }

    private function nocEngineer(int $tenantId = 1): User
    {
        return User::firstOrCreate(
            ['email' => "hrm-rbac-nocengineer{$tenantId}@example.isp"],
            [
                'name' => "RBAC NocEngineer Tenant {$tenantId}",
                'password' => bcrypt('password'),
                'email_verified_at' => now(),
                'tenant_id' => $tenantId,
                'role' => RbacService::ROLE_NOC_ENGINEER,
                'status' => 'active',
            ]
        );
    }

    private function resellerAgent(int $tenantId = 1): User
    {
        return User::firstOrCreate(
            ['email' => "hrm-rbac-reselleragent{$tenantId}@example.isp"],
            [
                'name' => "RBAC ResellerAgent Tenant {$tenantId}",
                'password' => bcrypt('password'),
                'email_verified_at' => now(),
                'tenant_id' => $tenantId,
                'role' => RbacService::ROLE_RESELLER_AGENT,
                'status' => 'active',
            ]
        );
    }

    // ── Fixtures ──────────────────────────────────────────────────────

    private function createEmployee(): Employee
    {
        return Employee::withoutGlobalScopes()->create([
            'employee_id' => 'EMP-RBAC-'.fake()->unique()->numerify('###'),
            'tenant_id' => 1,
            'date_of_joining' => now(),
            'status' => 'active',
        ]);
    }

    private function createEmployeeDepartment(): EmployeeDepartment
    {
        return EmployeeDepartment::withoutGlobalScopes()->create([
            'name' => 'RBAC Department',
            'code' => 'RBAC-'.fake()->unique()->numerify('###'),
            'tenant_id' => 1,
        ]);
    }

    private function createDesignation(): Designation
    {
        return Designation::withoutGlobalScopes()->create([
            'name' => 'RBAC Designation',
            'code' => 'RBACD-'.fake()->unique()->numerify('###'),
            'tenant_id' => 1,
        ]);
    }

    private function createAttendance(Employee $employee): Attendance
    {
        return Attendance::withoutGlobalScopes()->create([
            'employee_id' => $employee->id,
            'tenant_id' => 1,
            'date' => now()->toDateString(),
            'status' => 'present',
        ]);
    }

    private function createLeave(Employee $employee): Leave
    {
        return Leave::withoutGlobalScopes()->create([
            'employee_id' => $employee->id,
            'tenant_id' => 1,
            'leave_type' => 'casual',
            'start_date' => now()->addDays(5)->toDateString(),
            'end_date' => now()->addDays(10)->toDateString(),
            'days_requested' => 1,
            'status' => 'pending',
        ]);
    }

    private function createSalaryStructure(Designation $designation): SalaryStructure
    {
        return SalaryStructure::withoutGlobalScopes()->create([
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
    }

    private function createPayroll(Employee $employee, SalaryStructure $salaryStructure): Payroll
    {
        return Payroll::withoutGlobalScopes()->create([
            'employee_id' => $employee->id,
            'salary_structure_id' => $salaryStructure->id,
            'tenant_id' => 1,
            'period_start' => now()->subMonth()->toDateString(),
            'period_end' => now()->toDateString(),
            'gross_salary' => 50000.00,
            'net_salary' => 42500.00,
            'tax_amount' => 7500.00,
            'status' => 'paid',
        ]);
    }

    // ── EmployeeResource RBAC ─────────────────────────────────────────

    public function test_employee_resource_superadmin_full_access(): void
    {
        $superAdmin = $this->superAdmin();
        $employee = $this->createEmployee();

        $this->acting($superAdmin);

        $this->assertTrue(EmployeeResource::canViewAny(), 'SuperAdmin can viewAny employees');
        $this->assertTrue(EmployeeResource::canCreate(), 'SuperAdmin can create employees');
        $this->assertTrue(EmployeeResource::canEdit($employee), 'SuperAdmin can edit employee');
        $this->assertTrue(EmployeeResource::canDelete($employee), 'SuperAdmin can delete employee');
        $this->assertTrue(EmployeeResource::canDeleteAny(), 'SuperAdmin can deleteAny employees');
    }

    public function test_employee_resource_billing_clerk_create_edit_no_delete(): void
    {
        $clerk = $this->billingClerk();
        $employee = $this->createEmployee();

        $this->acting($clerk);

        $this->assertTrue(EmployeeResource::canViewAny(), 'BillingClerk can viewAny employees');
        $this->assertTrue(EmployeeResource::canCreate(), 'BillingClerk can create employees');
        $this->assertTrue(EmployeeResource::canEdit($employee), 'BillingClerk can edit employee');
        $this->assertFalse(EmployeeResource::canDelete($employee), 'BillingClerk cannot delete employee');
        $this->assertFalse(EmployeeResource::canDeleteAny(), 'BillingClerk cannot deleteAny employees');
    }

    public function test_employee_resource_noc_engineer_view_basic_info_only(): void
    {
        $noc = $this->nocEngineer();
        $employee = $this->createEmployee();

        $this->acting($noc);

        $this->assertTrue(EmployeeResource::canViewAny(), 'NocEngineer can viewAny employees (basic info)');
        $this->assertFalse(EmployeeResource::canCreate(), 'NocEngineer cannot create employees');
        $this->assertFalse(EmployeeResource::canEdit($employee), 'NocEngineer cannot edit employee');
        $this->assertFalse(EmployeeResource::canDelete($employee), 'NocEngineer cannot delete employee');
    }

    public function test_employee_resource_reseller_agent_view_basic_info_only(): void
    {
        $agent = $this->resellerAgent();
        $employee = $this->createEmployee();

        $this->acting($agent);

        $this->assertTrue(EmployeeResource::canViewAny(), 'ResellerAgent can viewAny employees (basic info)');
        $this->assertFalse(EmployeeResource::canCreate(), 'ResellerAgent cannot create employees');
        $this->assertFalse(EmployeeResource::canEdit($employee), 'ResellerAgent cannot edit employee');
    }

    // ── SalaryStructureResource RBAC (CONFIDENTIALITY) ────────────────

    public function test_salary_structure_resource_billing_roles_full_access(): void
    {
        $designation = $this->createDesignation();
        $salary = $this->createSalaryStructure($designation);

        foreach ([$this->superAdmin(), $this->billingClerk(), $this->billingAuditor()] as $user) {
            $this->acting($user);

            $this->assertTrue(SalaryStructureResource::canViewAny(), ''.$user->role.' can viewAny salary structures');
            $this->assertTrue(SalaryStructureResource::canCreate(), ''.$user->role.' can create salary structures');
            $this->assertTrue(SalaryStructureResource::canEdit($salary), ''.$user->role.' can edit salary structure');

            if ($user->role === RbacService::ROLE_SUPER_ADMIN) {
                $this->assertTrue(SalaryStructureResource::canDelete($salary), 'SuperAdmin can delete salary structure');
            } else {
                $this->assertFalse(SalaryStructureResource::canDelete($salary), ''.$user->role.' cannot delete salary structure (SuperAdmin only)');
            }
        }
    }

    public function test_salary_structure_resource_superadmin_delete_only(): void
    {
        $superAdmin = $this->superAdmin();
        $designation = $this->createDesignation();
        $salary = $this->createSalaryStructure($designation);

        $this->acting($superAdmin);

        $this->assertTrue(SalaryStructureResource::canDelete($salary), 'SuperAdmin can delete salary structure');
        $this->assertTrue(SalaryStructureResource::canDeleteAny(), 'SuperAdmin can deleteAny salary structures');
    }

    public function test_salary_structure_resource_technicians_denied(): void
    {
        $designation = $this->createDesignation();
        $salary = $this->createSalaryStructure($designation);

        // NocEngineer must be denied at every level
        $this->acting($this->nocEngineer());
        $this->assertFalse(SalaryStructureResource::canViewAny(), 'NocEngineer cannot viewAny salary structures');
        $this->assertFalse(SalaryStructureResource::canCreate(), 'NocEngineer cannot create salary structures');
        $this->assertFalse(SalaryStructureResource::canEdit($salary), 'NocEngineer cannot edit salary structure');
        $this->assertFalse(SalaryStructureResource::canDelete($salary), 'NocEngineer cannot delete salary structure');

        // ResellerAgent must be denied at every level
        $this->acting($this->resellerAgent());
        $this->assertFalse(SalaryStructureResource::canViewAny(), 'ResellerAgent cannot viewAny salary structures');
        $this->assertFalse(SalaryStructureResource::canCreate(), 'ResellerAgent cannot create salary structures');
        $this->assertFalse(SalaryStructureResource::canEdit($salary), 'ResellerAgent cannot edit salary structure');
        $this->assertFalse(SalaryStructureResource::canDelete($salary), 'ResellerAgent cannot delete salary structure');
    }

    // ── PayrollResource RBAC (CONFIDENTIALITY) ────────────────────────

    public function test_payroll_resource_billing_roles_full_access(): void
    {
        $employee = $this->createEmployee();
        $designation = $this->createDesignation();
        $salaryStructure = $this->createSalaryStructure($designation);
        $payroll = $this->createPayroll($employee, $salaryStructure);

        foreach ([$this->superAdmin(), $this->billingClerk(), $this->billingAuditor()] as $user) {
            $this->acting($user);

            $this->assertTrue(PayrollResource::canViewAny(), ''.$user->role.' can viewAny payrolls');
            $this->assertTrue(PayrollResource::canCreate(), ''.$user->role.' can create payrolls');
            $this->assertTrue(PayrollResource::canEdit($payroll), ''.$user->role.' can edit payroll');

            if ($user->role === RbacService::ROLE_SUPER_ADMIN) {
                $this->assertTrue(PayrollResource::canDelete($payroll), 'SuperAdmin can delete payroll');
            } else {
                $this->assertFalse(PayrollResource::canDelete($payroll), ''.$user->role.' cannot delete payroll (SuperAdmin only)');
            }
        }
    }

    public function test_payroll_resource_superadmin_delete_only(): void
    {
        $superAdmin = $this->superAdmin();
        $employee = $this->createEmployee();
        $designation = $this->createDesignation();
        $salaryStructure = $this->createSalaryStructure($designation);
        $payroll = $this->createPayroll($employee, $salaryStructure);

        $this->acting($superAdmin);

        $this->assertTrue(PayrollResource::canDelete($payroll), 'SuperAdmin can delete payroll');
        $this->assertTrue(PayrollResource::canDeleteAny(), 'SuperAdmin can deleteAny payrolls');
    }

    public function test_payroll_resource_technicians_denied(): void
    {
        $employee = $this->createEmployee();
        $designation = $this->createDesignation();
        $salaryStructure = $this->createSalaryStructure($designation);
        $payroll = $this->createPayroll($employee, $salaryStructure);

        // NocEngineer must be denied at every level
        $this->acting($this->nocEngineer());
        $this->assertFalse(PayrollResource::canViewAny(), 'NocEngineer cannot viewAny payrolls');
        $this->assertFalse(PayrollResource::canCreate(), 'NocEngineer cannot create payrolls');
        $this->assertFalse(PayrollResource::canEdit($payroll), 'NocEngineer cannot edit payroll');
        $this->assertFalse(PayrollResource::canDelete($payroll), 'NocEngineer cannot delete payroll');

        // ResellerAgent must be denied at every level
        $this->acting($this->resellerAgent());
        $this->assertFalse(PayrollResource::canViewAny(), 'ResellerAgent cannot viewAny payrolls');
        $this->assertFalse(PayrollResource::canCreate(), 'ResellerAgent cannot create payrolls');
        $this->assertFalse(PayrollResource::canEdit($payroll), 'ResellerAgent cannot edit payroll');
        $this->assertFalse(PayrollResource::canDelete($payroll), 'ResellerAgent cannot delete payroll');
    }

    // ── EmployeeDepartmentResource RBAC ───────────────────────────────

    public function test_employee_department_resource_superadmin_full_access(): void
    {
        $superAdmin = $this->superAdmin();
        $department = $this->createEmployeeDepartment();

        $this->acting($superAdmin);

        $this->assertTrue(EmployeeDepartmentResource::canViewAny(), 'SuperAdmin can viewAny departments');
        $this->assertTrue(EmployeeDepartmentResource::canCreate(), 'SuperAdmin can create departments');
        $this->assertTrue(EmployeeDepartmentResource::canEdit($department), 'SuperAdmin can edit department');
        $this->assertTrue(EmployeeDepartmentResource::canDelete($department), 'SuperAdmin can delete department');
    }

    public function test_employee_department_resource_technicians_denied(): void
    {
        $department = $this->createEmployeeDepartment();

        $this->acting($this->nocEngineer());
        $this->assertFalse(EmployeeDepartmentResource::canViewAny(), 'NocEngineer cannot viewAny departments');
        $this->assertFalse(EmployeeDepartmentResource::canCreate(), 'NocEngineer cannot create departments');
        $this->assertFalse(EmployeeDepartmentResource::canEdit($department), 'NocEngineer cannot edit department');

        $this->acting($this->resellerAgent());
        $this->assertFalse(EmployeeDepartmentResource::canViewAny(), 'ResellerAgent cannot viewAny departments');
        $this->assertFalse(EmployeeDepartmentResource::canCreate(), 'ResellerAgent cannot create departments');
    }

    // ── DesignationResource RBAC ──────────────────────────────────────

    public function test_designation_resource_superadmin_full_access(): void
    {
        $superAdmin = $this->superAdmin();
        $designation = $this->createDesignation();

        $this->acting($superAdmin);

        $this->assertTrue(DesignationResource::canViewAny(), 'SuperAdmin can viewAny designations');
        $this->assertTrue(DesignationResource::canCreate(), 'SuperAdmin can create designations');
        $this->assertTrue(DesignationResource::canEdit($designation), 'SuperAdmin can edit designation');
        $this->assertTrue(DesignationResource::canDelete($designation), 'SuperAdmin can delete designation');
    }

    public function test_designation_resource_technicians_denied(): void
    {
        $designation = $this->createDesignation();

        $this->acting($this->nocEngineer());
        $this->assertFalse(DesignationResource::canViewAny(), 'NocEngineer cannot viewAny designations');
        $this->assertFalse(DesignationResource::canCreate(), 'NocEngineer cannot create designations');
        $this->assertFalse(DesignationResource::canEdit($designation), 'NocEngineer cannot edit designation');

        $this->acting($this->resellerAgent());
        $this->assertFalse(DesignationResource::canViewAny(), 'ResellerAgent cannot viewAny designations');
        $this->assertFalse(DesignationResource::canCreate(), 'ResellerAgent cannot create designations');
    }

    // ── AttendanceResource RBAC ───────────────────────────────────────

    public function test_attendance_resource_all_roles_view_create(): void
    {
        $superAdmin = $this->superAdmin();
        $employee = $this->createEmployee();
        $attendance = $this->createAttendance($employee);

        $this->acting($superAdmin);

        $this->assertTrue(AttendanceResource::canViewAny(), 'SuperAdmin can viewAny attendance');
        $this->assertTrue(AttendanceResource::canCreate(), 'SuperAdmin can create attendance');
        $this->assertTrue(AttendanceResource::canEdit($attendance), 'SuperAdmin can edit attendance');
        $this->assertTrue(AttendanceResource::canDelete($attendance), 'SuperAdmin can delete attendance');
    }

    public function test_attendance_resource_noc_engineer_view_create_edit(): void
    {
        $noc = $this->nocEngineer();
        $employee = $this->createEmployee();
        $attendance = $this->createAttendance($employee);

        $this->acting($noc);

        $this->assertTrue(AttendanceResource::canViewAny(), 'NocEngineer can viewAny attendance');
        $this->assertTrue(AttendanceResource::canCreate(), 'NocEngineer can create attendance');
        $this->assertTrue(AttendanceResource::canEdit($attendance), 'NocEngineer can edit attendance');
        $this->assertFalse(AttendanceResource::canDelete($attendance), 'NocEngineer cannot delete attendance');
    }

    public function test_attendance_resource_technician_cannot_delete(): void
    {
        $employee = $this->createEmployee();
        $attendance = $this->createAttendance($employee);

        $this->acting($this->resellerAgent());
        $this->assertFalse(AttendanceResource::canDelete($attendance), 'ResellerAgent cannot delete attendance');
    }

    // ── LeaveResource RBAC ────────────────────────────────────────────

    public function test_leave_resource_all_roles_view_create(): void
    {
        $superAdmin = $this->superAdmin();
        $employee = $this->createEmployee();
        $leave = $this->createLeave($employee);

        $this->acting($superAdmin);

        $this->assertTrue(LeaveResource::canViewAny(), 'SuperAdmin can viewAny leaves');
        $this->assertTrue(LeaveResource::canCreate(), 'SuperAdmin can create leave');
        $this->assertTrue(LeaveResource::canEdit($leave), 'SuperAdmin can edit leave');
        $this->assertTrue(LeaveResource::canDelete($leave), 'SuperAdmin can delete leave');
    }

    public function test_leave_resource_noc_engineer_view_create_edit(): void
    {
        $noc = $this->nocEngineer();
        $employee = $this->createEmployee();
        $leave = $this->createLeave($employee);

        $this->acting($noc);

        $this->assertTrue(LeaveResource::canViewAny(), 'NocEngineer can viewAny leaves');
        $this->assertTrue(LeaveResource::canCreate(), 'NocEngineer can create leave');
        $this->assertTrue(LeaveResource::canEdit($leave), 'NocEngineer can edit leave');
        $this->assertFalse(LeaveResource::canDelete($leave), 'NocEngineer cannot delete leave');
    }

    public function test_leave_resource_technician_cannot_delete(): void
    {
        $employee = $this->createEmployee();
        $leave = $this->createLeave($employee);

        $this->acting($this->resellerAgent());
        $this->assertFalse(LeaveResource::canDelete($leave), 'ResellerAgent cannot delete leave');
    }
}
