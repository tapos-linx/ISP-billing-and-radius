<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class PruneRadacctPartitions extends Command
{
    protected $signature = 'radius:prune-partitions {--months=24} {--dry-run} {--force}';

    protected $description = 'Prune radacct partitions older than retention window while enforcing BTRC >=12 month retention';

    public function handle(): int
    {
        $months = (int) $this->option('months');
        if ($months < 12) {
            $this->error("BTRC retention guard: --months must be >= 12 (got {$months}).");

            return self::FAILURE;
        }

        $cutoff = CarbonImmutable::now()->subMonthsNoOverflow($months)->startOfMonth();
        $dryRun = (bool) $this->option('dry-run');
        $force = (bool) $this->option('force');

        try {
            $partitions = DB::select(
                "SELECT c.relname AS partition_name
                 FROM pg_inherits i
                 JOIN pg_class p ON p.oid = i.inhparent
                 JOIN pg_class c ON c.oid = i.inhrelid
                 WHERE p.relname = 'radacct'
                 ORDER BY c.relname ASC"
            );
        } catch (\Throwable $e) {
            $this->warn($e->getMessage());

            return $dryRun ? self::SUCCESS : self::FAILURE;
        }

        foreach ($partitions as $row) {
            $name = (string) ($row->partition_name ?? '');
            if (preg_match('/(\d{4})_(\d{2})$/', $name, $m)) {
                $dt = CarbonImmutable::createFromDate((int) $m[1], (int) $m[2], 1);
                if ($dt && $dt->lt($cutoff)) {
                    $safe = preg_replace('/[^a-zA-Z0-9_]/', '', $name) ?? '';
                    if ($safe === '') {
                        continue;
                    }
                    if ($dryRun) {
                        $this->line("[DRY-RUN] Would drop {$safe}");

                        continue;
                    }
                    if (! $force && ! $this->confirm("Drop partition {$safe}?")) {
                        continue;
                    }
                    DB::statement("DROP TABLE IF EXISTS {$safe}");
                }
            }
        }

        return self::SUCCESS;
    }
}
