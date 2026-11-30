<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Fair Usage Policy (FUP) Defaults
    |--------------------------------------------------------------------------
    |
    | Default data limit for FUP quota cycles when not defined on the tariff.
    | Value is in GB (gigabytes).
    |
    */
    'fup' => [
        'default_data_limit_gb' => env('BILLING_FUP_DEFAULT_DATA_LIMIT_GB', 500),
        'default_throttle_rate_limit' => env('BILLING_FUP_DEFAULT_THROTTLE_RATE', '2M/2M'),
        'max_rollover_percentage' => env('BILLING_FUP_MAX_ROLLOVER_PERCENTAGE', 100),
    ],

    /*
    |--------------------------------------------------------------------------
    | Ledger Account Code Mappings
    |--------------------------------------------------------------------------
    |
    | Maps ledger account codes to their constant names for reference.
    | These correspond to LedgerAccount model constants.
    |
    */
    'ledger_accounts' => [
        'cash_mfs_clearing' => '1010',
        'accounts_receivable' => '1100',
        'nbr_vat_output_tax' => '2200',
        'broadband_revenue' => '4000',
        'topup_revenue' => '4000',
    ],

    /*
    |--------------------------------------------------------------------------
    | VAT Configuration (NBR Mushak-6.3 Compliance)
    |--------------------------------------------------------------------------
    */
    'vat' => [
        'standard_rate_percent' => env('BILLING_VAT_STANDARD_RATE', 5.00),
        'mushak_6_3_enabled' => env('BILLING_VAT_MUSHAK_ENABLED', true),
    ],
];
