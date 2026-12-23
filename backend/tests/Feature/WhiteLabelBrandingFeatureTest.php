<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Branding;
use App\Services\Rbac\RbacService;
use App\Services\Tenant\TenantContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Support\AuthenticatesApiUsers;
use Tests\TestCase;

/**
 * P1-20: White-label config (BrandingController / BrandingService).
 */
class WhiteLabelBrandingFeatureTest extends TestCase
{
    use AuthenticatesApiUsers;
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        app(TenantContext::class)->reset();
    }

    protected function tearDown(): void
    {
        app(TenantContext::class)->reset();
        parent::tearDown();
    }

    public function test_branding_returns_401_when_unauthenticated(): void
    {
        $this->getJson('/api/v1/branding')->assertStatus(401);
        $this->putJson('/api/v1/branding', ['company_name' => 'X'])->assertStatus(401);
    }

    public function test_branding_update_returns_422_for_invalid_color(): void
    {
        $headers = $this->apiAuthHeaders(RbacService::ROLE_TENANT_ADMIN, 1);

        $this->putJson('/api/v1/branding', [
            'primary_color' => 'not-a-color',
        ], $headers)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['primary_color']);
    }

    public function test_branding_update_returns_422_for_invalid_slug(): void
    {
        $headers = $this->apiAuthHeaders(RbacService::ROLE_TENANT_ADMIN, 1);

        $this->putJson('/api/v1/branding', [
            'company_slug' => 'bad slug!',
        ], $headers)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['company_slug']);
    }

    public function test_branding_happy_path_show_and_update(): void
    {
        $headers = $this->apiAuthHeaders(RbacService::ROLE_TENANT_ADMIN, 1);

        // Default branding exists for tenant 1.
        $this->getJson('/api/v1/branding', $headers)
            ->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.company_name', 'ISP Carrier')
            ->assertJsonPath('data.primary_color', '#007bff')
            ->assertJsonPath('data.is_active', true);

        $this->putJson('/api/v1/branding', [
            'company_name' => 'Dhaka Fiber',
            'company_slug' => 'dhaka-fiber',
            'primary_color' => '#ff5722',
            'sms_signature' => 'DF',
        ], $headers)
            ->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.company_name', 'Dhaka Fiber')
            ->assertJsonPath('data.company_slug', 'dhaka-fiber')
            ->assertJsonPath('data.primary_color', '#ff5722');
    }

    public function test_branding_is_scoped_by_tenant(): void
    {
        Branding::withoutGlobalScopes()->create([
            'tenant_id' => 2,
            'company_name' => 'Tenant Two ISP',
            'company_slug' => 'tenant-two',
            'primary_color' => '#111111',
            'is_active' => true,
        ]);

        $tenant1Headers = $this->apiAuthHeaders(RbacService::ROLE_TENANT_ADMIN, 1);

        // Tenant 1 sees its own default branding, not tenant 2's branding.
        $this->getJson('/api/v1/branding', $tenant1Headers)
            ->assertStatus(200)
            ->assertJsonPath('data.company_name', 'ISP Carrier')
            ->assertJsonPath('data.company_slug', 'isp-carrier');
    }
}
