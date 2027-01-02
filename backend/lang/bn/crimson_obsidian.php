<?php

declare(strict_types=1);

return [
    'navigation' => [
        'group' => 'নির্বাহী',
    ],

    'executive_dashboard' => [
        'title' => 'নির্বাহী ড্যাশবোর্ড',
        'navigation_label' => 'নির্বাহী ড্যাশবোর্ড',
        'description' => 'আপনার টেন্যান্টের জন্য শুধু-পাঠযোগ্য পরিচালন ও রাজস্ব সূচক।',
        'loading' => 'সূচক লোড হচ্ছে…',
        'empty' => 'বর্তমান পরিসরে কোনো সূচক তথ্য নেই।',
    ],

    'kpi' => [
        'monthly_billed' => [
            'label' => 'মাসিক বিল',
            'description' => 'এই মাসে ইস্যুকৃত ইনভয়েস (এশিয়া/ঢাকা)।',
        ],
        'monthly_collected' => [
            'label' => 'মাসিক আদায়',
            'description' => 'এই মাসে নিষ্পত্তিকৃত পেমেন্ট (এশিয়া/ঢাকা)।',
        ],
        'outstanding_receivables' => [
            'label' => 'বাকি পাওনা',
            'description' => 'অপরিশোধিত, মেয়াদোত্তীর্ণ ও আংশিক ইনভয়েসের বাকি।',
        ],
        'online_subscribers' => [
            'label' => 'অনলাইন গ্রাহক',
            'description' => 'সাম্প্রতিক RADIUS সেশনসহ আলাদা গ্রাহক।',
        ],
        'active_radius_sessions' => [
            'label' => 'সক্রিয় RADIUS সেশন',
            'description' => 'সাম্প্রিকতার সীমার ভেতরে খোলা RADIUS সেশন।',
        ],
        'stale_radius_sessions' => [
            'label' => 'পুরনো RADIUS সেশন',
            'description' => 'সাম্প্রিকতার সীমার বাইরে খোলা RADIUS সেশন।',
        ],
        'revenue_trend_6m' => [
            'label' => '৬ মাসের রাজস্ব ধারা',
            'description' => 'গত ৬ মাসে মাসিক বিল বনাম আদায় (এশিয়া/ঢাকা)।',
            'billed' => 'বিল',
            'collected' => 'আদায়',
        ],
    ],

    'state' => [
        'ok' => 'সক্রিয়',
        'stale' => 'পুরনো',
        'unavailable' => 'অনুপলব্ধ',
        'forbidden' => 'অনুমতি নেই',
        'loading' => 'লোড হচ্ছে',
    ],

    'freshness' => [
        'as_of' => ':time পর্যন্ত (এশিয়া/ঢাকা)',
        'cache_hit' => 'ক্যাশ করা',
        'live' => 'সরাসরি',
    ],

    'customer360' => [
        'heading' => 'গ্রাহক ৩৬০',
        'actions' => [
            'sync_radius' => 'RADIUS সিঙ্ক',
            'coa_bandwidth_change' => 'CoA ব্যান্ডউইথ পরিবর্তন',
            'pod_disconnect' => 'PoD সংযোগ বিচ্ছিন্ন',
            'view_package_details' => 'প্যাকেজ বিবরণ দেখুন',
            'change_plan' => 'প্ল্যান পরিবর্তন',
            'issue_credit_note' => 'ক্রেডিট নোট ইস্যু',
            'process_refund' => 'রিফান্ড প্রক্রিয়া',
            'set_vacation_mode' => 'ভ্যাকেশন মোড সেট করুন',
            'view_billing_history' => 'বিলিং ইতিহাস দেখুন',
        ],
        'not_permitted' => 'এই কাজটি করার অনুমতি আপনার নেই।',
    ],
];
