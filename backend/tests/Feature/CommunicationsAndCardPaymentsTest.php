<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\ProcessAutoPayJob;
use App\Jobs\RestoreSubscriberOnPaymentJob;
use App\Jobs\SendSmsNotificationJob;
use App\Mail\InvoiceGeneratedMail;
use App\Models\Invoice;
use App\Models\PaymentGatewayConfig;
use App\Models\PaymentToken;
use App\Models\Subscriber;
use App\Services\Audit\BillingAuditService;
use App\Services\Ledger\DoubleEntryLedgerService;
use App\Services\Pdf\PdfInvoiceService;
use App\Services\Radius\RadiusCoaService;
use App\Services\Radius\RadiusSyncService;
use App\Services\Rbac\RbacService;
use App\Services\Sms\MockSmsDriver;
use App\Services\Sms\SmsDeliveryService;
use App\Services\Tenant\PostgresTenantGuc;
use App\Services\Tenant\TenantContext;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\AuthenticatesApiUsers;
use Tests\TestCase;

/**
 * P0-2, P0-3, P0-7, P0-8: Transactional Email, SMS Gateway, Card Payments & Auto-Pay Tests
 */
class CommunicationsAndCardPaymentsTest extends TestCase
{
    use AuthenticatesApiUsers;

    protected function setUp(): void
    {
        parent::setUp();

        // /api/v1/payments/card/initiate requires a Bearer API token; SuperAdmin
        // passes both auth.token and every permission middleware. The IPN /
        // webhook routes are public gateway callbacks and ignore the header.
        $this->withHeaders($this->apiAuthHeaders(RbacService::ROLE_SUPER_ADMIN));
    }

    public function test_mushak_6_3_pdf_generation_and_email_rendering(): void
    {
        $subId = (string) Str::uuid();
        $invId = (string) Str::uuid();

        $subscriber = Subscriber::withoutGlobalScopes()->create([
            'subscriber_id' => $subId,
            'tenant_id' => 1,
            'username' => 'test_taxpayer_'.time(),
            'bandwidth_profile' => '20M/20M',
            'status' => 'active',
            'expires_at' => Carbon::now()->addDays(30),
            'created_at' => Carbon::now(),
        ]);

        $invoice = Invoice::withoutGlobalScopes()->create([
            'invoice_id' => $invId,
            'tenant_id' => 1,
            'subscriber_id' => $subId,
            'amount_bdt' => 1050.00,
            'subtotal_bdt' => 1000.00,
            'vat_rate_percent' => 5.00,
            'vat_amount_bdt' => 50.00,
            'total_bdt' => 1050.00,
            'status' => 'unpaid',
            'due_date' => Carbon::now()->addDays(5),
            'mushak_6_3_number' => 'MUSHAK-6.3-TEST-'.strtoupper(Str::random(6)),
            'created_at' => Carbon::now(),
        ]);

        $pdfService = new PdfInvoiceService;
        $html = $pdfService->renderMushak63Html($invoice);

        $this->assertStringContainsString('TAX INVOICE (MUSHAK-6.3)', $html);
        $this->assertStringContainsString('Tapos Linx Carrier ISP Ltd.', $html);
        $this->assertStringContainsString('001234567-0101', $html);
        $this->assertStringContainsString('1,050.00', $html);

        $pdfBytes = $pdfService->generatePdf($invoice);
        $this->assertNotEmpty($pdfBytes);
        $this->assertStringStartsWith('%PDF-', $pdfBytes);

        // Verify Mail attachments
        $mail = new InvoiceGeneratedMail($invoice);
        $attachments = $mail->attachments();
        $this->assertCount(1, $attachments);
    }

    public function test_sms_gateway_and_notification_job(): void
    {
        MockSmsDriver::reset();
        $smsService = new SmsDeliveryService(new MockSmsDriver);

        $delivery1 = $smsService->send(null, '01711223344', 'OTP: 852963', 'OTP');
        $this->assertEquals('sent', $delivery1->status);
        $this->assertCount(1, MockSmsDriver::$sentMessages);

        $delivery2 = $smsService->send(null, '01811223344', 'Payment confirmed: 1500.00 BDT. TRX: TRX-TEST-999', 'AUTOPAY_SUCCESS');
        $this->assertEquals('sent', $delivery2->status);
        $this->assertCount(2, MockSmsDriver::$sentMessages);

        // Test Job
        $job = new SendSmsNotificationJob('01911223344', 'Test queue message');
        $job->handle($smsService);
        $this->assertCount(3, MockSmsDriver::$sentMessages);
    }

    /**
     * The hardened IPN route (/api/v1/sslcommerz/ipn) requires a valid
     * verify_sign HMAC plus replay-protection headers.
     */
    private string $sslCommerzWebhookSecret = 'sslcommerz_test_secret_2026';

    private function signSslCommerzPayload(array $payload): array
    {
        $payload['verify_sign'] = hash_hmac(
            'sha256',
            json_encode($payload, JSON_THROW_ON_ERROR),
            $this->sslCommerzWebhookSecret
        );

        return $payload;
    }

    private function webhookReplayHeaders(): array
    {
        return [
            'X-Webhook-Timestamp' => (string) time(),
            'X-Webhook-Nonce' => 'nonce_'.bin2hex(random_bytes(8)),
        ];
    }

    public function test_sslcommerz_payment_initiation_and_ipn_settlement(): void
    {
        DB::transaction(function (): void {
            PostgresTenantGuc::set(1);
            PaymentGatewayConfig::withoutGlobalScopes()->updateOrCreate(
                ['tenant_id' => 1, 'provider' => 'sslcommerz'],
                [
                    'is_active' => true,
                    'is_sandbox' => true,
                    'credentials' => ['store_id' => 'comm_card_ssl_store'],
                    'webhook_secret_encrypted' => $this->sslCommerzWebhookSecret,
                ],
            );
        });
        // Settlement dispatch runs on the sync queue in tests; assert on the
        // controller's own DB effects instead of executing the unblock job.
        Queue::fake([RestoreSubscriberOnPaymentJob::class]);
        $subId = (string) Str::uuid();
        $invId = (string) Str::uuid();

        Subscriber::withoutGlobalScopes()->create([
            'subscriber_id' => $subId,
            'tenant_id' => 1,
            'username' => 'sslcommerz_sub_'.time(),
            'bandwidth_profile' => '20M/20M',
            'status' => 'expired',
            'expires_at' => Carbon::now()->subDays(2),
            'created_at' => Carbon::now(),
        ]);

        Invoice::withoutGlobalScopes()->create([
            'invoice_id' => $invId,
            'tenant_id' => 1,
            'subscriber_id' => $subId,
            'amount_bdt' => 800.00,
            'subtotal_bdt' => 761.90,
            'vat_rate_percent' => 5.00,
            'vat_amount_bdt' => 38.10,
            'total_bdt' => 800.00,
            'status' => 'unpaid',
            'due_date' => Carbon::now()->addDays(3),
            'mushak_6_3_number' => 'MUSHAK-SSLC-'.strtoupper(Str::random(6)),
            'created_at' => Carbon::now(),
        ]);

        // 1. Initiate
        $initResponse = $this->postJson('/api/v1/payments/card/initiate', [
            'invoice_id' => $invId,
            'gateway' => 'sslcommerz',
        ]);

        $initResponse->assertStatus(200)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.gateway', 'sslcommerz');

        // 2. IPN Webhook (public callback route, signed + replay-protected)
        $tranId = 'SSLC_TEST_'.time().'_'.Str::random(6);
        $ipnPayload = $this->signSslCommerzPayload([
            'tran_id' => $tranId,
            'val_id' => 'VAL_'.time(),
            'amount' => 800.00,
            'status' => 'VALIDATED',
            'value_a' => $invId,
            'value_b' => $subId,
        ]);

        app(TenantContext::class)->setTenantId(1);
        $ipnResponse = $this->postJson('/api/v1/sslcommerz/ipn', $ipnPayload, $this->webhookReplayHeaders());
        $ipnResponse->assertStatus(200)
            ->assertJsonPath('status', 'success');

        // Verify settled in DB
        PostgresTenantGuc::set(1);
        $invoice = Invoice::withoutGlobalScopes()->where('invoice_id', $invId)->firstOrFail();
        $this->assertEquals('paid', $invoice->status);

        $sub = Subscriber::withoutGlobalScopes()->where('subscriber_id', $subId)->firstOrFail();
        $this->assertEquals('active', $sub->status);
        $this->assertTrue($sub->expires_at !== null && $sub->expires_at->isFuture());

        // 3. Test Redis SETNX replay idempotency (fresh nonce, same tran_id)
        $dupResponse = $this->postJson('/api/v1/sslcommerz/ipn', $ipnPayload, $this->webhookReplayHeaders());
        $dupResponse->assertStatus(409)
            ->assertJsonPath('status', 'duplicate_ignored');
    }

    public function test_stripe_payment_initiation_and_webhook(): void
    {
        $subId = (string) Str::uuid();
        $invId = (string) Str::uuid();

        Subscriber::withoutGlobalScopes()->create([
            'subscriber_id' => $subId,
            'tenant_id' => 1,
            'username' => 'stripe_sub_'.time(),
            'bandwidth_profile' => '25M/25M',
            'status' => 'expired',
            'expires_at' => Carbon::now()->subDays(1),
            'created_at' => Carbon::now(),
        ]);

        // Seed a valid RADIUS credential so the fail-closed Stripe settlement sync can proceed.
        DB::table('radcheck')->insert([
            'subscriber_id' => $subId,
            'username' => 'stripe_sub_'.time(),
            'attribute' => 'Cleartext-Password',
            'op' => ':=',
            'value' => 'StripePass@2026',
            'tenant_id' => 1,
        ]);

        Invoice::withoutGlobalScopes()->create([
            'invoice_id' => $invId,
            'tenant_id' => 1,
            'subscriber_id' => $subId,
            'amount_bdt' => 1200.00,
            'subtotal_bdt' => 1142.86,
            'vat_rate_percent' => 5.00,
            'vat_amount_bdt' => 57.14,
            'total_bdt' => 1200.00,
            'status' => 'unpaid',
            'due_date' => Carbon::now()->addDays(3),
            'mushak_6_3_number' => 'MUSHAK-STRIPE-'.strtoupper(Str::random(6)),
            'created_at' => Carbon::now(),
        ]);

        // 1. Initiate
        $initResponse = $this->postJson('/api/v1/payments/card/initiate', [
            'invoice_id' => $invId,
            'gateway' => 'stripe',
        ]);

        $initResponse->assertStatus(200)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.gateway', 'stripe');

        // 2. Webhook (public callback route)
        $eventId = 'evt_test_'.time().'_'.Str::random(6);
        $webhookPayload = [
            'id' => $eventId,
            'type' => 'checkout.session.completed',
            'data' => [
                'object' => [
                    'id' => 'cs_test_'.time(),
                    'payment_intent' => 'pi_test_'.time(),
                    'amount_total' => 120000, // 1200.00 BDT in paisa
                    'metadata' => [
                        'invoice_id' => $invId,
                        'subscriber_id' => $subId,
                    ],
                ],
            ],
        ];

        app(TenantContext::class)->setTenantId(1);
        $webhookResponse = $this->postJson('/api/v1/stripe/webhook', $webhookPayload);
        $webhookResponse->assertStatus(200)
            ->assertJsonPath('status', 'success');

        // Verify settled in DB
        PostgresTenantGuc::set(1);
        $invoice = Invoice::withoutGlobalScopes()->where('invoice_id', $invId)->firstOrFail();
        $this->assertEquals('paid', $invoice->status);

        // 3. Test duplicate idempotency
        app(TenantContext::class)->setTenantId(1);
        $dupResponse = $this->postJson('/api/v1/stripe/webhook', $webhookPayload);
        $dupResponse->assertStatus(409)
            ->assertJsonPath('status', 'duplicate_ignored');
    }

    public function test_autopay_job_processing_and_card_token(): void
    {
        $subId = (string) Str::uuid();
        $invId = (string) Str::uuid();

        $subscriber = Subscriber::withoutGlobalScopes()->create([
            'subscriber_id' => $subId,
            'tenant_id' => 1,
            'username' => 'autopay_sub_'.time(),
            'bandwidth_profile' => '20M/20M',
            'status' => 'active',
            'auto_pay_enabled' => true,
            'expires_at' => Carbon::now()->subHour(),
            'created_at' => Carbon::now(),
        ]);

        // Seed a valid RADIUS credential so the fail-closed Auto-Pay sync can proceed.
        DB::table('radcheck')->insert([
            'subscriber_id' => $subId,
            'username' => 'autopay_sub_'.time(),
            'attribute' => 'Cleartext-Password',
            'op' => ':=',
            'value' => 'AutopayPass@2026',
            'tenant_id' => 1,
        ]);

        $invoice = Invoice::withoutGlobalScopes()->create([
            'invoice_id' => $invId,
            'tenant_id' => 1,
            'subscriber_id' => $subId,
            'amount_bdt' => 1000.00,
            'subtotal_bdt' => 952.38,
            'vat_rate_percent' => 5.00,
            'vat_amount_bdt' => 47.62,
            'total_bdt' => 1000.00,
            'status' => 'unpaid',
            'due_date' => Carbon::now()->subMinute(),
            'mushak_6_3_number' => 'MUSHAK-AUTOPAY-'.strtoupper(Str::random(6)),
            'created_at' => Carbon::now(),
        ]);

        $token = PaymentToken::withoutGlobalScopes()->create([
            'token_id' => (string) Str::uuid(),
            'tenant_id' => 1,
            'subscriber_id' => $subId,
            'gateway' => 'stripe',
            'customer_token' => 'cus_test_'.time(),
            'payment_method_token' => 'pm_card_visa',
            'card_brand' => 'visa',
            'card_last4' => '4242',
            'exp_month' => 12,
            'exp_year' => 2028,
            'is_default' => true,
            'status' => 'active',
            'retry_count' => 0,
        ]);

        $job = new ProcessAutoPayJob;
        $result = $job->handle(
            app(DoubleEntryLedgerService::class),
            app(RadiusSyncService::class),
            app(RadiusCoaService::class),
            app(BillingAuditService::class),
            new SmsDeliveryService(new MockSmsDriver)
        );

        $this->assertGreaterThanOrEqual(1, $result['processed']);
        $this->assertGreaterThanOrEqual(1, $result['succeeded']);

        PostgresTenantGuc::set(1);
        $invoice->refresh();
        $this->assertEquals('paid', $invoice->status);

        $token->refresh();
        $this->assertEquals(0, $token->retry_count);
    }

    public function test_autopay_preserves_existing_ssha_password_credential_byte_for_byte(): void
    {
        $subId = (string) Str::uuid();
        $invId = (string) Str::uuid();
        $username = 'autopay_ssha_'.Str::lower(Str::random(8));
        $salt = random_bytes(8);
        $existingSsha = '{SSHA}'.base64_encode(sha1('ExistingSshaPass@2026'.$salt, true).$salt);

        Subscriber::withoutGlobalScopes()->create([
            'subscriber_id' => $subId,
            'tenant_id' => 1,
            'username' => $username,
            'bandwidth_profile' => '50M/50M',
            'status' => 'suspended',
            'auto_pay_enabled' => true,
            'expires_at' => Carbon::now()->subHour(),
            'created_at' => Carbon::now(),
        ]);

        PostgresTenantGuc::set(1);
        DB::table('radcheck')->insert([
            'subscriber_id' => $subId,
            'username' => $username,
            'attribute' => 'SSHA-Password',
            'op' => ':=',
            'value' => $existingSsha,
            'tenant_id' => 1,
        ]);
        DB::table('radreply')->insert([
            'subscriber_id' => $subId,
            'username' => $username,
            'attribute' => 'Framed-Pool',
            'op' => ':=',
            'value' => 'walled_garden_pool',
            'tenant_id' => 1,
        ]);

        $invoice = Invoice::withoutGlobalScopes()->create([
            'invoice_id' => $invId,
            'tenant_id' => 1,
            'subscriber_id' => $subId,
            'amount_bdt' => 1500.00,
            'subtotal_bdt' => 1428.57,
            'vat_rate_percent' => 5.00,
            'vat_amount_bdt' => 71.43,
            'total_bdt' => 1500.00,
            'status' => 'unpaid',
            'due_date' => Carbon::now()->subMinute(),
            'mushak_6_3_number' => 'MUSHAK-SSHA-'.strtoupper(Str::random(6)),
            'created_at' => Carbon::now(),
        ]);

        PaymentToken::withoutGlobalScopes()->create([
            'token_id' => (string) Str::uuid(),
            'tenant_id' => 1,
            'subscriber_id' => $subId,
            'gateway' => 'stripe',
            'customer_token' => 'cus_ssha_'.Str::random(8),
            'payment_method_token' => 'pm_card_visa',
            'card_brand' => 'visa',
            'card_last4' => '4242',
            'exp_month' => 12,
            'exp_year' => 2028,
            'is_default' => true,
            'status' => 'active',
            'retry_count' => 0,
        ]);

        $result = (new ProcessAutoPayJob)->handle(
            app(DoubleEntryLedgerService::class),
            app(RadiusSyncService::class),
            app(RadiusCoaService::class),
            app(BillingAuditService::class),
            new SmsDeliveryService(new MockSmsDriver)
        );

        $this->assertGreaterThanOrEqual(1, $result['processed']);
        $this->assertGreaterThanOrEqual(1, $result['succeeded']);

        PostgresTenantGuc::set(1);
        $this->assertSame('paid', $invoice->fresh()?->status);
        $this->assertSame(
            'active',
            Subscriber::withoutGlobalScopes()->where('subscriber_id', $subId)->value('status')
        );
        $this->assertSame(
            $existingSsha,
            DB::table('radcheck')
                ->where('subscriber_id', $subId)
                ->where('attribute', 'SSHA-Password')
                ->value('value')
        );
        $this->assertSame(
            0,
            DB::table('radcheck')
                ->where('subscriber_id', $subId)
                ->where('attribute', 'Cleartext-Password')
                ->count()
        );
        $this->assertSame(
            'pppoe_active_pool',
            DB::table('radreply')
                ->where('subscriber_id', $subId)
                ->where('attribute', 'Framed-Pool')
                ->value('value')
        );
    }

    public function test_autopay_fails_closed_when_no_radcheck_password_exists(): void
    {
        $subId = (string) Str::uuid();
        $invId = (string) Str::uuid();
        $username = 'autopay_nopw_'.Str::lower(Str::random(8));

        Subscriber::withoutGlobalScopes()->create([
            'subscriber_id' => $subId,
            'tenant_id' => 1,
            'username' => $username,
            'bandwidth_profile' => '20M/20M',
            'status' => 'suspended',
            'auto_pay_enabled' => true,
            'expires_at' => Carbon::now()->subHour(),
            'created_at' => Carbon::now(),
        ]);

        Invoice::withoutGlobalScopes()->create([
            'invoice_id' => $invId,
            'tenant_id' => 1,
            'subscriber_id' => $subId,
            'amount_bdt' => 1000.00,
            'subtotal_bdt' => 952.38,
            'vat_rate_percent' => 5.00,
            'vat_amount_bdt' => 47.62,
            'total_bdt' => 1000.00,
            'status' => 'unpaid',
            'due_date' => Carbon::now()->subMinute(),
            'mushak_6_3_number' => 'MUSHAK-NOPW-'.strtoupper(Str::random(6)),
            'created_at' => Carbon::now(),
        ]);

        PaymentToken::withoutGlobalScopes()->create([
            'token_id' => (string) Str::uuid(),
            'tenant_id' => 1,
            'subscriber_id' => $subId,
            'gateway' => 'stripe',
            'customer_token' => 'cus_nopw_'.Str::random(8),
            'payment_method_token' => 'pm_card_visa',
            'card_brand' => 'visa',
            'card_last4' => '4242',
            'exp_month' => 12,
            'exp_year' => 2028,
            'is_default' => true,
            'status' => 'active',
            'retry_count' => 0,
        ]);

        $result = (new ProcessAutoPayJob)->handle(
            app(DoubleEntryLedgerService::class),
            app(RadiusSyncService::class),
            app(RadiusCoaService::class),
            app(BillingAuditService::class),
            new SmsDeliveryService(new MockSmsDriver)
        );

        $this->assertGreaterThanOrEqual(1, $result['failed']);

        PostgresTenantGuc::set(1);
        $this->assertSame(0, DB::table('radcheck')->where('subscriber_id', $subId)->count());
        $this->assertSame(0, DB::table('payments')->where('invoice_id', $invId)->count());
        $this->assertSame('unpaid', Invoice::withoutGlobalScopes()->where('invoice_id', $invId)->value('status'));
    }
}
