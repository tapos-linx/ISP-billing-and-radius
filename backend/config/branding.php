<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | White-label Branding Defaults
    |--------------------------------------------------------------------------
    |
    | Default branding values used when no per-tenant branding record exists.
    | Per-tenant branding stored in the `branding` table overrides these.
    */

    'default' => [
        'company_name' => env('BRAND_COMPANY_NAME', 'ISP Carrier'),
        'company_slug' => env('BRAND_COMPANY_SLUG', 'isp-carrier'),
        'primary_color' => env('BRAND_PRIMARY_COLOR', '#007bff'),
        'secondary_color' => env('BRAND_SECONDARY_COLOR', '#6c757d'),
        'accent_color' => env('BRAND_ACCENT_COLOR', '#28a745'),
        'email_from_name' => env('BRAND_EMAIL_FROM_NAME', 'ISP Carrier'),
        'email_from_address' => env('BRAND_EMAIL_FROM_ADDRESS', 'noreply@example.com'),
        'sms_signature' => env('BRAND_SMS_SIGNATURE', 'ISP Carrier'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Branding Feature Flags
    |--------------------------------------------------------------------------
    */

    'features' => [
        'custom_domain' => (bool) env('BRAND_CUSTOM_DOMAIN_ENABLED', false),
        'custom_css' => (bool) env('BRAND_CUSTOM_CSS_ENABLED', false),
    ],

];
