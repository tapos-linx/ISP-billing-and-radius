<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\Billing\DunningStateMachineInterface;
use App\Contracts\Billing\ProrataCalculatorInterface;
use App\Contracts\Notifications\NotificationDispatcherInterface;
use App\Contracts\Payments\WebhookIdempotencyInterface;
use App\Models\Agent;
use App\Models\AgentCommission;
use App\Models\Attendance;
use App\Models\BankStatement;
use App\Models\BankStatementLine;
use App\Models\BeftnBatch;
use App\Models\Branch;
use App\Models\CashCollection;
use App\Models\CgnatBinding;
use App\Models\Designation;
use App\Models\DistributionBox;
use App\Models\Employee;
use App\Models\EmployeeAdvance;
use App\Models\EmployeeDepartment;
use App\Models\EmployeeLoan;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\FieldTechnician;
use App\Models\HotspotVoucher;
use App\Models\InventoryItem;
use App\Models\InventoryMovement;
use App\Models\InventoryWarehouse;
use App\Models\Invoice;
use App\Models\IpAssignmentHistory;
use App\Models\IpPool;
use App\Models\JournalEntry;
use App\Models\Leave;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\Nas;
use App\Models\Olt;
use App\Models\OltDevice;
use App\Models\Onu;
use App\Models\Package;
use App\Models\PackageChange;
use App\Models\Payment;
use App\Models\Payroll;
use App\Models\PayrollRun;
use App\Models\PurchaseOrder;
use App\Models\SalaryStructure;
use App\Models\StaffAdvance;
use App\Models\StaffCommissionRule;
use App\Models\StaffSalaryStructure;
use App\Models\Subscriber;
use App\Models\Subzone;
use App\Models\SupplierInvoice;
use App\Models\Tenant;
use App\Models\Ticket;
use App\Models\User;
use App\Models\Vendor;
use App\Models\WebhookSubscription;
use App\Models\WholesaleCarrier;
use App\Models\WorkOrder;
use App\Models\Zone;
use App\Policies\AgentCommissionPolicy;
use App\Policies\AgentPolicy;
use App\Policies\AttendancePolicy;
use App\Policies\BankStatementLinePolicy;
use App\Policies\BankStatementPolicy;
use App\Policies\BeftnBatchPolicy;
use App\Policies\BranchPolicy;
use App\Policies\CashCollectionPolicy;
use App\Policies\CgnatBindingPolicy;
use App\Policies\DesignationPolicy;
use App\Policies\DistributionBoxPolicy;
use App\Policies\EmployeeAdvancePolicy;
use App\Policies\EmployeeDepartmentPolicy;
use App\Policies\EmployeeLoanPolicy;
use App\Policies\EmployeePolicy;
use App\Policies\ExpenseCategoryPolicy;
use App\Policies\ExpensePolicy;
use App\Policies\FieldTechnicianPolicy;
use App\Policies\InventoryItemPolicy;
use App\Policies\InventoryMovementPolicy;
use App\Policies\InventoryWarehousePolicy;
use App\Policies\InvoicePolicy;
use App\Policies\IpAssignmentHistoryPolicy;
use App\Policies\IpPoolPolicy;
use App\Policies\JournalEntryPolicy;
use App\Policies\LeavePolicy;
use App\Policies\LedgerAccountPolicy;
use App\Policies\LedgerEntryPolicy;
use App\Policies\NasPolicy;
use App\Policies\OltDevicePolicy;
use App\Policies\OltPolicy;
use App\Policies\OnuPolicy;
use App\Policies\PackageChangePolicy;
use App\Policies\PackagePolicy;
use App\Policies\PaymentPolicy;
use App\Policies\PayrollPolicy;
use App\Policies\PayrollRunPolicy;
use App\Policies\PurchaseOrderPolicy;
use App\Policies\SalaryStructurePolicy;
use App\Policies\StaffAdvancePolicy;
use App\Policies\StaffCommissionRulePolicy;
use App\Policies\StaffSalaryStructurePolicy;
use App\Policies\SubscriberPolicy;
use App\Policies\SubzonePolicy;
use App\Policies\SupplierInvoicePolicy;
use App\Policies\TenantPolicy;
use App\Policies\TicketPolicy;
use App\Policies\UserPolicy;
use App\Policies\VendorPolicy;
use App\Policies\VoucherPolicy;
use App\Policies\WebhookSubscriptionPolicy;
use App\Policies\WholesaleCarrierPolicy;
use App\Policies\WorkOrderPolicy;
use App\Policies\ZonePolicy;
use App\Services\Billing\DunningStateMachine;
use App\Services\Billing\ProrataCalculator;
use App\Services\Notifications\NotificationDispatcher;
use App\Services\Payments\WebhookIdempotencyService;
use App\Services\Tenant\TenantContext;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use RuntimeException;

final class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(TenantContext::class);

        $this->app->bind(
            NotificationDispatcherInterface::class,
            NotificationDispatcher::class
        );

        $this->app->bind(
            WebhookIdempotencyInterface::class,
            WebhookIdempotencyService::class
        );

        $this->app->bind(
            DunningStateMachineInterface::class,
            DunningStateMachine::class
        );

        $this->app->bind(
            ProrataCalculatorInterface::class,
            ProrataCalculator::class
        );
    }

    public function boot(): void
    {
        $this->registerPolicies();

        if (request()->header('X-Forwarded-Proto') === 'https' || str_contains((string) request()->getHost(), 'trycloudflare.com')) {
            URL::forceScheme('https');
        }

        // General API rate limit: 120 requests/minute per user/IP
        RateLimiter::for('api', fn (Request $request): Limit => Limit::perMinute(120)->by((string) ($request->user()?->getAuthIdentifier() ?? $request->ip() ?? 'guest')));

        // Authenticated API v1: 120 requests/minute per authenticated user
        RateLimiter::for('api-v1', fn (Request $request): Limit => Limit::perMinute(120)->by((string) ($request->user()?->getAuthIdentifier() ?? $request->ip() ?? 'guest')));

        // MFS Webhooks: 240 requests/minute per gateway IP (high throughput for payment notifications)
        RateLimiter::for('mfs-webhook', fn (Request $request): Limit => Limit::perMinute(240)->by((string) ($request->ip() ?? 'mfs-gateway')));

        // Public endpoints (health, metrics, webhooks without auth): stricter limits
        RateLimiter::for('public-api', fn (Request $request): Limit => Limit::perMinute(60)->by($request->ip() ?? 'guest'));
        RateLimiter::for('public-webhook', fn (Request $request): Limit => Limit::perMinute(30)->by($request->ip() ?? 'guest'));
        RateLimiter::for('auth-endpoints', fn (Request $request): Limit => Limit::perMinute(10)->by($request->ip() ?? 'guest'));
        RateLimiter::for('ai-endpoints', fn (Request $request): Limit => Limit::perMinute(20)->by($request->ip() ?? 'guest'));

        // P0-07: Fail-fast in production when required cryptographic keys are missing/insecure.
        if (app()->environment('production')) {
            $required = [
                'APP_KEY' => config('app.key'),
                'RADIUS_SECRET' => config('services.radius.secret'),
                'MFS_WEBHOOK_HMAC_KEY' => config('services.bkash.webhook_secret')
                    ?: config('services.nagad.webhook_secret')
                    ?: config('services.sslcommerz.webhook_secret'),
            ];
            $missing = array_filter(
                $required,
                fn ($v): bool => empty($v) || $v === '${RADIUS_SECRET}' || $v === 'replace_with_a_unique_radius_secret_2026'
            );
            if (! empty($missing)) {
                throw new RuntimeException(
                    'P0-07: Required cryptographic keys are not set: '.implode(', ', array_keys($missing))
                );
            }
            if (filter_var((string) config('session.encrypt', 'false'), FILTER_VALIDATE_BOOLEAN) !== true) {
                throw new RuntimeException('P0-07: SESSION_ENCRYPT must be true in production.');
            }
        }
    }

    protected function registerPolicies(): void
    {
        Gate::policy(Tenant::class, TenantPolicy::class);
        Gate::policy(Invoice::class, InvoicePolicy::class);
        Gate::policy(Nas::class, NasPolicy::class);
        Gate::policy(Olt::class, OltPolicy::class);
        Gate::policy(OltDevice::class, OltDevicePolicy::class);
        Gate::policy(Onu::class, OnuPolicy::class);
        Gate::policy(Subscriber::class, SubscriberPolicy::class);
        Gate::policy(Ticket::class, TicketPolicy::class);
        Gate::policy(User::class, UserPolicy::class);
        Gate::policy(Payment::class, PaymentPolicy::class);
        Gate::policy(HotspotVoucher::class, VoucherPolicy::class);
        Gate::policy(CgnatBinding::class, CgnatBindingPolicy::class);
        Gate::policy(WebhookSubscription::class, WebhookSubscriptionPolicy::class);
        Gate::policy(InventoryItem::class, InventoryItemPolicy::class);
        Gate::policy(InventoryMovement::class, InventoryMovementPolicy::class);
        Gate::policy(InventoryWarehouse::class, InventoryWarehousePolicy::class);
        Gate::policy(ExpenseCategory::class, ExpenseCategoryPolicy::class);
        Gate::policy(Expense::class, ExpensePolicy::class);
        Gate::policy(Vendor::class, VendorPolicy::class);
        Gate::policy(PurchaseOrder::class, PurchaseOrderPolicy::class);
        Gate::policy(SupplierInvoice::class, SupplierInvoicePolicy::class);

        // P0-11: HRM & Payroll — strict confidentiality RBAC (salaries never exposed to technicians)
        Gate::policy(Attendance::class, AttendancePolicy::class);
        Gate::policy(Designation::class, DesignationPolicy::class);
        Gate::policy(Employee::class, EmployeePolicy::class);
        Gate::policy(EmployeeDepartment::class, EmployeeDepartmentPolicy::class);
        Gate::policy(Leave::class, LeavePolicy::class);
        Gate::policy(Payroll::class, PayrollPolicy::class);
        Gate::policy(PayrollRun::class, PayrollRunPolicy::class);
        Gate::policy(SalaryStructure::class, SalaryStructurePolicy::class);
        Gate::policy(StaffSalaryStructure::class, StaffSalaryStructurePolicy::class);
        Gate::policy(StaffCommissionRule::class, StaffCommissionRulePolicy::class);
        Gate::policy(StaffAdvance::class, StaffAdvancePolicy::class);

        // P0-12: Loan, Advance & Agent Management — HR-confidential RBAC
        Gate::policy(EmployeeLoan::class, EmployeeLoanPolicy::class);
        Gate::policy(EmployeeAdvance::class, EmployeeAdvancePolicy::class);
        Gate::policy(Agent::class, AgentPolicy::class);
        Gate::policy(AgentCommission::class, AgentCommissionPolicy::class);

        // Fail-closed financial & immutable ledger policies
        Gate::policy(BankStatement::class, BankStatementPolicy::class);
        Gate::policy(BankStatementLine::class, BankStatementLinePolicy::class);
        Gate::policy(BeftnBatch::class, BeftnBatchPolicy::class);
        Gate::policy(CashCollection::class, CashCollectionPolicy::class);
        Gate::policy(LedgerAccount::class, LedgerAccountPolicy::class);
        Gate::policy(LedgerEntry::class, LedgerEntryPolicy::class);
        Gate::policy(JournalEntry::class, JournalEntryPolicy::class);

        // Fail-closed geographic hierarchy, IPAM, and package policies (100% resource coverage)
        Gate::policy(Branch::class, BranchPolicy::class);
        Gate::policy(Zone::class, ZonePolicy::class);
        Gate::policy(Subzone::class, SubzonePolicy::class);
        Gate::policy(DistributionBox::class, DistributionBoxPolicy::class);
        Gate::policy(IpPool::class, IpPoolPolicy::class);
        Gate::policy(IpAssignmentHistory::class, IpAssignmentHistoryPolicy::class);
        Gate::policy(Package::class, PackagePolicy::class);
        Gate::policy(PackageChange::class, PackageChangePolicy::class);
        Gate::policy(WorkOrder::class, WorkOrderPolicy::class);
        Gate::policy(FieldTechnician::class, FieldTechnicianPolicy::class);
        Gate::policy(WholesaleCarrier::class, WholesaleCarrierPolicy::class);
    }
}
