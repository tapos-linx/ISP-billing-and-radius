<?php

declare(strict_types=1);
use App\Services\Notifications\Drivers\SslWirelessSmsDriver;
use App\Services\Sms\GenericHttpSmsDriver;
use App\Services\Sms\MockSmsDriver;
use App\Services\Sms\TwilioSmsGateway;

return [

    /*
    |--------------------------------------------------------------------------
    | Default SMS Gateway
    |--------------------------------------------------------------------------
    |
    | This value defines the default SMS gateway that will be used when sending
    | SMS messages. Supported values: 'mock', 'http', 'twilio', 'ssl_wireless'
    |
    */

    'default_gateway' => env('SMS_DEFAULT_GATEWAY', 'mock'),

    /*
    |--------------------------------------------------------------------------
    | SMS Gateway Configurations
    |--------------------------------------------------------------------------
    |
    | Each gateway has its own configuration array. The keys match the
    | constructor parameters of the respective driver classes.
    |
    */

    'gateways' => [

        'mock' => [
            'driver' => MockSmsDriver::class,
        ],

        'http' => [
            'driver' => GenericHttpSmsDriver::class,
            'endpoint' => env('SMS_HTTP_ENDPOINT', 'https://api.sms-aggregator.com/send'),
            'method' => env('SMS_HTTP_METHOD', 'POST'),
            'api_key' => env('SMS_HTTP_API_KEY', 'test_sms_key'),
            'sender_id' => env('SMS_HTTP_SENDER_ID', 'TaposLinx'),
            'body_template' => env('SMS_HTTP_BODY_TEMPLATE'),
            'timeout' => (int) env('SMS_HTTP_TIMEOUT', 5),
        ],

        'twilio' => [
            'driver' => TwilioSmsGateway::class,
            'account_sid' => env('TWILIO_ACCOUNT_SID'),
            'auth_token' => env('TWILIO_AUTH_TOKEN'),
            'from_number' => env('TWILIO_FROM_NUMBER'),
        ],

        'ssl_wireless' => [
            'driver' => SslWirelessSmsDriver::class,
            'url' => env('SSL_WIRELESS_URL', 'https://smsplus.sslwireless.com/api/v3/send-sms'),
            'token' => env('SSL_WIRELESS_TOKEN', 'test-ssl-token'),
            'sid' => env('SSL_WIRELESS_SID', 'CARRIER_ISP'),
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Retry Configuration
    |--------------------------------------------------------------------------
    */

    'retry' => [
        'max_attempts' => (int) env('SMS_MAX_ATTEMPTS', 3),
        'backoff_base_seconds' => (int) env('SMS_BACKOFF_BASE_SECONDS', 30),
        'backoff_multiplier' => (float) env('SMS_BACKOFF_MULTIPLIER', 2.0),
        'max_backoff_seconds' => (int) env('SMS_MAX_BACKOFF_SECONDS', 3600),
    ],

    /*
    |--------------------------------------------------------------------------
    | Delivery Tracking
    |--------------------------------------------------------------------------
    */

    'tracking' => [
        'enabled' => (bool) env('SMS_TRACKING_ENABLED', true),
        'log_all' => (bool) env('SMS_LOG_ALL', false),
        'retention_days' => (int) env('SMS_RETENTION_DAYS', 90),
    ],

    /*
    |--------------------------------------------------------------------------
    | Reconciliation
    |--------------------------------------------------------------------------
    */

    'reconciliation' => [
        'enabled' => (bool) env('SMS_RECONCILIATION_ENABLED', true),
        'schedule' => env('SMS_RECONCILIATION_SCHEDULE', '0 * * * *'), // Hourly
        'lookback_hours' => (int) env('SMS_RECONCILIATION_LOOKBACK_HOURS', 24),
    ],

];
