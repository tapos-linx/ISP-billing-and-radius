<?php

declare(strict_types=1);

/**
 * Resolve secret with support for dual-key rotation (current + previous).
 * During key rotation, both keys are valid for a 24-48 hour overlap window.
 */
$resolveSecret = static function (string $name, ?string $envVal = null): ?string {
    // 1. Check Docker secret file (current)
    $secretFile = "/run/secrets/{$name}";
    if (file_exists($secretFile) && is_readable($secretFile)) {
        $val = trim((string) file_get_contents($secretFile));
        if ($val !== '') {
            return $val;
        }
    }

    // 2. Check Docker secret file (previous) - for rotation overlap
    $prevSecretFile = "/run/secrets/{$name}_prev";
    if (file_exists($prevSecretFile) && is_readable($prevSecretFile)) {
        $val = trim((string) file_get_contents($prevSecretFile));
        if ($val !== '') {
            return $val;
        }
    }

    // 3. Fall back to environment variable
    return $envVal;
};

/**
 * Get all valid secrets for a gateway (current + previous) for HMAC validation.
 * Returns array of secrets to try in order (current first, then previous).
 */
$resolveAllSecrets = static function (string $name, ?string $envVal = null): array {
    $secrets = [];

    // Current secret
    $secretFile = "/run/secrets/{$name}";
    if (file_exists($secretFile) && is_readable($secretFile)) {
        $val = trim((string) file_get_contents($secretFile));
        if ($val !== '') {
            $secrets[] = $val;
        }
    }

    // Previous secret (for rotation overlap)
    $prevSecretFile = "/run/secrets/{$name}_prev";
    if (file_exists($prevSecretFile) && is_readable($prevSecretFile)) {
        $val = trim((string) file_get_contents($prevSecretFile));
        if ($val !== '') {
            $secrets[] = $val;
        }
    }

    // Environment fallback
    if ($envVal !== null && $envVal !== '') {
        $secrets[] = $envVal;
    }

    return $secrets;
};

return [

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'resend' => [
        'key' => env('RESEND_KEY'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'bkash' => [
        'webhook_secret' => $resolveSecret('bkash_secret', env('BKASH_WEBHOOK_SECRET', env('MFS_WEBHOOK_HMAC_KEY', env('BKASH_APP_SECRET')))),
        'webhook_secrets' => $resolveAllSecrets('bkash_secret', env('BKASH_WEBHOOK_SECRET', env('MFS_WEBHOOK_HMAC_KEY', env('BKASH_APP_SECRET')))),
        'app_secret' => $resolveSecret('bkash_secret', env('BKASH_APP_SECRET')),
    ],

    'nagad' => [
        'webhook_secret' => $resolveSecret('nagad_secret', env('NAGAD_WEBHOOK_SECRET', env('MFS_WEBHOOK_HMAC_KEY', env('NAGAD_MERCHANT_KEY')))),
        'webhook_secrets' => $resolveAllSecrets('nagad_secret', env('NAGAD_WEBHOOK_SECRET', env('MFS_WEBHOOK_HMAC_KEY', env('NAGAD_MERCHANT_KEY')))),
        'merchant_key' => $resolveSecret('nagad_secret', env('NAGAD_MERCHANT_KEY')),
    ],

    'radius' => [
        'secret' => $resolveSecret('radius_secret', env('RADIUS_SECRET', '${RADIUS_SECRET}')),
    ],

    'sslcommerz' => [
        'webhook_secret' => $resolveSecret('sslcommerz_secret', env('SSLCOMMERZ_IPN_SECRET', env('MFS_WEBHOOK_HMAC_KEY', ''))),
        'app_secret' => $resolveSecret('sslcommerz_secret', env('SSLCOMMERZ_IPN_SECRET', env('MFS_WEBHOOK_HMAC_KEY', ''))),
    ],

    'gemini' => [
        'api_key' => env('GEMINI_API_KEY', ''),
        'model' => env('GEMINI_MODEL', env('GEMINI_FLASH_MODEL', 'gemini-1.5-flash')),
    ],

    'clickhouse' => [
        'host' => env('CLICKHOUSE_HOST', 'clickhouse'),
        'port' => (int) env('CLICKHOUSE_PORT', 8123),
        'database' => env('CLICKHOUSE_DB', 'isp_telemetry'),
        'user' => env('CLICKHOUSE_USER', 'default'),
        'password' => env('CLICKHOUSE_PASSWORD', ''),
    ],

    'm2m_ingest' => [
        'secret' => $resolveSecret('m2m_ingest_secret', env('M2M_INGEST_SECRET')),
    ],

];
