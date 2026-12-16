<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Default Mail Driver
    |--------------------------------------------------------------------------
    |
    | This value defines the default mail driver that will be used when sending
    | emails. Supported values: 'smtp', 'mailgun', 'ses', 'postmark', 'sendgrid'
    |
    */

    'default_driver' => env('EMAIL_DEFAULT_DRIVER', 'smtp'),

    /*
    |--------------------------------------------------------------------------
    | SMTP Configuration
    |--------------------------------------------------------------------------
    */

    'smtp' => [
        'host' => env('MAIL_HOST', 'smtp.mailtrap.io'),
        'port' => (int) env('MAIL_PORT', 2525),
        'username' => env('MAIL_USERNAME', ''),
        'password' => env('MAIL_PASSWORD', ''),
        'encryption' => env('MAIL_ENCRYPTION', 'tls'),
        'from_address' => env('MAIL_FROM_ADDRESS', 'noreply@isp-carrier.net'),
        'from_name' => env('MAIL_FROM_NAME', 'ISP Carrier'),
        'timeout' => (int) env('MAIL_TIMEOUT', 10),
    ],

    /*
    |--------------------------------------------------------------------------
    | Mailgun Configuration
    |--------------------------------------------------------------------------
    */

    'mailgun' => [
        'domain' => env('MAILGUN_DOMAIN'),
        'secret' => env('MAILGUN_SECRET'),
        'endpoint' => env('MAILGUN_ENDPOINT', 'api.mailgun.net'),
    ],

    /*
    |--------------------------------------------------------------------------
    | SES Configuration
    |--------------------------------------------------------------------------
    */

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
        'version' => 'latest',
    ],

    /*
    |--------------------------------------------------------------------------
    | Postmark Configuration
    |--------------------------------------------------------------------------
    */

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    /*
    |--------------------------------------------------------------------------
    | SendGrid Configuration
    |--------------------------------------------------------------------------
    */

    'sendgrid' => [
        'key' => env('SENDGRID_KEY'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Retry Configuration
    |--------------------------------------------------------------------------
    */

    'retry' => [
        'max_attempts' => (int) env('EMAIL_MAX_ATTEMPTS', 3),
        'backoff_base_seconds' => (int) env('EMAIL_BACKOFF_BASE_SECONDS', 60),
        'backoff_multiplier' => (float) env('EMAIL_BACKOFF_MULTIPLIER', 2.0),
        'max_backoff_seconds' => (int) env('EMAIL_MAX_BACKOFF_SECONDS', 3600),
    ],

    /*
    |--------------------------------------------------------------------------
    | Delivery Tracking
    |--------------------------------------------------------------------------
    */

    'tracking' => [
        'enabled' => (bool) env('EMAIL_TRACKING_ENABLED', true),
        'log_all' => (bool) env('EMAIL_LOG_ALL', false),
        'retention_days' => (int) env('EMAIL_RETENTION_DAYS', 90),
    ],

    /*
    |--------------------------------------------------------------------------
    | Reconciliation
    |--------------------------------------------------------------------------
    */

    'reconciliation' => [
        'enabled' => (bool) env('EMAIL_RECONCILIATION_ENABLED', true),
        'schedule' => env('EMAIL_RECONCILIATION_SCHEDULE', '0 * * * *'), // Hourly
        'lookback_hours' => (int) env('EMAIL_RECONCILIATION_LOOKBACK_HOURS', 24),
    ],

];
