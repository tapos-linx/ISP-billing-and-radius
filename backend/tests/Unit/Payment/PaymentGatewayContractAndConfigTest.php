<?php

declare(strict_types=1);

namespace Tests\Unit\Payment;

use App\Models\Concerns\BelongsToTenant;
use App\Models\PaymentGatewayConfig;
use App\Models\Scopes\TenantScope;
use App\Models\Tenant;
use App\Services\Payment\PaymentGatewayInterface;
use App\Services\Payment\SslCommerzGateway;
use App\Services\Payment\StripeGateway;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Http;
use ReflectionClass;
use Tests\TestCase;

class PaymentGatewayContractAndConfigTest extends TestCase
{
    public function test_interface_uses_exact_decimal_string_for_amount_bdt(): void
    {
        $reflection = new ReflectionClass(PaymentGatewayInterface::class);

        $verifyDoc = (string) $reflection->getMethod('verifyPayment')->getDocComment();
        $webhookDoc = (string) $reflection->getMethod('handleWebhook')->getDocComment();

        $this->assertStringContainsString('amount_bdt: string', $verifyDoc);
        $this->assertStringNotContainsString('amount_bdt: float', $verifyDoc);
        $this->assertStringContainsString('amount_bdt: ?string', $webhookDoc);
        $this->assertStringNotContainsString('amount_bdt: ?float', $webhookDoc);
    }

    public function test_sslcommerz_gateway_implements_interface_and_returns_decimal_string_amount(): void
    {
        $gateway = app(SslCommerzGateway::class);

        $this->assertInstanceOf(PaymentGatewayInterface::class, $gateway);

        config(['services.sslcommerz.mock' => true]);

        $missing = $gateway->verifyPayment(['tran_id' => 'SSLC-1', 'amount' => '250.5']);
        $this->assertFalse($missing['verified']);
        $this->assertIsString($missing['amount_bdt']);
        $this->assertSame('250.50', $missing['amount_bdt']);

        $mocked = $gateway->verifyPayment(['val_id' => 'VAL-123', 'tran_id' => 'SSLC-2', 'amount' => '1050.10']);
        $this->assertTrue($mocked['verified']);
        $this->assertIsString($mocked['amount_bdt']);
        $this->assertSame('1050.10', $mocked['amount_bdt']);
    }

    public function test_stripe_gateway_implements_interface_and_returns_decimal_string_amount(): void
    {
        $gateway = app(StripeGateway::class);

        $this->assertInstanceOf(PaymentGatewayInterface::class, $gateway);

        config(['services.stripe.mock' => true]);

        $missing = $gateway->verifyPayment([]);
        $this->assertFalse($missing['verified']);
        $this->assertIsString($missing['amount_bdt']);
        $this->assertSame('0.00', $missing['amount_bdt']);

        $mocked = $gateway->verifyPayment(['session_id' => 'cs_test_abc', 'amount' => '999.50']);
        $this->assertTrue($mocked['verified']);
        $this->assertIsString($mocked['amount_bdt']);
        $this->assertSame('999.50', $mocked['amount_bdt']);

        config(['services.stripe.mock' => false, 'services.stripe.secret' => 'sk_test_dummy']);
        Http::fake([
            'https://api.stripe.com/v1/checkout/sessions/cs_live_1' => Http::response([
                'payment_status' => 'paid',
                'payment_intent' => 'pi_live_1',
                'amount_total' => 105099,
            ], 200),
        ]);

        $live = $gateway->verifyPayment(['session_id' => 'cs_live_1']);
        $this->assertTrue($live['verified']);
        $this->assertIsString($live['amount_bdt']);
        $this->assertSame('1050.99', $live['amount_bdt']);
    }

    public function test_payment_gateway_config_model_casts_hidden_and_tenant_scoping(): void
    {
        $config = new PaymentGatewayConfig;

        $this->assertContains(BelongsToTenant::class, class_uses_recursive($config));
        $this->assertTrue($config->hasGlobalScope(TenantScope::class));

        $this->assertSame('payment_gateway_configs', $config->getTable());
        $this->assertSame('id', $config->getKeyName());
        $this->assertTrue($config->getIncrementing());
        $this->assertSame('int', $config->getKeyType());

        $this->assertSame(
            ['credentials', 'webhook_secret_encrypted'],
            $config->getHidden()
        );

        $casts = $config->getCasts();
        $this->assertSame('integer', $casts['tenant_id']);
        $this->assertSame('boolean', $casts['is_active']);
        $this->assertSame('boolean', $casts['is_sandbox']);
        $this->assertSame('encrypted:array', $casts['credentials']);
        $this->assertSame('encrypted', $casts['webhook_secret_encrypted']);

        $config->forceFill([
            'tenant_id' => '42',
            'provider' => 'bkash',
            'is_active' => 1,
            'is_sandbox' => 0,
            'credentials' => ['app_key' => 'secret-key'],
            'webhook_secret_encrypted' => 'whsec_test',
        ]);

        $this->assertSame(42, $config->tenant_id);
        $this->assertTrue($config->is_active);
        $this->assertFalse($config->is_sandbox);

        $serialized = $config->toArray();
        $this->assertArrayNotHasKey('credentials', $serialized);
        $this->assertArrayNotHasKey('webhook_secret_encrypted', $serialized);

        $relation = $config->tenant();
        $this->assertInstanceOf(BelongsTo::class, $relation);
        $this->assertSame(Tenant::class, $relation->getRelated()::class);
        $this->assertSame('tenant_id', $relation->getForeignKeyName());
    }
}
