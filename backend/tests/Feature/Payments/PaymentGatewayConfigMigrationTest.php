<?php

declare(strict_types=1);

namespace Tests\Feature\Payments;

use App\Models\PaymentGatewayConfig;
use App\Services\Tenant\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PaymentGatewayConfigMigrationTest extends TestCase
{
    public function test_payment_gateway_configs_schema_and_indexes_exist(): void
    {
        $migration = require database_path('migrations/2026_12_26_000001_create_payment_gateway_configs_table.php');
        $migration->up();

        $this->assertTrue(Schema::hasTable('payment_gateway_configs'));
        $this->assertTrue(Schema::hasColumns('payment_gateway_configs', [
            'id',
            'tenant_id',
            'provider',
            'is_active',
            'is_sandbox',
            'credentials',
            'webhook_secret_encrypted',
            'created_at',
            'updated_at',
        ]));

        $indexes = Schema::getIndexes('payment_gateway_configs');
        $uniqueTenantProvider = collect($indexes)->first(
            fn (array $idx): bool => ($idx['unique'] ?? false) === true
                && ($idx['columns'] ?? []) === ['tenant_id', 'provider']
        );
        $activeIndex = collect($indexes)->first(
            fn (array $idx): bool => ($idx['columns'] ?? []) === ['tenant_id', 'is_active']
        );

        $this->assertNotNull($uniqueTenantProvider, 'Missing unique (tenant_id, provider) index');
        $this->assertNotNull($activeIndex, 'Missing (tenant_id, is_active) index');
    }

    public function test_unique_tenant_provider_constraint_and_tenant_scoping(): void
    {
        $migration = require database_path('migrations/2026_12_26_000001_create_payment_gateway_configs_table.php');
        $migration->up();

        $tenantContext = app(TenantContext::class);
        $tenantA = 900101;
        $tenantB = 900102;

        DB::table('payment_gateway_configs')->whereIn('tenant_id', [$tenantA, $tenantB])->delete();

        try {
            $tenantContext->setSuperAdmin(false);
            $tenantContext->setTenantId($tenantA);
            $createdA = PaymentGatewayConfig::query()->create([
                'provider' => 'bkash',
                'is_active' => true,
                'is_sandbox' => true,
                'credentials' => ['app_key' => 'key-a', 'app_secret' => 'sec-a'],
                'webhook_secret_encrypted' => 'whsec-a',
            ]);

            $this->assertSame($tenantA, $createdA->tenant_id);

            $rawRow = DB::table('payment_gateway_configs')->where('id', $createdA->id)->first();
            $this->assertNotNull($rawRow);
            $this->assertNotSame('whsec-a', $rawRow->webhook_secret_encrypted);
            $this->assertStringNotContainsString('sec-a', (string) $rawRow->credentials);

            $tenantContext->setTenantId($tenantB);
            $this->assertCount(0, PaymentGatewayConfig::query()->where('provider', 'bkash')->get());

            PaymentGatewayConfig::query()->create([
                'provider' => 'bkash',
                'is_active' => false,
                'is_sandbox' => true,
                'credentials' => ['app_key' => 'key-b'],
                'webhook_secret_encrypted' => 'whsec-b',
            ]);

            $this->assertCount(1, PaymentGatewayConfig::query()->where('provider', 'bkash')->get());

            $this->expectException(QueryException::class);
            PaymentGatewayConfig::query()->create([
                'provider' => 'bkash',
                'is_active' => true,
                'is_sandbox' => false,
                'credentials' => ['app_key' => 'dup'],
                'webhook_secret_encrypted' => 'whsec-dup',
            ]);
        } finally {
            $tenantContext->setSuperAdmin(true);
            $tenantContext->setTenantId(null);
            DB::table('payment_gateway_configs')->whereIn('tenant_id', [$tenantA, $tenantB])->delete();
            $tenantContext->setSuperAdmin(false);
        }
    }
}
