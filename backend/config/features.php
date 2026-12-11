<?php

declare(strict_types=1);

/**
 * Feature flags for the ISP Billing & Carrier Platform.
 * Default all features to false (disable in production).
 */

return [

    'gemini_audit' => env('GEMINI_AUDIT_ENABLED', false),

];
