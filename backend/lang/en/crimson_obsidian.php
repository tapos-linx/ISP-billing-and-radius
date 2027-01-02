<?php

declare(strict_types=1);

return [
    'navigation' => [
        'group' => 'Executive',
    ],

    'executive_dashboard' => [
        'title' => 'Executive Dashboard',
        'navigation_label' => 'Executive Dashboard',
        'description' => 'Read-only operational and revenue KPIs, scoped to your tenant.',
        'loading' => 'Loading KPIs…',
        'empty' => 'No KPI data is available for the current scope.',
    ],

    'kpi' => [
        'monthly_billed' => [
            'label' => 'Monthly Billed',
            'description' => 'Invoices issued this month (Asia/Dhaka).',
        ],
        'monthly_collected' => [
            'label' => 'Monthly Collected',
            'description' => 'Settled payments this month (Asia/Dhaka).',
        ],
        'outstanding_receivables' => [
            'label' => 'Outstanding Receivables',
            'description' => 'Unpaid balance across unpaid, overdue and partial invoices.',
        ],
        'online_subscribers' => [
            'label' => 'Online Subscribers',
            'description' => 'Distinct subscribers with a fresh RADIUS session.',
        ],
        'active_radius_sessions' => [
            'label' => 'Active RADIUS Sessions',
            'description' => 'Open RADIUS sessions within the freshness window.',
        ],
        'stale_radius_sessions' => [
            'label' => 'Stale RADIUS Sessions',
            'description' => 'Open RADIUS sessions outside the freshness window.',
        ],
        'revenue_trend_6m' => [
            'label' => '6-Month Revenue Trend',
            'description' => 'Monthly billed versus collected (Asia/Dhaka), last 6 months.',
            'billed' => 'Billed',
            'collected' => 'Collected',
        ],
    ],

    'state' => [
        'ok' => 'Live',
        'stale' => 'Stale',
        'unavailable' => 'Unavailable',
        'forbidden' => 'Not permitted',
        'loading' => 'Loading',
    ],

    'freshness' => [
        'as_of' => 'As of :time (Asia/Dhaka)',
        'cache_hit' => 'Cached',
        'live' => 'Live',
    ],

    'customer360' => [
        'heading' => 'Customer 360',
        'actions' => [
            'sync_radius' => 'Sync RADIUS',
            'coa_bandwidth_change' => 'CoA Bandwidth Change',
            'pod_disconnect' => 'PoD Disconnect',
            'view_package_details' => 'View Package Details',
            'change_plan' => 'Change Plan',
            'issue_credit_note' => 'Issue Credit Note',
            'process_refund' => 'Process Refund',
            'set_vacation_mode' => 'Set Vacation Mode',
            'view_billing_history' => 'View Billing History',
        ],
        'not_permitted' => 'You are not allowed to perform this action.',
    ],
];
