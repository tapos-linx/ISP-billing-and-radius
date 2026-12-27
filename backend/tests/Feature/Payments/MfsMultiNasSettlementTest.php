<?php

declare(strict_types=1);

namespace Tests\Feature\Payments;

use App\Jobs\SendRadiusCoaJob;
use App\Models\LedgerAccount;
use App\Models\PaymentGatewayConfig;
use App\Services\Tenant\PostgresTenantGuc;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class MfsMultiNasSettlementTest extends TestCase
{
    use DatabaseTransactions;

    /** @return array<string, array{bool}> */
    public static function sessions(): array
    {
        return ['active on second NAS' => [true], 'no active session' => [false]];
    }

    #[DataProvider('sessions')]
    public function test_settlement_only_disconnects_the_active_session(bool $active): void
    {
        Queue::fake([SendRadiusCoaJob::class]);
        $tenantId = random_int(810000, 819999);
        $subscriberId = (string) Str::uuid();
        $invoiceId = (string) Str::uuid();
        $username = 'multi_'.Str::random(12);
        $gateway = 'bkash';
        $secret = Str::random(40);
        PostgresTenantGuc::set($tenantId);

        DB::table('tenants')->insert([
            'id' => $tenantId,
            'name' => "MULTINAS {$gateway} Tenant {$tenantId}",
            'slug' => "multinas-{$gateway}-{$tenantId}-".Str::lower(Str::random(4)),
            'type' => 'reseller',
            'status' => 'active',
            'bandwidth_quota_mbps' => 1000,
            'timezone' => 'Asia/Dhaka',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        PaymentGatewayConfig::withoutGlobalScopes()->create([
            'tenant_id' => $tenantId,
            'provider' => $gateway,
            'is_active' => true,
            'is_sandbox' => true,
            'credentials' => ['app_key' => 'test_app_key'],
            'webhook_secret_encrypted' => $secret,
        ]);

        PostgresTenantGuc::set($tenantId);
        foreach ([
            ['code' => LedgerAccount::CODE_CASH_MFS_CLEARING, 'name' => 'Cash & MFS Clearing', 'type' => 'asset', 'normal_balance' => 'debit'],
            ['code' => LedgerAccount::CODE_ACCOUNTS_RECEIVABLE, 'name' => 'Accounts Receivable', 'type' => 'asset', 'normal_balance' => 'debit'],
            ['code' => LedgerAccount::CODE_NBR_VAT_OUTPUT_TAX, 'name' => 'NBR VAT Output Tax Payable (5%)', 'type' => 'liability', 'normal_balance' => 'credit'],
            ['code' => LedgerAccount::CODE_BROADBAND_REVENUE, 'name' => 'Broadband Internet Service Revenue', 'type' => 'revenue', 'normal_balance' => 'credit'],
        ] as $account) {
            LedgerAccount::updateOrInsert(
                ['tenant_id' => $tenantId, 'code' => $account['code']],
                array_merge($account, ['tenant_id' => $tenantId, 'is_active' => true])
            );
        }

        DB::table('subscribers')->insert([
            'subscriber_id' => $subscriberId,
            'tenant_id' => $tenantId,
            'username' => $username,
            'status' => 'expired',
            'bandwidth_profile' => '20M/20M',
            'expires_at' => now()->subDays(2),
            'created_at' => now()->subMonth(),
        ]);

        DB::table('radcheck')->insert([
            'subscriber_id' => $subscriberId,
            'username' => $username,
            'attribute' => 'SSHA-Password',
            'op' => ':=',
            'value' => '{SSHA}'.base64_encode(random_bytes(24)),
            'tenant_id' => $tenantId,
        ]);

        $bin = 'BIN-MN-'.substr(str_replace('-', '', (string) Str::uuid()), 0, 12);

        DB::table('invoices')->insert([
            'invoice_id' => $invoiceId,
            'subscriber_id' => $subscriberId,
            'tenant_id' => $tenantId,
            'subtotal_bdt' => '1000.00',
            'vat_rate_percent' => '5.00',
            'vat_amount_bdt' => '50.00',
            'total_bdt' => '1050.00',
            'amount_bdt' => '1050.00',
            'status' => 'unpaid',
            'isp_bin_number' => $bin,
            'mushak_6_3_number' => 'MUSHAK-MN-'.substr($bin, -8),
            'customer_bin_nid' => 'NID-19901234567890',
            'due_date' => now()->subDays(2),
            'paid_at' => null,
            'created_at' => now()->subDays(5),
        ]);

        $device = ['tenant_id' => $tenantId, 'secret' => Str::random()];
        DB::table('nas')->insert($device + ['nasname' => '192.0.2.221']);
        $second = DB::table('nas')->insertGetId($device + ['nasname' => '192.0.2.222']);
        foreach ([1, 2] as $index) {
            DB::table('radacct')->insert([
                'tenant_id' => $tenantId,
                'subscriber_id' => $subscriberId,
                'username' => $username,
                'nasipaddress' => '192.0.2.22'.$index,
                'acctsessionid' => 'session-'.$index,
                'acctuniqueid' => Str::random(24),
                'acctstoptime' => $active && $index === 2 ? null : now(),
            ]);
        }

        Log::spy();
        $body = json_encode([
            'trx_id' => 'MULTI_'.Str::random(16),
            'subscriber_id' => $subscriberId,
            'invoice_id' => $invoiceId,
            'amount_bdt' => '1050.00',
        ], JSON_THROW_ON_ERROR);
        $this->call('POST', '/api/v1/webhooks/bkash', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_WEBHOOK_TIMESTAMP' => (string) time(),
            'HTTP_X_WEBHOOK_NONCE' => Str::random(32),
            'HTTP_X_WEBHOOK_SIGNATURE' => hash_hmac('sha256', $body, $secret),
        ], $body)->assertStatus(202)->assertJson(['status' => 'accepted']);

        PostgresTenantGuc::set($tenantId);
        $this->assertSame('paid', DB::table('invoices')->where('tenant_id', $tenantId)
            ->where('invoice_id', $invoiceId)->value('status'));

        if ($active) {
            Queue::assertPushed(SendRadiusCoaJob::class, 1);
            Queue::assertPushed(SendRadiusCoaJob::class, fn (SendRadiusCoaJob $job) => $job->tenantId === $tenantId
                && $job->subscriberId === $subscriberId && $job->nasId === $second
                && $job->acctSessionId === 'session-2' && $job->action === SendRadiusCoaJob::ACTION_DISCONNECT);
        } else {
            Queue::assertNotPushed(SendRadiusCoaJob::class);
            Log::shouldHaveReceived('warning')->withArgs(
                fn (string $event, array $data) => $event === 'unresolved_session'
                    && $data['invoice_id'] === $invoiceId && $data['reconciliation_required']
            )->once();
        }
    }
}
