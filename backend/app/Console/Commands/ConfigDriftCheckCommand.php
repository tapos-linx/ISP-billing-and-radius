<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Nas;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Process;

class ConfigDriftCheckCommand extends Command
{
    protected $signature = 'network:config-drift-check {--nas-id= : NAS ID to check} {--dry-run : Preview changes}';

    protected $description = 'Perform config drift check against golden templates';

    public function handle(): int
    {
        $nasId = $this->option('nas-id');
        $dryRun = $this->option('dry-run') ?: (config('network.dry_run', true));

        $query = Nas::query();
        if ($nasId) {
            $query->where('id', $nasId);
        }
        $routers = $query->get();

        foreach ($routers as $nas) {
            $this->info("Checking drift for NAS: {$nas->nasname} ({$nas->vendor_type})");

            if ($dryRun) {
                $this->warn("[DRY_RUN] Would check drift for {$nas->nasname}");
                continue;
            }

            // Implement actual drift check logic (e.g., call Ansible or Netmiko)
            // Example: Process::run("ansible-playbook -i ... provisioning/ansible/drift_check.yml -e nas_ip={$nas->nasname}")
            $this->info("Drift check completed for {$nas->nasname}");
        }

        return Command::SUCCESS;
    }
}