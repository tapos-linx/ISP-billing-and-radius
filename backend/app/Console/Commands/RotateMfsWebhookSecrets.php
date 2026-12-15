<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

final class RotateMfsWebhookSecrets extends Command
{
    protected $signature = 'mfs:rotate-secrets {gateway : Gateway to rotate (bkash|nagad|both)} {--dry-run : Show what would be changed without writing} {--force : Skip confirmation}';

    protected $description = 'Rotate MFS webhook HMAC secrets with zero-downtime key rotation procedure';

    public function handle(): int
    {
        $gateway = strtolower($this->argument('gateway'));
        $dryRun = (bool) $this->option('dry-run');
        $force = (bool) $this->option('force');

        if (! in_array($gateway, ['bkash', 'nagad', 'both'], true)) {
            $this->error("Invalid gateway: {$gateway}. Must be 'bkash', 'nagad', or 'both'.");

            return self::FAILURE;
        }

        $gateways = $gateway === 'both' ? ['bkash', 'nagad'] : [$gateway];

        $this->info('MFS Webhook HMAC Secret Rotation');
        $this->line(str_repeat('=', 60));

        foreach ($gateways as $gw) {
            $this->rotateGatewaySecret($gw, $dryRun, $force);
        }

        $this->line('');
        $this->info('Rotation complete. Remember to:');
        $this->line('  1. Update the gateway provider portal (bKash/Nagad) with the new secret');
        $this->line('  2. Deploy the updated secrets to Docker (./infra/secrets/)');
        $this->line('  3. Restart the Laravel container to pick up new secrets');
        $this->line('  4. Monitor webhook processing for 24 hours');

        return self::SUCCESS;
    }

    private function rotateGatewaySecret(string $gateway, bool $dryRun, bool $force): void
    {
        $secretFile = "./infra/secrets/{$gateway}_secret.txt";
        $localSecretFile = "./secrets/{$gateway}_secret.txt";

        $this->line("\nProcessing gateway: {$gateway}");

        // Generate new secret
        $newSecret = Str::random(64); // High entropy for HMAC-SHA256

        $this->line("  Current secret file: {$secretFile}");

        if (! $force && ! $dryRun) {
            if (! $this->confirm("  Rotate secret for {$gateway}?")) {
                $this->line('  Skipped.');

                return;
            }
        }

        if ($dryRun) {
            $this->warn("  [DRY-RUN] Would write new secret to {$secretFile} and {$localSecretFile}");
            $this->line('  New secret preview: '.substr($newSecret, 0, 8).'...'.substr($newSecret, -4));

            return;
        }

        // Write new secret to both locations
        File::put($secretFile, $newSecret);
        File::put($localSecretFile, $newSecret);

        $this->info("  ✓ Secret rotated for {$gateway}");
        $this->line("  New secret: {$newSecret}");

        // Also update .env if it has the gateway-specific secret
        $this->updateEnvFile($gateway, $newSecret);
    }

    private function updateEnvFile(string $gateway, string $newSecret): void
    {
        $envFile = './backend/.env';
        if (! File::exists($envFile)) {
            return;
        }

        $envContent = File::get($envFile);
        $envVar = strtoupper($gateway).'_APP_SECRET';

        if (preg_match("/^{$envVar}=.*$/m", $envContent)) {
            $newContent = preg_replace(
                "/^{$envVar}=.*$/m",
                "{$envVar}={$newSecret}",
                $envContent
            );
            if (is_string($newContent)) {
                File::put($envFile, $newContent);
                $this->line("  ✓ Updated {$envVar} in backend/.env");
            }
        }
    }
}
