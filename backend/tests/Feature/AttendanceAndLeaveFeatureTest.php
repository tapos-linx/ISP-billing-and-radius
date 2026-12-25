<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\Employee;
use App\Models\Leave;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Rbac\RbacService;
use App\Services\Tenant\TenantContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Support\AuthenticatesApiUsers;
use Tests\TestCase;

class AttendanceAndLeaveFeatureTest extends TestCase
{
    use AuthenticatesApiUsers;
    use DatabaseTransactions;

    private int $employeeTenant1_EMP001;

    private int $employeeTenant2_EMP001;

    protected function setUp(): void
    {
        parent::setUp();
        app(TenantContext::class)->reset();

        // Create tenant records for multi-tenant isolation
        Tenant::firstOrCreate(['id' => 1], ['name' => 'Tenant 1', 'slug' => 'tenant-1', 'type' => 'carrier', 'status' => 'active']);
        Tenant::firstOrCreate(['id' => 2], ['name' => 'Tenant 2', 'slug' => 'tenant-2', 'type' => 'reseller', 'status' => 'active']);

        // Create employees for two tenants and store their integer IDs
        $this->employeeTenant1_EMP001 = $this->createEmployeeForTenant(1, 'EMP_001_Tenant1');
        $this->employeeTenant2_EMP001 = $this->createEmployeeForTenant(2, 'EMP_001_Tenant2');

        $this->createEmployeeForTenant(1, 'EMP_002_Tenant1');
        $this->createEmployeeForTenant(2, 'EMP_002_Tenant2');
    }

    protected function tearDown(): void
    {
        app(TenantContext::class)->reset();
        parent::tearDown();
    }

    /**
     * Create an employee associated with a specific tenant.
     */
    private function createEmployeeForTenant(int $tenantId, string $employeeId): int
    {
        // Create a user for the employee (required for hasMany relationship)
        $user = User::updateOrCreate(
            ['email' => 'test_'.$employeeId.'@example.test'],
            [
                'name' => 'Test User '.$employeeId,
                'password' => bcrypt('TestPass2026!'),
                'role' => 'Employee',
                'status' => 'active',
                'tenant_id' => $tenantId,
            ]
        );

        // Create the employee record
        $employee = Employee::withoutGlobalScopes()->updateOrCreate(
            ['employee_id' => $employeeId],
            [
                'tenant_id' => $tenantId,
                'user_id' => $user->id,
                'status' => 'active',
                'date_of_joining' => '2026-01-01',
            ]
        );

        return $employee->id;
    }

    /** @test */
    public function unauthenticated_user_cannot_access_attendance_index(): void
    {
        $this->getJson('/api/v1/attendances')
            ->assertStatus(401);
    }

    /** @test */
    public function user_without_permission_cannot_create_attendance(): void
    {
        $headers = $this->apiAuthHeaders(RbacService::ROLE_BILLING_AUDITOR, 1);

        $this->postJson('/api/v1/attendances', [
            'employee_id' => $this->employeeTenant1_EMP001,
            'date' => '2026-01-01',
            'status' => 'present',
        ], $headers)
            ->assertStatus(403);
    }

    /** @test */
    public function user_with_permission_can_create_attendance(): void
    {
        $headers = $this->apiAuthHeaders(RbacService::ROLE_TENANT_ADMIN, 1);

        $response = $this->postJson('/api/v1/attendances', [
            'employee_id' => $this->employeeTenant1_EMP001,
            'date' => '2026-01-01',
            'status' => 'present',
        ], $headers);

        $response->assertStatus(201)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('attendance.employee_id', $this->employeeTenant1_EMP001)
            ->assertJsonPath('attendance.status', 'present');

        $this->assertStringStartsWith('2026-01-01', (string) $response->json('attendance.date'));
    }

    /** @test */
    public function attendance_record_is_persisted_and_visible_only_to_its_tenant(): void
    {
        $headers = $this->apiAuthHeaders(RbacService::ROLE_TENANT_ADMIN, 1);

        // Create attendance for tenant 1 employee
        $response = $this->postJson('/api/v1/attendances', [
            'employee_id' => $this->employeeTenant1_EMP001,
            'date' => '2026-01-01',
            'status' => 'present',
        ], $headers);

        $response->assertStatus(201);
        $attendanceId = $response->json('attendance.id');

        // Tenant 2 user tries to access attendance of tenant 1
        $tenant2Headers = $this->apiAuthHeaders(RbacService::ROLE_TENANT_ADMIN, 2);
        $this->getJson('/api/v1/attendances/'.$attendanceId, $tenant2Headers)
            ->assertStatus(404); // Forbidden due to policy

        // Tenant 1 user can access
        $this->getJson('/api/v1/attendances/'.$attendanceId, $headers)
            ->assertStatus(200);
    }

    /** @test */
    public function attendance_status_can_be_updated(): void
    {
        $headers = $this->apiAuthHeaders(RbacService::ROLE_TENANT_ADMIN, 1);

        // Create attendance
        $response = $this->postJson('/api/v1/attendances', [
            'employee_id' => $this->employeeTenant1_EMP001,
            'date' => '2026-01-01',
            'status' => 'present',
        ], $headers);

        $attendanceId = $response->json('attendance.id');

        // Update status to absent
        $response = $this->putJson('/api/v1/attendances/'.$attendanceId, [
            'status' => 'absent',
        ], $headers);

        $response->assertStatus(200)
            ->assertJsonPath('attendance.status', 'absent');
    }

    /** @test */
    public function leave_request_is_created_and_approved_rejected_lifecycle(): void
    {
        $headers = $this->apiAuthHeaders(RbacService::ROLE_TENANT_ADMIN, 1);

        // Create leave request
        $response = $this->postJson('/api/v1/leaves', [
            'employee_id' => $this->employeeTenant1_EMP001,
            'leave_type' => 'sick',
            'start_date' => '2026-02-01',
            'end_date' => '2026-02-05',
            'days_requested' => 5,
            'status' => 'pending',
            'reason' => 'Medical leave',
        ], $headers);

        $response->assertStatus(201)
            ->assertJsonPath('leave.status', 'pending')
            ->assertJsonPath('leave.leave_type', 'sick');

        $leaveId = $response->json('leave.id');

        // Approve the leave request
        $approveResponse = $this->putJson('/api/v1/leaves/'.$leaveId, ['status' => 'approved'], $headers);
        $approveResponse->assertStatus(200)
            ->assertJsonPath('leave.status', 'approved');

        // Verify status change
        $this->getJson('/api/v1/leaves/'.$leaveId, $headers)
            ->assertStatus(200)
            ->assertJsonPath('leave.status', 'approved');
    }

    /** @test */
    public function leave_request_cannot_be_accessed_by_other_tenant(): void
    {
        $headers = $this->apiAuthHeaders(RbacService::ROLE_TENANT_ADMIN, 1);
        $tenant2Headers = $this->apiAuthHeaders(RbacService::ROLE_TENANT_ADMIN, 2);

        // Create leave request for tenant 1 employee
        $response = $this->postJson('/api/v1/leaves', [
            'employee_id' => $this->employeeTenant1_EMP001,
            'leave_type' => 'vacation',
            'start_date' => '2026-03-01',
            'end_date' => '2026-03-10',
            'days_requested' => 10,
            'status' => 'pending',
        ], $headers);

        $response->assertStatus(201);
        $leaveId = $response->json('leave.id');

        // Tenant 2 user tries to view the leave request
        $this->getJson('/api/v1/leaves/'.$leaveId, $tenant2Headers)
            ->assertStatus(404);
    }

    /** @test */
    public function attendance_and_leave_tenant_isolation_prevents_cross_tenant_mutation(): void
    {
        $headersTenant1 = $this->apiAuthHeaders(RbacService::ROLE_TENANT_ADMIN, 1);
        $headersTenant2 = $this->apiAuthHeaders(RbacService::ROLE_TENANT_ADMIN, 2);

        // Tenant 1 creates attendance
        $attendanceResponse = $this->postJson('/api/v1/attendances', [
            'employee_id' => $this->employeeTenant1_EMP001,
            'date' => '2026-04-01',
            'status' => 'present',
        ], $headersTenant1);

        $attendanceId = $attendanceResponse->json('attendance.id');

        // Tenant 2 tries to update attendance (should be forbidden)
        $this->putJson('/api/v1/attendances/'.$attendanceId, [
            'status' => 'absent',
        ], $headersTenant2)
            ->assertStatus(404);

        // Tenant 1 can update its own attendance
        $this->putJson('/api/v1/attendances/'.$attendanceId, [
            'status' => 'absent',
        ], $headersTenant1)
            ->assertStatus(200);
    }

    /** @test */
    public function user_cannot_create_leave_for_another_tenant_employee(): void
    {
        $headers = $this->apiAuthHeaders(RbacService::ROLE_TENANT_ADMIN, 1);

        // Try to create leave record for employee belonging to tenant 2.
        // Under fail-closed RLS, exists:employees,id cannot see Tenant 2's row
        // and rejects with 422 (strictly stronger than 403; no existence oracle).
        $response = $this->postJson('/api/v1/leaves', [
            'employee_id' => $this->employeeTenant2_EMP001,
            'leave_type' => 'sick',
            'start_date' => '2026-04-01',
            'end_date' => '2026-04-03',
            'days_requested' => 3,
            'status' => 'pending',
        ], $headers);

        $this->assertContains($response->status(), [403, 422]);
    }
}
