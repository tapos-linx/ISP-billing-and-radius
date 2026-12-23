<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Phase 7: White-label Branding Model
 *
 * Stores per-tenant white-label branding configuration: company name, logo,
 * color scheme, custom domain, and email/SMS signatures.
 */
class Branding extends Model
{
    use BelongsToTenant;
    use HasFactory;

    protected $table = 'branding';

    protected $fillable = [
        'tenant_id',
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

    protected $casts = [
        'tenant_id' => 'integer',
        'custom_css' => 'array',
        'is_active' => 'boolean',
    ];

    /**
     * Get branding configuration as a flat array for frontend consumption.
     *
     * @return array<string, mixed>
     */
    public function toBrandingArray(): array
    {
        return [
            'company_name' => $this->company_name,
            'company_slug' => $this->company_slug,
            'logo_url' => $this->logo_url,
            'favicon_url' => $this->favicon_url,
            'primary_color' => $this->primary_color,
            'secondary_color' => $this->secondary_color,
            'accent_color' => $this->accent_color,
            'custom_domain' => $this->custom_domain,
            'email_from_name' => $this->email_from_name,
            'email_from_address' => $this->email_from_address,
            'sms_signature' => $this->sms_signature,
            'custom_css' => $this->custom_css ?? [],
            'is_active' => $this->is_active,
        ];
    }

    /**
     * Get or create default branding for a tenant.
     */
    public static function forTenant(int $tenantId): self
    {
        return static::firstOrCreate(
            ['tenant_id' => $tenantId],
            [
                'company_name' => 'ISP Carrier',
                'company_slug' => 'isp-carrier',
                'primary_color' => '#007bff',
                'secondary_color' => '#6c757d',
                'accent_color' => '#28a745',
                'is_active' => true,
            ]
        );
    }
}
