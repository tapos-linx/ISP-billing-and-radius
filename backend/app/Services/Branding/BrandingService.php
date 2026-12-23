<?php

declare(strict_types=1);

namespace App\Services\Branding;

use App\Models\Branding;
use App\Services\Tenant\TenantContext;
use RuntimeException;

/**
 * Phase 7: White-label Branding Service
 *
 * Manages per-tenant white-label branding configuration: company name, logo,
 * color scheme, custom domain, and email/SMS signatures.
 */
class BrandingService
{
    private function requireTenantId(): int
    {
        $tenantId = app(TenantContext::class)->getTenantId();
        if ($tenantId === null || $tenantId <= 0) {
            throw new RuntimeException('Tenant context is required for branding operations.');
        }

        return $tenantId;
    }

    /**
     * Get branding configuration for the current tenant.
     */
    public function getBranding(): Branding
    {
        $tenantId = $this->requireTenantId();

        /** @var Branding $branding */
        $branding = Branding::forTenant($tenantId);

        return $branding;
    }

    /**
     * Get branding as a flat array for frontend/API consumption.
     *
     * @return array<string, mixed>
     */
    public function getBrandingArray(): array
    {
        /** @var Branding $branding */
        $branding = $this->getBranding();

        return $branding->toBrandingArray();
    }

    /**
     * Update branding configuration for the current tenant.
     *
     * @param  array<string, mixed>  $data
     */
    public function updateBranding(array $data): Branding
    {
        $tenantId = $this->requireTenantId();

        /** @var Branding $branding */
        $branding = Branding::forTenant($tenantId);

        $allowed = [
            'company_name',
            'company_slug',
            'logo_url',
            'favicon_url',
            'primary_color',
            'secondary_color',
            'accent_color',
            'custom_domain',
            'email_from_name',
            'email_from_address',
            'sms_signature',
            'custom_css',
            'is_active',
        ];

        $updateData = array_intersect_key($data, array_flip($allowed));

        $branding->update($updateData);

        /** @var Branding $fresh */
        $fresh = $branding->fresh() ?? $branding;

        return $fresh;
    }
}
