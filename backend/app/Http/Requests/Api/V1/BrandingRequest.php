<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1;

use App\Services\Rbac\RbacService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Phase 7: White-label Branding Form Request
 *
 * Validates parameters for branding configuration.
 */
class BrandingRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        if ($user === null) {
            return false;
        }

        return app(RbacService::class)->can($user, 'subscribers.view');
    }

    /**
     * @return array<string, ValidationRule|array|string>
     */
    public function rules(): array
    {
        return [
            'company_name' => ['sometimes', 'string', 'max:255'],
            'company_slug' => ['sometimes', 'string', 'max:100', 'alpha_dash'],
            'logo_url' => ['sometimes', 'url', 'max:512'],
            'favicon_url' => ['sometimes', 'url', 'max:512'],
            'primary_color' => ['sometimes', 'string', 'size:7', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'secondary_color' => ['sometimes', 'string', 'size:7', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'accent_color' => ['sometimes', 'string', 'size:7', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'custom_domain' => ['sometimes', 'string', 'max:255'],
            'email_from_name' => ['sometimes', 'string', 'max:255'],
            'email_from_address' => ['sometimes', 'email'],
            'sms_signature' => ['sometimes', 'string', 'max:160'],
            'custom_css' => ['sometimes', 'array'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'company_slug.alpha_dash' => 'The company slug may only contain letters, numbers, dashes, and underscores.',
            'primary_color.regex' => 'The primary color must be a valid hex color.',
            'secondary_color.regex' => 'The secondary color must be a valid hex color.',
            'accent_color.regex' => 'The accent color must be a valid hex color.',
        ];
    }
}
