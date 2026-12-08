<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use Tests\TestCase;

/**
 * P0-07: Required cryptographic keys are documented in .env.example.
 */
class CryptoEnvKeysTest extends TestCase
{
    public function test_env_example_documents_required_crypto_keys(): void
    {
        $example = file_get_contents(base_path('.env.example'));

        $this->assertStringContainsString('APP_KEY', $example, '.env.example must document APP_KEY');
        $this->assertStringContainsString('RADIUS_SECRET', $example, '.env.example must document RADIUS_SECRET');
        $this->assertStringContainsString('MFS_WEBHOOK_HMAC_KEY', $example, '.env.example must document MFS_WEBHOOK_HMAC_KEY');
        $this->assertStringContainsString('SSLCOMMERZ_IPN_SECRET', $example, '.env.example must document SSLCOMMERZ_IPN_SECRET');
        $this->assertStringContainsString('SESSION_ENCRYPT=true', $example, '.env.example must require SESSION_ENCRYPT=true');
    }
}
