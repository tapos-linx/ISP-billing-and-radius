<?php

declare(strict_types=1);

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('radacct:maintain-partitions --ahead=6 --retention=24')->monthly();
Schedule::command('radius:prune-partitions --months=24 --force')->monthly();
