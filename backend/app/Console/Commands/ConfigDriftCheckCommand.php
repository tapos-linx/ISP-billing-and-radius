<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Nas;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Process;

class ConfigDriftCheckCommand extends Command
{
    protected $signature = 'network:config-drift-check {--nas-id= : NAS ID to check} {--dry-run : Preview changes}';

    protected $description = 'Perform config drift check against golden templates using Ansible';

    public function handle(): int
    {
        $nasId = $this->option('nas-id');
        $dryRun = $this->option('dry-run') ?: (config('network.dry_run', true));

        $query = Nas::query();
        if ($nasId) {
            $query->where('id', $nasId);
        }
        $routers = $query->get();

        if ($routers->isEmpty()) {
            $this->error('No routers found to check.');

            return Command::FAILURE;
        }

        foreach ($routers as $nas) {
            $this->info("Checking drift for NAS: {$nas->nasname} ({$nas->vendor_type})");

            if ($dryRun) {
                $this->warn("[DRY_RUN] Would check drift for {$nas->nasname} using Ansible playbook.");

                continue;
            }

            // Execute Ansible Drift Check Playbook
            // We use process to call ansible-playbook
            $ansiblePath = base_path('../provisioning/ansible/drift_check.yml');

            // Build inventory string or path
            $inventory = "{$nas->nasname},";

            $this->info("Executing Ansible playbook for {$nas->nasname}...");

            $result = Process::run([
                'ansible-playbook',
                '-i', $inventory,
                $ansiblePath,
                '-e', "vendor_type={$nas->vendor_type} nas_ip={$nas->nasname}",
                '--ssh-common-args="-o StrictHostKeyChecking=no"',
            ]);

            if ($result->successful()) {
                $this->info("Drift check completed for {$nas->nasname}");
                $this->line($result->output());

                // Parse output for "✅ NO DRIFT" or "⚠️ DRIFT DETECTED"
                if (str_contains($result->output(), 'NO DRIFT')) {
                    $nas->update(['sync_status' => 'synced', 'last_synced_at' => now()]);
                } else {
                    $nas->update(['sync_status' => 'drifted', 'last_synced_at' => now()]);
                }
            } else {
                $this->error("Drift check failed for {$nas->nasname}");
                $this->error($result->errorOutput());
                $nas->update(['sync_status' => 'error', 'last_synced_at' => now()]);
            }
        }

        return Command::SUCCESS;
    }
}
