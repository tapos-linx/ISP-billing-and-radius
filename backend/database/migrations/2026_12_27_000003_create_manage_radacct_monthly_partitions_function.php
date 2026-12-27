<?php

declare(strict_types=1);

use App\Console\Commands\MaintainRadacctPartitionsCommand;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        $exists = (bool) DB::scalar(
            "SELECT to_regprocedure('public.manage_radacct_monthly_partitions(integer, integer)') IS NOT NULL"
        );

        if ($exists) {
            return;
        }

        DB::unprepared(MaintainRadacctPartitionsCommand::functionSql());
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement('DROP FUNCTION IF EXISTS manage_radacct_monthly_partitions(INT, INT)');
    }
};
