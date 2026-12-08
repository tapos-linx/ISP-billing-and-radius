<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | MikroTik Mock Mode
    |--------------------------------------------------------------------------
    |
    | When true, all RouterOS API calls are mocked and no live router is
    | touched. Must be true in test/CI environments (MIKROTIK_MOCK_MODE=true).
    |
    */

    'mock' => env('MIKROTIK_MOCK_MODE', true),

];
