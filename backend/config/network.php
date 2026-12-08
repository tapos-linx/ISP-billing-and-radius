<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Network Dry-Run Mode
    |--------------------------------------------------------------------------
    |
    | When true, network/O PE/CPE provisioning operations are simulated and no
    | live device is touched. Must be true in test/CI environments.
    |
    */

    'dry_run' => env('NETWORK_DRY_RUN', true),

];
