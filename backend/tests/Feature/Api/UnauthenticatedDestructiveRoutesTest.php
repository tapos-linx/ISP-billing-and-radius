<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\User;
use App\Services\Rbac\RbacService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * P0-01: Unauthenticated Destructive v1 API Routes Verification
 *
 * Verifies that all destructive and privileged /v1/... routes require
 * authentication (401 when anonymous) and RBAC authorization (403 when
 * the authenticated role lacks the required permission), while authorized
 * roles pass through auth/RBAC in MIKROTIK_MOCK_MODE=true.
 *
 * Note: Authorized-role assertions accept any non-401/403 response because
 * the test environment uses SQLite (migrations are PostgreSQL/Citus-specific).
 * A 500 from the controller means auth/RBAC passed (request reached controller).
 */
class UnauthenticatedDestructiveRoutesTest extends TestCase
{
    use DatabaseTransactions;

    private array $tokens = [];

    protected function setUp(): void
    {
        parent::setUp();

        // Enforce MIKROTIK_MOCK_MODE in test environment
        $this->app->config->set('mikrotik.mock', true);
        $this->app->config->set('network.dry_run', true);

        $this->seedApiUsers();
    }

    private function seedApiUsers(): void
    {
        $this->tokens = [
            'superadmin' => 'token_superadmin_carrier_2026',
            'tenantadmin' => 'token_tenantadmin_dhaka_2026',
            'nocengineer' => 'token_noc_engineer_2026',
            'reselleragent' => 'token_reseller_uttara_2026',
            'billingauditor' => 'token_billing_auditor_2026',
            'billingclerk' => 'token_billing_clerk_2026',
        ];

        $users = [
            [
                'email' => 'superadmin@carrier.isp',
                'name' => 'Carrier Super Administrator',
                'role' => RbacService::ROLE_SUPER_ADMIN,
                'tenant_id' => 1,
                'token' => $this->tokens['superadmin'],
            ],
            [
                'email' => 'tenantadmin@dhaka.isp',
                'name' => 'Dhaka Tenant Admin',
                'role' => RbacService::ROLE_TENANT_ADMIN,
                'tenant_id' => 1,
                'token' => $this->tokens['tenantadmin'],
            ],
            [
                'email' => 'noc@carrier.isp',
                'name' => 'NOC Engineer',
                'role' => RbacService::ROLE_NOC_ENGINEER,
                'tenant_id' => 1,
                'token' => $this->tokens['nocengineer'],
            ],
            [
                'email' => 'reseller@uttara.isp',
                'name' => 'Uttara Reseller Agent',
                'role' => RbacService::ROLE_RESELLER_AGENT,
                'tenant_id' => 2,
                'token' => $this->tokens['reselleragent'],
            ],
            [
                'email' => 'auditor@carrier.isp',
                'name' => 'Billing Auditor',
                'role' => RbacService::ROLE_BILLING_AUDITOR,
                'tenant_id' => 1,
                'token' => $this->tokens['billingauditor'],
            ],
            [
                'email' => 'clerk@carrier.isp',
                'name' => 'Billing Clerk',
                'role' => RbacService::ROLE_BILLING_CLERK,
                'tenant_id' => 1,
                'token' => $this->tokens['billingclerk'],
            ],
        ];

        foreach ($users as $u) {
            // api_token is intentionally not mass-assignable (P1-03); assign it
            // through the model mutator so the stored value is the HMAC hash
            // that AuthenticateApiToken compares against.
            $user = User::updateOrCreate(
                ['email' => $u['email']],
                [
                    'name' => $u['name'],
                    'password' => Hash::make('TestPass2026!'),
                    'email_verified_at' => now(),
                    'tenant_id' => $u['tenant_id'],
                    'role' => $u['role'],
                    'status' => 'active',
                ]
            );
            $user->api_token = $u['token'];
            $user->save();
        }
    }

    private function authHeader(string $role): array
    {
        return ['Authorization' => 'Bearer '.$this->tokens[$role]];
    }

    /* ------------------------------------------------------------------ */
    /* Anonymous access -> 401 */
    /* ------------------------------------------------------------------ */

    public function test_anonymous_invoice_void_returns_401(): void
    {
        $response = $this->postJson('/api/v1/billing/invoices/00000000-0000-0000-0000-000000000001/void', [
            'reason' => 'Test void',
        ]);
        $response->assertStatus(401);
        $response->assertJson(['error' => 'Unauthenticated']);
    }

    public function test_anonymous_payment_refund_returns_401(): void
    {
        $response = $this->postJson('/api/v1/billing/payments/00000000-0000-0000-0000-000000000001/refund', [
            'amount' => 100.00,
            'reason' => 'Test refund',
            'method' => 'bkash',
        ]);
        $response->assertStatus(401);
        $response->assertJson(['error' => 'Unauthenticated']);
    }

    public function test_anonymous_mikrotik_backup_returns_401(): void
    {
        $response = $this->postJson('/api/v1/network/mikrotik/backup', [
            'nas_identity' => 'test-nas',
        ]);
        $response->assertStatus(401);
        $response->assertJson(['error' => 'Unauthenticated']);
    }

    public function test_anonymous_olt_provision_returns_401(): void
    {
        $response = $this->postJson('/api/v1/network/olts/00000000-0000-0000-0000-000000000001/provision', [
            'serial_number' => 'SN123456',
            'pon_port' => 'pon-1',
            'vlan_id' => 100,
        ]);
        $response->assertStatus(401);
        $response->assertJson(['error' => 'Unauthenticated']);
    }

    public function test_anonymous_cpe_reboot_returns_401(): void
    {
        $response = $this->postJson('/api/v1/cpe/reboot', [
            'device_id' => 'TEST-CPE-001',
        ]);
        $response->assertStatus(401);
        $response->assertJson(['error' => 'Unauthenticated']);
    }

    public function test_anonymous_cpe_wifi_returns_401(): void
    {
        $response = $this->postJson('/api/v1/cpe/wifi', [
            'device_id' => 'TEST-CPE-001',
            'ssid' => 'Test-SSID',
            'password' => 'TestPass123',
        ]);
        $response->assertStatus(401);
        $response->assertJson(['error' => 'Unauthenticated']);
    }

    public function test_anonymous_cpe_pppoe_returns_401(): void
    {
        $response = $this->postJson('/api/v1/cpe/pppoe', [
            'device_id' => 'TEST-CPE-001',
            'username' => 'testuser',
            'password' => 'testpass',
            'vlan_id' => 100,
        ]);
        $response->assertStatus(401);
        $response->assertJson(['error' => 'Unauthenticated']);
    }

    public function test_anonymous_alarm_suppress_returns_401(): void
    {
        $response = $this->postJson('/api/v1/cpe/alarms/suppress', [
            'parent_alarm_id' => 1,
            'child_alarm_ids' => [2],
        ]);
        $response->assertStatus(401);
        $response->assertJson(['error' => 'Unauthenticated']);
    }

    public function test_anonymous_alarm_resolve_returns_401(): void
    {
        $response = $this->postJson('/api/v1/cpe/alarms/1/resolve');
        $response->assertStatus(401);
        $response->assertJson(['error' => 'Unauthenticated']);
    }

    public function test_anonymous_reseller_wallet_topup_returns_401(): void
    {
        $response = $this->postJson('/api/v1/reseller/wallets/00000000-0000-0000-0000-000000000001/topup', [
            'amount_bdt' => 1000.00,
            'reference_id' => 'REF-001',
        ]);
        $response->assertStatus(401);
        $response->assertJson(['error' => 'Unauthenticated']);
    }

    public function test_anonymous_reseller_wallet_activate_returns_401(): void
    {
        $response = $this->postJson('/api/v1/reseller/wallets/00000000-0000-0000-0000-000000000001/activate', [
            'plan_amount_bdt' => 500.00,
            'subscriber_id' => '00000000-0000-0000-0000-000000000001',
        ]);
        $response->assertStatus(401);
        $response->assertJson(['error' => 'Unauthenticated']);
    }

    public function test_anonymous_self_care_signup_returns_401(): void
    {
        $response = $this->postJson('/api/v1/self-care/signup', [
            'username' => 'testuser',
            'password' => 'TestPass2026!',
            'tariff_id' => 1,
        ]);
        $response->assertStatus(401);
        $response->assertJson(['error' => 'Unauthenticated']);
    }

    public function test_anonymous_self_care_promotion_returns_401(): void
    {
        $response = $this->postJson('/api/v1/self-care/promotions/apply', [
            'promo_code' => 'SUMMER2026',
            'plan_amount_bdt' => 500.00,
        ]);
        $response->assertStatus(401);
        $response->assertJson(['error' => 'Unauthenticated']);
    }

    /* ------------------------------------------------------------------ */
    /* Unauthorized role -> 403 */
    /* ------------------------------------------------------------------ */

    public function test_reseller_agent_cannot_refund_payment_returns_403(): void
    {
        // ResellerAgent does NOT have payments.refund
        $response = $this->withHeader('Authorization', 'Bearer '.$this->tokens['reselleragent'])
            ->postJson('/api/v1/billing/payments/00000000-0000-0000-0000-000000000001/refund', [
                'amount' => 100.00,
                'reason' => 'Test refund',
                'method' => 'bkash',
            ]);
        $response->assertStatus(403);
        $response->assertJson(['error' => 'Forbidden']);
    }

    public function test_reseller_agent_cannot_mikrotik_backup_returns_403(): void
    {
        // ResellerAgent does NOT have radius.coa
        $response = $this->withHeader('Authorization', 'Bearer '.$this->tokens['reselleragent'])
            ->postJson('/api/v1/network/mikrotik/backup', [
                'nas_identity' => 'test-nas',
            ]);
        $response->assertStatus(403);
        $response->assertJson(['error' => 'Forbidden']);
    }

    public function test_billing_clerk_cannot_provision_olt_returns_403(): void
    {
        // BillingClerk does NOT have config.push
        $response = $this->withHeader('Authorization', 'Bearer '.$this->tokens['billingclerk'])
            ->postJson('/api/v1/network/olts/00000000-0000-0000-0000-000000000001/provision', [
                'serial_number' => 'SN123456',
                'pon_port' => 'pon-1',
                'vlan_id' => 100,
            ]);
        $response->assertStatus(403);
        $response->assertJson(['error' => 'Forbidden']);
    }

    public function test_billing_auditor_cannot_reboot_cpe_returns_403(): void
    {
        // BillingAuditor does NOT have subscribers.update
        $response = $this->withHeader('Authorization', 'Bearer '.$this->tokens['billingauditor'])
            ->postJson('/api/v1/cpe/reboot', [
                'device_id' => 'TEST-CPE-001',
            ]);
        $response->assertStatus(403);
        $response->assertJson(['error' => 'Forbidden']);
    }

    public function test_billing_auditor_cannot_configure_wifi_returns_403(): void
    {
        // BillingAuditor does NOT have subscribers.update
        $response = $this->withHeader('Authorization', 'Bearer '.$this->tokens['billingauditor'])
            ->postJson('/api/v1/cpe/wifi', [
                'device_id' => 'TEST-CPE-001',
                'ssid' => 'Test-SSID',
                'password' => 'TestPass123',
            ]);
        $response->assertStatus(403);
        $response->assertJson(['error' => 'Forbidden']);
    }

    public function test_billing_auditor_cannot_provision_pppoe_returns_403(): void
    {
        // BillingAuditor does NOT have subscribers.update
        $response = $this->withHeader('Authorization', 'Bearer '.$this->tokens['billingauditor'])
            ->postJson('/api/v1/cpe/pppoe', [
                'device_id' => 'TEST-CPE-001',
                'username' => 'testuser',
                'password' => 'testpass',
                'vlan_id' => 100,
            ]);
        $response->assertStatus(403);
        $response->assertJson(['error' => 'Forbidden']);
    }

    public function test_billing_auditor_cannot_refund_payment_returns_403(): void
    {
        // BillingAuditor does NOT have payments.refund
        $response = $this->withHeader('Authorization', 'Bearer '.$this->tokens['billingauditor'])
            ->postJson('/api/v1/billing/payments/00000000-0000-0000-0000-000000000001/refund', [
                'amount' => 100.00,
                'reason' => 'Test refund',
                'method' => 'bkash',
            ]);
        $response->assertStatus(403);
        $response->assertJson(['error' => 'Forbidden']);
    }

    public function test_reseller_agent_cannot_suppress_alarms_returns_403(): void
    {
        // ResellerAgent does NOT have nas.manage
        $response = $this->withHeader('Authorization', 'Bearer '.$this->tokens['reselleragent'])
            ->postJson('/api/v1/cpe/alarms/suppress', [
                'parent_alarm_id' => 1,
                'child_alarm_ids' => [2],
            ]);
        $response->assertStatus(403);
        $response->assertJson(['error' => 'Forbidden']);
    }

    public function test_reseller_agent_cannot_resolve_alarm_returns_403(): void
    {
        // ResellerAgent does NOT have nas.manage
        $response = $this->withHeader('Authorization', 'Bearer '.$this->tokens['reselleragent'])
            ->postJson('/api/v1/cpe/alarms/1/resolve');
        $response->assertStatus(403);
        $response->assertJson(['error' => 'Forbidden']);
    }

    public function test_tenant_admin_cannot_topup_reseller_wallet_returns_403(): void
    {
        // Route is guarded by role:ResellerAgent; TenantAdmin is not ResellerAgent
        $response = $this->withHeader('Authorization', 'Bearer '.$this->tokens['tenantadmin'])
            ->postJson('/api/v1/reseller/wallets/00000000-0000-0000-0000-000000000001/topup', [
                'amount_bdt' => 1000.00,
                'reference_id' => 'REF-001',
            ]);
        $response->assertStatus(403);
        $response->assertJson(['error' => 'Forbidden']);
    }

    public function test_noc_engineer_cannot_activate_reseller_wallet_returns_403(): void
    {
        // Route is guarded by role:ResellerAgent; NocEngineer is not ResellerAgent
        $response = $this->withHeader('Authorization', 'Bearer '.$this->tokens['nocengineer'])
            ->postJson('/api/v1/reseller/wallets/00000000-0000-0000-0000-000000000001/activate', [
                'plan_amount_bdt' => 500.00,
                'subscriber_id' => '00000000-0000-0000-0000-000000000001',
            ]);
        $response->assertStatus(403);
        $response->assertJson(['error' => 'Forbidden']);
    }

    public function test_billing_clerk_cannot_mikrotik_backup_returns_403(): void
    {
        // BillingClerk does NOT have radius.coa
        $response = $this->withHeader('Authorization', 'Bearer '.$this->tokens['billingclerk'])
            ->postJson('/api/v1/network/mikrotik/backup', [
                'nas_identity' => 'test-nas',
            ]);
        $response->assertStatus(403);
        $response->assertJson(['error' => 'Forbidden']);
    }

    /* ------------------------------------------------------------------ */
    /* Authorized role passes auth/RBAC (not 401/403) in mock mode */
    /* ------------------------------------------------------------------ */

    public function test_superadmin_can_void_invoice_in_mock_mode(): void
    {
        $response = $this->withHeader('Authorization', 'Bearer '.$this->tokens['superadmin'])
            ->postJson('/api/v1/billing/invoices/00000000-0000-0000-0000-000000000001/void', [
                'reason' => 'Test void',
            ]);
        $this->assertNotIn([401, 403], $response->status(),
            'SuperAdmin auth/RBAC should pass (not 401/403), got '.$response->status());
    }

    public function test_billing_clerk_can_void_invoice_in_mock_mode(): void
    {
        // BillingClerk HAS invoices.settle permission
        $response = $this->withHeader('Authorization', 'Bearer '.$this->tokens['billingclerk'])
            ->postJson('/api/v1/billing/invoices/00000000-0000-0000-0000-000000000001/void', [
                'reason' => 'Test void',
            ]);
        $this->assertNotIn([401, 403], $response->status(),
            'BillingClerk invoices.settle should pass (not 401/403), got '.$response->status());
    }

    public function test_billing_clerk_can_refund_payment_in_mock_mode(): void
    {
        // BillingClerk HAS payments.refund permission
        $response = $this->withHeader('Authorization', 'Bearer '.$this->tokens['billingclerk'])
            ->postJson('/api/v1/payments/00000000-0000-0000-0000-000000000001/refund', [
                'amount' => 100.00,
                'reason' => 'Test refund',
                'method' => 'bkash',
            ]);
        $this->assertNotIn([401, 403], $response->status(),
            'BillingClerk payments.refund should pass (not 401/403), got '.$response->status());
    }

    public function test_noc_engineer_can_mikrotik_backup_in_mock_mode(): void
    {
        // NocEngineer HAS radius.coa permission
        $response = $this->withHeader('Authorization', 'Bearer '.$this->tokens['nocengineer'])
            ->postJson('/api/v1/network/mikrotik/backup', [
                'nas_identity' => 'test-nas',
            ]);
        $this->assertNotIn([401, 403], $response->status(),
            'NocEngineer radius.coa should pass (not 401/403), got '.$response->status());
    }

    public function test_tenant_admin_can_provision_olt_in_mock_mode(): void
    {
        // TenantAdmin HAS config.push permission
        $response = $this->withHeader('Authorization', 'Bearer '.$this->tokens['tenantadmin'])
            ->postJson('/api/v1/network/olts/00000000-0000-0000-0000-000000000001/provision', [
                'serial_number' => 'SN123456',
                'pon_port' => 'pon-1',
                'vlan_id' => 100,
            ]);
        $this->assertNotIn([401, 403], $response->status(),
            'TenantAdmin config.push should pass (not 401/403), got '.$response->status());
    }

    public function test_tenant_admin_can_reboot_cpe_in_mock_mode(): void
    {
        // TenantAdmin HAS subscribers.update permission
        $response = $this->withHeader('Authorization', 'Bearer '.$this->tokens['tenantadmin'])
            ->postJson('/api/v1/cpe/reboot', [
                'device_id' => 'TEST-CPE-001',
            ]);
        $this->assertNotIn([401, 403], $response->status(),
            'TenantAdmin subscribers.update should pass (not 401/403), got '.$response->status());
    }

    public function test_tenant_admin_can_configure_wifi_in_mock_mode(): void
    {
        // TenantAdmin HAS subscribers.update permission
        $response = $this->withHeader('Authorization', 'Bearer '.$this->tokens['tenantadmin'])
            ->postJson('/api/v1/cpe/wifi', [
                'device_id' => 'TEST-CPE-001',
                'ssid' => 'Test-SSID',
                'password' => 'TestPass123',
            ]);
        $this->assertNotIn([401, 403], $response->status(),
            'TenantAdmin subscribers.update should pass (not 401/403), got '.$response->status());
    }

    public function test_tenant_admin_can_provision_pppoe_in_mock_mode(): void
    {
        // TenantAdmin HAS subscribers.update permission
        $response = $this->withHeader('Authorization', 'Bearer '.$this->tokens['tenantadmin'])
            ->postJson('/api/v1/cpe/pppoe', [
                'device_id' => 'TEST-CPE-001',
                'username' => 'testuser',
                'password' => 'testpass',
                'vlan_id' => 100,
            ]);
        $this->assertNotIn([401, 403], $response->status(),
            'TenantAdmin subscribers.update should pass (not 401/403), got '.$response->status());
    }

    public function test_tenant_admin_can_suppress_alarms_in_mock_mode(): void
    {
        // TenantAdmin HAS nas.manage permission
        $response = $this->withHeader('Authorization', 'Bearer '.$this->tokens['tenantadmin'])
            ->postJson('/api/v1/cpe/alarms/suppress', [
                'parent_alarm_id' => 1,
                'child_alarm_ids' => [2],
            ]);
        $this->assertNotIn([401, 403], $response->status(),
            'TenantAdmin nas.manage should pass (not 401/403), got '.$response->status());
    }

    public function test_tenant_admin_can_resolve_alarm_in_mock_mode(): void
    {
        // TenantAdmin HAS nas.manage permission
        $response = $this->withHeader('Authorization', 'Bearer '.$this->tokens['tenantadmin'])
            ->postJson('/api/v1/cpe/alarms/1/resolve');
        $this->assertNotIn([401, 403], $response->status(),
            'TenantAdmin nas.manage should pass (not 401/403), got '.$response->status());
    }

    public function test_reseller_agent_can_topup_reseller_wallet_in_mock_mode(): void
    {
        // ResellerAgent matches role:ResellerAgent AND HAS invoices.create
        $response = $this->withHeader('Authorization', 'Bearer '.$this->tokens['reselleragent'])
            ->postJson('/api/v1/reseller/wallets/00000000-0000-0000-0000-000000000001/topup', [
                'amount_bdt' => 1000.00,
                'reference_id' => 'REF-001',
            ]);
        $this->assertNotIn([401, 403], $response->status(),
            'ResellerAgent wallet topup should pass (not 401/403), got '.$response->status());
    }

    public function test_reseller_agent_can_activate_reseller_wallet_in_mock_mode(): void
    {
        // ResellerAgent matches role:ResellerAgent AND HAS invoices.create
        $response = $this->withHeader('Authorization', 'Bearer '.$this->tokens['reselleragent'])
            ->postJson('/api/v1/reseller/wallets/00000000-0000-0000-0000-000000000001/activate', [
                'plan_amount_bdt' => 500.00,
                'subscriber_id' => '00000000-0000-0000-0000-000000000001',
            ]);
        $this->assertNotIn([401, 403], $response->status(),
            'ResellerAgent wallet activate should pass (not 401/403), got '.$response->status());
    }

    public function test_reseller_agent_can_self_care_signup_in_mock_mode(): void
    {
        // ResellerAgent HAS subscribers.create permission
        $response = $this->withHeader('Authorization', 'Bearer '.$this->tokens['reselleragent'])
            ->postJson('/api/v1/self-care/signup', [
                'username' => 'testuser',
                'password' => 'TestPass2026!',
                'tariff_id' => 1,
            ]);
        $this->assertNotIn([401, 403], $response->status(),
            'ResellerAgent subscribers.create should pass (not 401/403), got '.$response->status());
    }

    public function test_tenant_admin_can_apply_promotion_in_mock_mode(): void
    {
        // TenantAdmin HAS subscribers.view permission
        $response = $this->withHeader('Authorization', 'Bearer '.$this->tokens['tenantadmin'])
            ->postJson('/api/v1/self-care/promotions/apply', [
                'promo_code' => 'SUMMER2026',
                'plan_amount_bdt' => 500.00,
            ]);
        $this->assertNotIn([401, 403], $response->status(),
            'TenantAdmin subscribers.view should pass (not 401/403), got '.$response->status());
    }

    /* ------------------------------------------------------------------ */
    /* MIKROTIK_MOCK_MODE enforcement */
    /* ------------------------------------------------------------------ */

    public function test_mikrotik_mock_mode_is_true_in_test_environment(): void
    {
        $this->assertTrue(config('mikrotik.mock', false), 'MIKROTIK_MOCK_MODE must be true in tests');
        $this->assertTrue(config('network.dry_run', false), 'network.dry_run must be true in tests');
    }

    public function test_invalid_token_returns_401(): void
    {
        $response = $this->withHeader('Authorization', 'Bearer invalid_token_12345')
            ->postJson('/api/v1/billing/invoices/00000000-0000-0000-0000-000000000001/void', [
                'reason' => 'Test void',
            ]);
        $response->assertStatus(401);
        $response->assertJson(['error' => 'Unauthenticated']);
    }

    /**
     * Assert that a status code is NOT in the given array.
     * PHPUnit 11 does not have assertNotIn for scalar values in this way,
     * so we implement it inline.
     */
    private function assertNotIn(array $needles, int $haystack, string $message = ''): void
    {
        $this->assertFalse(
            in_array($haystack, $needles, true),
            $message
        );
    }
}
