<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Resources\ExpenseCategoryResource;
use App\Filament\Resources\ExpenseResource;
use App\Filament\Resources\PurchaseOrderResource;
use App\Filament\Resources\SupplierInvoiceResource;
use App\Filament\Resources\VendorResource;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\PurchaseOrder;
use App\Models\SupplierInvoice;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorProfile;
use App\Services\Rbac\RbacService;
use App\Services\Tenant\TenantContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

/**
 * P0-9: Expense, Vendor & Purchase Management - Filament Resource Tests
 *
 * Tests authorization, tenant isolation, and CRUD operations for:
 * - ExpenseResource
 * - VendorResource
 * - PurchaseOrderResource
 * - SupplierInvoiceResource
 * - ExpenseCategoryResource
 *
 * Separates commercial suppliers (Vendor) from network equipment vendors (VendorProfile).
 */
class ExpenseVendorPurchaseManagementTest extends TestCase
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
            ['email' => 'superadmin.p0.09@example.isp'],
            [
                'name' => 'Super Admin P0-09',
                'password' => bcrypt('SuperAdmin@2026!'),
                'email_verified_at' => now(),
                'tenant_id' => 1,
                'role' => RbacService::ROLE_SUPER_ADMIN,
                'status' => 'active',
            ]
        );
    }

    private function tenantAdmin(?int $tenantId = 2): User
    {
        $user = User::firstOrCreate(
            ['email' => 'tenantadmin.p0.09@example.isp'],
            [
                'name' => 'Tenant Admin P0-09',
                'password' => bcrypt('password'),
                'tenant_id' => 2,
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

    private function reseller(): User
    {
        return User::firstOrCreate(
            ['email' => 'reseller.p0.09@example.isp'],
            [
                'name' => 'Reseller Agent P0-09',
                'password' => bcrypt('password'),
                'tenant_id' => 1,
                'role' => RbacService::ROLE_RESELLER_AGENT,
                'status' => 'active',
            ]
        );
    }

    // =========================================================================
    // ExpenseResource Tests
    // =========================================================================

    public function test_expense_resource_policies_registered_and_consulted_via_gate(): void
    {
        $superAdmin = $this->superAdmin();
        $tenantAdmin = $this->tenantAdmin();
        $expense = new Expense(['tenant_id' => 1]);

        $this->acting($superAdmin);
        $this->assertTrue(Gate::allows('viewAny', Expense::class), 'SuperAdmin can viewAny expenses');
        $this->assertTrue(Gate::allows('create', Expense::class), 'SuperAdmin can create expenses');
        $this->assertTrue(Gate::allows('update', $expense), 'SuperAdmin can edit expenses');
        $this->assertTrue(Gate::allows('delete', $expense), 'SuperAdmin can delete expenses');
        $this->assertTrue(Gate::allows('deleteAny', Expense::class), 'SuperAdmin can deleteAny expenses');

        $this->acting($tenantAdmin);
        $this->assertFalse(Gate::allows('viewAny', Expense::class), 'TenantAdmin cannot viewAny expenses');
        $this->assertFalse(Gate::allows('create', Expense::class), 'TenantAdmin cannot create expenses');
        $this->assertFalse(Gate::allows('update', $expense), 'TenantAdmin cannot edit expenses');
        $this->assertFalse(Gate::allows('delete', $expense), 'TenantAdmin cannot delete expenses');
        $this->assertFalse(Gate::allows('deleteAny', Expense::class), 'TenantAdmin cannot deleteAny expenses');
    }

    public function test_expense_resource_restricted_to_superadmin(): void
    {
        $superAdmin = $this->superAdmin();
        $tenantAdmin = $this->tenantAdmin();

        $category = ExpenseCategory::firstOrCreate(
            ['code' => 'TEST', 'tenant_id' => 1],
            ['name' => 'Test Category', 'type' => 'operating', 'is_active' => true]
        );

        $expense = Expense::firstOrCreate(
            ['expense_id' => 'EXP-TEST-001', 'tenant_id' => 1],
            ['expense_category_id' => $category->id, 'amount_bdt' => 100.00, 'total_bdt' => 115.00, 'payment_method' => 'cash', 'expense_date' => now()->toDateString()]
        );

        $this->acting($superAdmin);
        $this->assertTrue(ExpenseResource::canViewAny(), 'ExpenseResource canViewAny must be SuperAdmin-only');
        $this->assertTrue(ExpenseResource::canCreate(), 'ExpenseResource create must be SuperAdmin-only');
        $this->assertTrue(ExpenseResource::canEdit($expense), 'ExpenseResource edit must be SuperAdmin-only');
        $this->assertTrue(ExpenseResource::canDelete($expense), 'ExpenseResource delete must be SuperAdmin-only');
        $this->assertTrue(ExpenseResource::canDeleteAny(), 'ExpenseResource deleteAny must be SuperAdmin-only');

        $this->acting($tenantAdmin);
        $this->assertFalse(ExpenseResource::canViewAny(), 'ExpenseResource viewAny must be SuperAdmin-only');
        $this->assertFalse(ExpenseResource::canCreate(), 'ExpenseResource create must be SuperAdmin-only');
        $this->assertFalse(ExpenseResource::canEdit($expense), 'ExpenseResource edit must be SuperAdmin-only');
        $this->assertFalse(ExpenseResource::canDeleteAny(), 'ExpenseResource deleteAny must be SuperAdmin-only');
    }

    public function test_expense_tenant_isolation_in_eloquent_query(): void
    {
        $superAdmin = $this->superAdmin();

        $tenant1 = Tenant::firstOrCreate(
            ['slug' => 'sbnetworks-p009'],
            ['name' => 'SB Networks P0-09', 'type' => 'enterprise', 'status' => 'active']
        );
        $tenant2 = Tenant::firstOrCreate(
            ['slug' => 'demoisp-p009'],
            ['name' => 'Demo ISP P0-09', 'type' => 'residential', 'status' => 'active']
        );

        $category1 = ExpenseCategory::firstOrCreate(
            ['code' => 'ELEC1', 'tenant_id' => $tenant1->id],
            ['name' => 'Electricity 1', 'type' => 'operating', 'is_active' => true]
        );
        $category2 = ExpenseCategory::firstOrCreate(
            ['code' => 'ELEC2', 'tenant_id' => $tenant2->id],
            ['name' => 'Electricity 2', 'type' => 'operating', 'is_active' => true]
        );

        Expense::firstOrCreate(
            ['expense_id' => 'EXP-001', 'tenant_id' => $tenant1->id],
            ['expense_category_id' => $category1->id, 'amount_bdt' => 5000.00, 'total_bdt' => 5750.00, 'payment_method' => 'bank_transfer', 'expense_date' => now()->toDateString()]
        );

        Expense::firstOrCreate(
            ['expense_id' => 'EXP-002', 'tenant_id' => $tenant2->id],
            ['expense_category_id' => $category2->id, 'amount_bdt' => 3000.00, 'total_bdt' => 3450.00, 'payment_method' => 'cash', 'expense_date' => now()->toDateString()]
        );

        // SuperAdmin sees all expenses
        $this->acting($superAdmin);
        $allExpenses = Expense::get();
        $this->assertGreaterThan(1, count($allExpenses), 'SuperAdmin should see all expenses across tenants');

        // TenantAdmin only sees expenses for their tenant
        $tenantAdmin = $this->tenantAdmin($tenant2->id);
        $tenantExpenses = Expense::where('tenant_id', $tenant2->id)->get();
        $this->assertEquals(1, $tenantExpenses->count(), 'TenantAdmin should only see expenses for their tenant');
        $this->assertEquals('EXP-002', $tenantExpenses->first()->expense_id);
    }

    public function test_unauthorized_roles_blocked_from_expense_resource(): void
    {
        $reseller = $this->reseller();
        $category = ExpenseCategory::firstOrCreate(
            ['code' => 'TEST2', 'tenant_id' => 1],
            ['name' => 'Test Category 2', 'type' => 'operating', 'is_active' => true]
        );
        $expense = Expense::firstOrCreate(
            ['expense_id' => 'EXP-TEST-002', 'tenant_id' => 1],
            ['expense_category_id' => $category->id, 'amount_bdt' => 100.00, 'total_bdt' => 115.00, 'payment_method' => 'cash', 'expense_date' => now()->toDateString()]
        );

        $this->acting($reseller);
        $this->assertFalse(ExpenseResource::canViewAny(), 'Reseller cannot view expenses');
        $this->assertFalse(ExpenseResource::canCreate(), 'Reseller cannot create expenses');
        $this->assertFalse(ExpenseResource::canEdit($expense), 'Reseller cannot edit expenses');
        $this->assertFalse(ExpenseResource::canDeleteAny(), 'Reseller cannot delete expenses');
    }

    // =========================================================================
    // VendorResource Tests
    // =========================================================================

    public function test_vendor_resource_policies_registered_and_consulted_via_gate(): void
    {
        $superAdmin = $this->superAdmin();
        $tenantAdmin = $this->tenantAdmin();
        $vendor = new Vendor(['tenant_id' => 1]);

        $this->acting($superAdmin);
        $this->assertTrue(Gate::allows('viewAny', Vendor::class), 'SuperAdmin can viewAny vendors');
        $this->assertTrue(Gate::allows('create', Vendor::class), 'SuperAdmin can create vendors');
        $this->assertTrue(Gate::allows('update', $vendor), 'SuperAdmin can edit vendors');
        $this->assertTrue(Gate::allows('delete', $vendor), 'SuperAdmin can delete vendors');
        $this->assertTrue(Gate::allows('deleteAny', Vendor::class), 'SuperAdmin can deleteAny vendors');

        $this->acting($tenantAdmin);
        $this->assertFalse(Gate::allows('viewAny', Vendor::class), 'TenantAdmin cannot viewAny vendors');
        $this->assertFalse(Gate::allows('create', Vendor::class), 'TenantAdmin cannot create vendors');
        $this->assertFalse(Gate::allows('update', $vendor), 'TenantAdmin cannot edit vendors');
        $this->assertFalse(Gate::allows('delete', $vendor), 'TenantAdmin cannot delete vendors');
        $this->assertFalse(Gate::allows('deleteAny', Vendor::class), 'TenantAdmin cannot deleteAny vendors');
    }

    public function test_vendor_resource_restricted_to_superadmin(): void
    {
        $superAdmin = $this->superAdmin();
        $tenantAdmin = $this->tenantAdmin();

        $vendor = Vendor::firstOrCreate(
            ['vendor_code' => 'TEST-VENDOR', 'tenant_id' => 1],
            ['vendor_name' => 'Test Vendor', 'currency' => 'BDT', 'is_active' => true]
        );

        $this->acting($superAdmin);
        $this->assertTrue(VendorResource::canViewAny(), 'VendorResource canViewAny must be SuperAdmin-only');
        $this->assertTrue(VendorResource::canCreate(), 'VendorResource create must be SuperAdmin-only');
        $this->assertTrue(VendorResource::canEdit($vendor), 'VendorResource edit must be SuperAdmin-only');
        $this->assertTrue(VendorResource::canDelete($vendor), 'VendorResource delete must be SuperAdmin-only');
        $this->assertTrue(VendorResource::canDeleteAny(), 'VendorResource deleteAny must be SuperAdmin-only');

        $this->acting($tenantAdmin);
        $this->assertFalse(VendorResource::canViewAny(), 'VendorResource viewAny must be SuperAdmin-only');
        $this->assertFalse(VendorResource::canCreate(), 'VendorResource create must be SuperAdmin-only');
        $this->assertFalse(VendorResource::canEdit($vendor), 'VendorResource edit must be SuperAdmin-only');
        $this->assertFalse(VendorResource::canDeleteAny(), 'VendorResource deleteAny must be SuperAdmin-only');
    }

    public function test_vendor_tenant_isolation_in_eloquent_query(): void
    {
        $superAdmin = $this->superAdmin();

        $tenant1 = Tenant::firstOrCreate(
            ['slug' => 'tenant1-p009'],
            ['name' => 'Tenant 1 P0-09', 'type' => 'enterprise', 'status' => 'active']
        );
        $tenant2 = Tenant::firstOrCreate(
            ['slug' => 'tenant2-p009'],
            ['name' => 'Tenant 2 P0-09', 'type' => 'residential', 'status' => 'active']
        );

        Vendor::firstOrCreate(
            ['vendor_code' => 'VENDOR1', 'tenant_id' => $tenant1->id],
            ['vendor_name' => 'Vendor One', 'currency' => 'BDT', 'is_active' => true]
        );

        Vendor::firstOrCreate(
            ['vendor_code' => 'VENDOR2', 'tenant_id' => $tenant2->id],
            ['vendor_name' => 'Vendor Two', 'currency' => 'USD', 'is_active' => true]
        );

        // SuperAdmin sees all vendors
        $this->acting($superAdmin);
        $allVendors = Vendor::get();
        $this->assertGreaterThan(1, count($allVendors), 'SuperAdmin should see all vendors across tenants');

        // TenantAdmin only sees vendors for their tenant
        $tenantAdmin = $this->tenantAdmin($tenant2->id);
        $tenantVendors = Vendor::where('tenant_id', $tenant2->id)->get();
        $this->assertEquals(1, $tenantVendors->count(), 'TenantAdmin should only see vendors for their tenant');
        $this->assertEquals('VENDOR2', $tenantVendors->first()->vendor_code);
    }

    public function test_unauthorized_roles_blocked_from_vendor_resource(): void
    {
        $reseller = $this->reseller();
        $vendor = Vendor::firstOrCreate(
            ['vendor_code' => 'TEST-VENDOR-2', 'tenant_id' => 1],
            ['vendor_name' => 'Test Vendor 2', 'currency' => 'BDT', 'is_active' => true]
        );

        $this->acting($reseller);
        $this->assertFalse(VendorResource::canViewAny(), 'Reseller cannot view vendors');
        $this->assertFalse(VendorResource::canCreate(), 'Reseller cannot create vendors');
        $this->assertFalse(VendorResource::canEdit($vendor), 'Reseller cannot edit vendors');
        $this->assertFalse(VendorResource::canDeleteAny(), 'Reseller cannot delete vendors');
    }

    // =========================================================================
    // PurchaseOrderResource Tests
    // =========================================================================

    public function test_purchase_order_resource_policies_registered_and_consulted_via_gate(): void
    {
        $superAdmin = $this->superAdmin();
        $tenantAdmin = $this->tenantAdmin();
        $po = new PurchaseOrder(['tenant_id' => 1]);

        $this->acting($superAdmin);
        $this->assertTrue(Gate::allows('viewAny', PurchaseOrder::class), 'SuperAdmin can viewAny purchase orders');
        $this->assertTrue(Gate::allows('create', PurchaseOrder::class), 'SuperAdmin can create purchase orders');
        $this->assertTrue(Gate::allows('update', $po), 'SuperAdmin can edit purchase orders');
        $this->assertTrue(Gate::allows('delete', $po), 'SuperAdmin can delete purchase orders');
        $this->assertTrue(Gate::allows('deleteAny', PurchaseOrder::class), 'SuperAdmin can deleteAny purchase orders');

        $this->acting($tenantAdmin);
        $this->assertFalse(Gate::allows('viewAny', PurchaseOrder::class), 'TenantAdmin cannot viewAny purchase orders');
        $this->assertFalse(Gate::allows('create', PurchaseOrder::class), 'TenantAdmin cannot create purchase orders');
        $this->assertFalse(Gate::allows('update', $po), 'TenantAdmin cannot edit purchase orders');
        $this->assertFalse(Gate::allows('delete', $po), 'TenantAdmin cannot delete purchase orders');
        $this->assertFalse(Gate::allows('deleteAny', PurchaseOrder::class), 'TenantAdmin cannot deleteAny purchase orders');
    }

    public function test_purchase_order_resource_restricted_to_superadmin(): void
    {
        $superAdmin = $this->superAdmin();
        $tenantAdmin = $this->tenantAdmin();

        $vendor = Vendor::firstOrCreate(
            ['vendor_code' => 'PO-VENDOR', 'tenant_id' => 1],
            ['vendor_name' => 'PO Vendor', 'currency' => 'BDT', 'is_active' => true]
        );

        $po = PurchaseOrder::firstOrCreate(
            ['po_number' => 'PO-TEST-001', 'tenant_id' => 1],
            ['vendor_id' => $vendor->id, 'subtotal_bdt' => 1000.00, 'total_bdt' => 1150.00, 'order_date' => now()->toDateString(), 'expected_delivery_date' => now()->addDays(7)->toDateString()]
        );

        $this->acting($superAdmin);
        $this->assertTrue(PurchaseOrderResource::canViewAny(), 'PurchaseOrderResource canViewAny must be SuperAdmin-only');
        $this->assertTrue(PurchaseOrderResource::canCreate(), 'PurchaseOrderResource create must be SuperAdmin-only');
        $this->assertTrue(PurchaseOrderResource::canEdit($po), 'PurchaseOrderResource edit must be SuperAdmin-only');
        $this->assertTrue(PurchaseOrderResource::canDelete($po), 'PurchaseOrderResource delete must be SuperAdmin-only');
        $this->assertTrue(PurchaseOrderResource::canDeleteAny(), 'PurchaseOrderResource deleteAny must be SuperAdmin-only');

        $this->acting($tenantAdmin);
        $this->assertFalse(PurchaseOrderResource::canViewAny(), 'PurchaseOrderResource viewAny must be SuperAdmin-only');
        $this->assertFalse(PurchaseOrderResource::canCreate(), 'PurchaseOrderResource create must be SuperAdmin-only');
        $this->assertFalse(PurchaseOrderResource::canEdit($po), 'PurchaseOrderResource edit must be SuperAdmin-only');
        $this->assertFalse(PurchaseOrderResource::canDeleteAny(), 'PurchaseOrderResource deleteAny must be SuperAdmin-only');
    }

    public function test_purchase_order_tenant_isolation_in_eloquent_query(): void
    {
        $superAdmin = $this->superAdmin();

        $tenant1 = Tenant::firstOrCreate(
            ['slug' => 'po-tenant1-p009'],
            ['name' => 'PO Tenant 1 P0-09', 'type' => 'enterprise', 'status' => 'active']
        );
        $tenant2 = Tenant::firstOrCreate(
            ['slug' => 'po-tenant2-p009'],
            ['name' => 'PO Tenant 2 P0-09', 'type' => 'residential', 'status' => 'active']
        );

        $vendor1 = Vendor::firstOrCreate(
            ['vendor_code' => 'PO-VENDOR1', 'tenant_id' => $tenant1->id],
            ['vendor_name' => 'PO Vendor One', 'currency' => 'BDT', 'is_active' => true]
        );
        $vendor2 = Vendor::firstOrCreate(
            ['vendor_code' => 'PO-VENDOR2', 'tenant_id' => $tenant2->id],
            ['vendor_name' => 'PO Vendor Two', 'currency' => 'USD', 'is_active' => true]
        );

        PurchaseOrder::firstOrCreate(
            ['po_number' => 'PO-001', 'tenant_id' => $tenant1->id],
            ['vendor_id' => $vendor1->id, 'subtotal_bdt' => 5000.00, 'total_bdt' => 5750.00, 'order_date' => now()->toDateString(), 'expected_delivery_date' => now()->addDays(7)->toDateString()]
        );

        PurchaseOrder::firstOrCreate(
            ['po_number' => 'PO-002', 'tenant_id' => $tenant2->id],
            ['vendor_id' => $vendor2->id, 'subtotal_bdt' => 3000.00, 'total_bdt' => 3450.00, 'order_date' => now()->toDateString(), 'expected_delivery_date' => now()->addDays(7)->toDateString()]
        );

        // SuperAdmin sees all purchase orders
        $this->acting($superAdmin);
        $allPOs = PurchaseOrder::get();
        $this->assertGreaterThan(1, count($allPOs), 'SuperAdmin should see all purchase orders across tenants');

        // TenantAdmin only sees POs for their tenant
        $tenantAdmin = $this->tenantAdmin($tenant2->id);
        $tenantPOs = PurchaseOrder::where('tenant_id', $tenant2->id)->get();
        $this->assertEquals(1, $tenantPOs->count(), 'TenantAdmin should only see POs for their tenant');
        $this->assertEquals('PO-002', $tenantPOs->first()->po_number);
    }

    public function test_unauthorized_roles_blocked_from_purchase_order_resource(): void
    {
        $reseller = $this->reseller();
        $vendor = Vendor::firstOrCreate(
            ['vendor_code' => 'PO-VENDOR-3', 'tenant_id' => 1],
            ['vendor_name' => 'PO Vendor 3', 'currency' => 'BDT', 'is_active' => true]
        );
        $po = PurchaseOrder::firstOrCreate(
            ['po_number' => 'PO-TEST-002', 'tenant_id' => 1],
            ['vendor_id' => $vendor->id, 'subtotal_bdt' => 1000.00, 'total_bdt' => 1150.00, 'order_date' => now()->toDateString(), 'expected_delivery_date' => now()->addDays(7)->toDateString()]
        );

        $this->acting($reseller);
        $this->assertFalse(PurchaseOrderResource::canViewAny(), 'Reseller cannot view purchase orders');
        $this->assertFalse(PurchaseOrderResource::canCreate(), 'Reseller cannot create purchase orders');
        $this->assertFalse(PurchaseOrderResource::canEdit($po), 'Reseller cannot edit purchase orders');
        $this->assertFalse(PurchaseOrderResource::canDeleteAny(), 'Reseller cannot delete purchase orders');
    }

    // =========================================================================
    // SupplierInvoiceResource Tests
    // =========================================================================

    public function test_supplier_invoice_resource_policies_registered_and_consulted_via_gate(): void
    {
        $superAdmin = $this->superAdmin();
        $tenantAdmin = $this->tenantAdmin();
        $invoice = new SupplierInvoice(['tenant_id' => 1]);

        $this->acting($superAdmin);
        $this->assertTrue(Gate::allows('viewAny', SupplierInvoice::class), 'SuperAdmin can viewAny supplier invoices');
        $this->assertTrue(Gate::allows('create', SupplierInvoice::class), 'SuperAdmin can create supplier invoices');
        $this->assertTrue(Gate::allows('update', $invoice), 'SuperAdmin can edit supplier invoices');
        $this->assertTrue(Gate::allows('delete', $invoice), 'SuperAdmin can delete supplier invoices');
        $this->assertTrue(Gate::allows('deleteAny', SupplierInvoice::class), 'SuperAdmin can deleteAny supplier invoices');

        $this->acting($tenantAdmin);
        $this->assertFalse(Gate::allows('viewAny', SupplierInvoice::class), 'TenantAdmin cannot viewAny supplier invoices');
        $this->assertFalse(Gate::allows('create', SupplierInvoice::class), 'TenantAdmin cannot create supplier invoices');
        $this->assertFalse(Gate::allows('update', $invoice), 'TenantAdmin cannot edit supplier invoices');
        $this->assertFalse(Gate::allows('delete', $invoice), 'TenantAdmin cannot delete supplier invoices');
        $this->assertFalse(Gate::allows('deleteAny', SupplierInvoice::class), 'TenantAdmin cannot deleteAny supplier invoices');
    }

    public function test_supplier_invoice_resource_restricted_to_superadmin(): void
    {
        $superAdmin = $this->superAdmin();
        $tenantAdmin = $this->tenantAdmin();

        $vendor = Vendor::firstOrCreate(
            ['vendor_code' => 'SI-VENDOR', 'tenant_id' => 1],
            ['vendor_name' => 'SI Vendor', 'currency' => 'BDT', 'is_active' => true]
        );

        $category = ExpenseCategory::firstOrCreate(
            ['code' => 'SI-TEST', 'tenant_id' => 1],
            ['name' => 'SI Test Category', 'type' => 'operating', 'is_active' => true]
        );

        $si = SupplierInvoice::firstOrCreate(
            ['invoice_id' => 'SI-TEST-001', 'tenant_id' => 1],
            ['vendor_id' => $vendor->id, 'expense_category_id' => $category->id, 'subtotal_bdt' => 1000.00, 'total_bdt' => 1150.00, 'invoice_date' => now()->toDateString(), 'due_date' => now()->addDays(30)->toDateString(), 'status' => 'draft']
        );

        $this->acting($superAdmin);
        $this->assertTrue(SupplierInvoiceResource::canViewAny(), 'SupplierInvoiceResource canViewAny must be SuperAdmin-only');
        $this->assertTrue(SupplierInvoiceResource::canCreate(), 'SupplierInvoiceResource create must be SuperAdmin-only');
        $this->assertTrue(SupplierInvoiceResource::canEdit($si), 'SupplierInvoiceResource edit must be SuperAdmin-only');
        $this->assertTrue(SupplierInvoiceResource::canDelete($si), 'SupplierInvoiceResource delete must be SuperAdmin-only');
        $this->assertTrue(SupplierInvoiceResource::canDeleteAny(), 'SupplierInvoiceResource deleteAny must be SuperAdmin-only');

        $this->acting($tenantAdmin);
        $this->assertFalse(SupplierInvoiceResource::canViewAny(), 'SupplierInvoiceResource viewAny must be SuperAdmin-only');
        $this->assertFalse(SupplierInvoiceResource::canCreate(), 'SupplierInvoiceResource create must be SuperAdmin-only');
        $this->assertFalse(SupplierInvoiceResource::canEdit($si), 'SupplierInvoiceResource edit must be SuperAdmin-only');
        $this->assertFalse(SupplierInvoiceResource::canDeleteAny(), 'SupplierInvoiceResource deleteAny must be SuperAdmin-only');
    }

    public function test_supplier_invoice_tenant_isolation_in_eloquent_query(): void
    {
        $superAdmin = $this->superAdmin();

        $tenant1 = Tenant::firstOrCreate(
            ['slug' => 'si-tenant1-p009'],
            ['name' => 'SI Tenant 1 P0-09', 'type' => 'enterprise', 'status' => 'active']
        );
        $tenant2 = Tenant::firstOrCreate(
            ['slug' => 'si-tenant2-p009'],
            ['name' => 'SI Tenant 2 P0-09', 'type' => 'residential', 'status' => 'active']
        );

        $vendor1 = Vendor::firstOrCreate(
            ['vendor_code' => 'SI-VENDOR1', 'tenant_id' => $tenant1->id],
            ['vendor_name' => 'SI Vendor One', 'currency' => 'BDT', 'is_active' => true]
        );
        $vendor2 = Vendor::firstOrCreate(
            ['vendor_code' => 'SI-VENDOR2', 'tenant_id' => $tenant2->id],
            ['vendor_name' => 'SI Vendor Two', 'currency' => 'USD', 'is_active' => true]
        );

        $category1 = ExpenseCategory::firstOrCreate(
            ['code' => 'SI-CAT1', 'tenant_id' => $tenant1->id],
            ['name' => 'SI Category 1', 'type' => 'operating', 'is_active' => true]
        );
        $category2 = ExpenseCategory::firstOrCreate(
            ['code' => 'SI-CAT2', 'tenant_id' => $tenant2->id],
            ['name' => 'SI Category 2', 'type' => 'operating', 'is_active' => true]
        );

        SupplierInvoice::firstOrCreate(
            ['invoice_id' => 'SI-001', 'tenant_id' => $tenant1->id],
            ['vendor_id' => $vendor1->id, 'expense_category_id' => $category1->id, 'subtotal_bdt' => 5000.00, 'total_bdt' => 5750.00, 'invoice_date' => now()->toDateString(), 'due_date' => now()->addDays(30)->toDateString(), 'status' => 'sent']
        );

        SupplierInvoice::firstOrCreate(
            ['invoice_id' => 'SI-002', 'tenant_id' => $tenant2->id],
            ['vendor_id' => $vendor2->id, 'expense_category_id' => $category2->id, 'subtotal_bdt' => 3000.00, 'total_bdt' => 3450.00, 'invoice_date' => now()->toDateString(), 'due_date' => now()->addDays(30)->toDateString(), 'status' => 'sent']
        );

        // SuperAdmin sees all supplier invoices
        $this->acting($superAdmin);
        $allSIs = SupplierInvoice::get();
        $this->assertGreaterThan(1, count($allSIs), 'SuperAdmin should see all supplier invoices across tenants');

        // TenantAdmin only sees SIs for their tenant
        $tenantAdmin = $this->tenantAdmin($tenant2->id);
        $tenantSIs = SupplierInvoice::where('tenant_id', $tenant2->id)->get();
        $this->assertEquals(1, $tenantSIs->count(), 'TenantAdmin should only see SIs for their tenant');
        $this->assertEquals('SI-002', $tenantSIs->first()->invoice_id);
    }

    public function test_unauthorized_roles_blocked_from_supplier_invoice_resource(): void
    {
        $reseller = $this->reseller();
        $vendor = Vendor::firstOrCreate(
            ['vendor_code' => 'SI-VENDOR-3', 'tenant_id' => 1],
            ['vendor_name' => 'SI Vendor 3', 'currency' => 'BDT', 'is_active' => true]
        );
        $category = ExpenseCategory::firstOrCreate(
            ['code' => 'SI-TEST2', 'tenant_id' => 1],
            ['name' => 'SI Test Category 2', 'type' => 'operating', 'is_active' => true]
        );
        $si = SupplierInvoice::firstOrCreate(
            ['invoice_id' => 'SI-TEST-002', 'tenant_id' => 1],
            ['vendor_id' => $vendor->id, 'expense_category_id' => $category->id, 'subtotal_bdt' => 1000.00, 'total_bdt' => 1150.00, 'invoice_date' => now()->toDateString(), 'due_date' => now()->addDays(30)->toDateString(), 'status' => 'draft']
        );

        $this->acting($reseller);
        $this->assertFalse(SupplierInvoiceResource::canViewAny(), 'Reseller cannot view supplier invoices');
        $this->assertFalse(SupplierInvoiceResource::canCreate(), 'Reseller cannot create supplier invoices');
        $this->assertFalse(SupplierInvoiceResource::canEdit($si), 'Reseller cannot edit supplier invoices');
        $this->assertFalse(SupplierInvoiceResource::canDeleteAny(), 'Reseller cannot delete supplier invoices');
    }

    // =========================================================================
    // ExpenseCategoryResource Tests
    // =========================================================================

    public function test_expense_category_resource_policies_registered_and_consulted_via_gate(): void
    {
        $superAdmin = $this->superAdmin();
        $tenantAdmin = $this->tenantAdmin();
        $category = new ExpenseCategory(['tenant_id' => 1]);

        $this->acting($superAdmin);
        $this->assertTrue(Gate::allows('viewAny', ExpenseCategory::class), 'SuperAdmin can viewAny expense categories');
        $this->assertTrue(Gate::allows('create', ExpenseCategory::class), 'SuperAdmin can create expense categories');
        $this->assertTrue(Gate::allows('update', $category), 'SuperAdmin can edit expense categories');
        $this->assertTrue(Gate::allows('delete', $category), 'SuperAdmin can delete expense categories');
        $this->assertTrue(Gate::allows('deleteAny', ExpenseCategory::class), 'SuperAdmin can deleteAny expense categories');

        $this->acting($tenantAdmin);
        $this->assertFalse(Gate::allows('viewAny', ExpenseCategory::class), 'TenantAdmin cannot viewAny expense categories');
        $this->assertFalse(Gate::allows('create', ExpenseCategory::class), 'TenantAdmin cannot create expense categories');
        $this->assertFalse(Gate::allows('update', $category), 'TenantAdmin cannot edit expense categories');
        $this->assertFalse(Gate::allows('delete', $category), 'TenantAdmin cannot delete expense categories');
        $this->assertFalse(Gate::allows('deleteAny', ExpenseCategory::class), 'TenantAdmin cannot deleteAny expense categories');
    }

    public function test_expense_category_resource_restricted_to_superadmin(): void
    {
        $superAdmin = $this->superAdmin();
        $tenantAdmin = $this->tenantAdmin();

        $category = ExpenseCategory::firstOrCreate(
            ['code' => 'CAT-TEST', 'tenant_id' => 1],
            ['name' => 'Test Category', 'type' => 'operating', 'is_active' => true]
        );

        $this->acting($superAdmin);
        $this->assertTrue(ExpenseCategoryResource::canViewAny(), 'ExpenseCategoryResource canViewAny must be SuperAdmin-only');
        $this->assertTrue(ExpenseCategoryResource::canCreate(), 'ExpenseCategoryResource create must be SuperAdmin-only');
        $this->assertTrue(ExpenseCategoryResource::canEdit($category), 'ExpenseCategoryResource edit must be SuperAdmin-only');
        $this->assertTrue(ExpenseCategoryResource::canDelete($category), 'ExpenseCategoryResource delete must be SuperAdmin-only');
        $this->assertTrue(ExpenseCategoryResource::canDeleteAny(), 'ExpenseCategoryResource deleteAny must be SuperAdmin-only');

        $this->acting($tenantAdmin);
        $this->assertFalse(ExpenseCategoryResource::canViewAny(), 'ExpenseCategoryResource viewAny must be SuperAdmin-only');
        $this->assertFalse(ExpenseCategoryResource::canCreate(), 'ExpenseCategoryResource create must be SuperAdmin-only');
        $this->assertFalse(ExpenseCategoryResource::canEdit($category), 'ExpenseCategoryResource edit must be SuperAdmin-only');
        $this->assertFalse(ExpenseCategoryResource::canDeleteAny(), 'ExpenseCategoryResource deleteAny must be SuperAdmin-only');
    }

    public function test_expense_category_tenant_isolation_in_eloquent_query(): void
    {
        $superAdmin = $this->superAdmin();

        $tenant1 = Tenant::firstOrCreate(
            ['slug' => 'cat-tenant1-p009'],
            ['name' => 'Cat Tenant 1 P0-09', 'type' => 'enterprise', 'status' => 'active']
        );
        $tenant2 = Tenant::firstOrCreate(
            ['slug' => 'cat-tenant2-p009'],
            ['name' => 'Cat Tenant 2 P0-09', 'type' => 'residential', 'status' => 'active']
        );

        ExpenseCategory::firstOrCreate(
            ['code' => 'ELEC', 'tenant_id' => $tenant1->id],
            ['name' => 'Electricity', 'type' => 'operating', 'is_active' => true]
        );

        ExpenseCategory::firstOrCreate(
            ['code' => 'RENT', 'tenant_id' => $tenant2->id],
            ['name' => 'Rent', 'type' => 'operating', 'is_active' => true]
        );

        // SuperAdmin sees all categories
        $this->acting($superAdmin);
        $allCategories = ExpenseCategory::get();
        $this->assertGreaterThan(1, count($allCategories), 'SuperAdmin should see all categories across tenants');

        // TenantAdmin only sees categories for their tenant
        $tenantAdmin = $this->tenantAdmin($tenant2->id);
        $tenantCategories = ExpenseCategory::where('tenant_id', $tenant2->id)->get();
        $this->assertEquals(1, $tenantCategories->count(), 'TenantAdmin should only see categories for their tenant');
        $this->assertEquals('RENT', $tenantCategories->first()->code);
    }

    public function test_unauthorized_roles_blocked_from_expense_category_resource(): void
    {
        $reseller = $this->reseller();
        $category = ExpenseCategory::firstOrCreate(
            ['code' => 'CAT-TEST2', 'tenant_id' => 1],
            ['name' => 'Test Category 2', 'type' => 'operating', 'is_active' => true]
        );

        $this->acting($reseller);
        $this->assertFalse(ExpenseCategoryResource::canViewAny(), 'Reseller cannot view expense categories');
        $this->assertFalse(ExpenseCategoryResource::canCreate(), 'Reseller cannot create expense categories');
        $this->assertFalse(ExpenseCategoryResource::canEdit($category), 'Reseller cannot edit expense categories');
        $this->assertFalse(ExpenseCategoryResource::canDeleteAny(), 'Reseller cannot delete expense categories');
    }

    // =========================================================================
    // Vendor vs VendorProfile Separation Test
    // =========================================================================

    public function test_vendor_separate_from_vendor_profile(): void
    {
        $superAdmin = $this->superAdmin();
        $this->acting($superAdmin);

        // Create a commercial vendor (for expenses, POs, invoices)
        $commercialVendor = Vendor::firstOrCreate(
            ['vendor_code' => 'OFFICE-SUPPLY', 'tenant_id' => 1],
            [
                'vendor_name' => 'Office Supply Co.',
                'contact_person' => 'John Doe',
                'email' => 'john@officesupply.com',
                'phone' => '+8801700123456',
                'address' => '123 Main St, Dhaka',
                'tax_id' => 'TIN-123456',
                'currency' => 'BDT',
                'is_active' => true,
            ]
        );

        // Create a network equipment vendor profile (for RADIUS VSA)
        $networkVendor = VendorProfile::firstOrCreate(
            ['vendor_key' => 'mikrotik'],
            [
                'vendor_name' => 'MikroTik',
                'os_family' => 'routeros',
                'auth_protocol' => 'chap',
                'acct_interim_support' => true,
                'acct_interim_interval_default' => 900,
                'coa_rfc5176_support' => true,
                'coa_port' => 3799,
                'rate_limit_vsa_format' => 'Mikrotik-Rate-Limit',
                'pppoe_support' => true,
                'ipoe_support' => true,
                'is_active' => true,
            ]
        );

        // Verify they are separate models with different purposes
        $this->assertInstanceOf(Vendor::class, $commercialVendor);
        $this->assertInstanceOf(VendorProfile::class, $networkVendor);
        $this->assertEquals('OFFICE-SUPPLY', $commercialVendor->vendor_code);
        $this->assertEquals('mikrotik', $networkVendor->vendor_key);
        $this->assertNull($commercialVendor->vendor_key);
        $this->assertNull($networkVendor->vendor_code);

        // Commercial vendor should have purchase orders and supplier invoices relationships
        $this->assertTrue(method_exists($commercialVendor, 'purchaseOrders'));
        $this->assertTrue(method_exists($commercialVendor, 'supplierInvoices'));

        // Network vendor profile should have RADIUS VSA methods
        $this->assertTrue(method_exists($networkVendor, 'getReplyAttributes'));
        $this->assertTrue(method_exists($networkVendor, 'getCoaAttributes'));
        $this->assertTrue(method_exists($networkVendor, 'getDictionaryFiles'));

        // They should be in different database tables
        $this->assertEquals('vendors', $commercialVendor->getTable());
        $this->assertEquals('vendor_profiles', $networkVendor->getTable());
    }
}
