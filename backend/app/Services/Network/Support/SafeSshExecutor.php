<?php

declare(strict_types=1);

namespace App\Services\Network\Support;

use App\Models\Nas;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Process;
use InvalidArgumentException;

final class SafeSshExecutor
{
    /**
     * Build a shell-free argv array for SSH execution with strict host-key verification.
     *
     * @return list<string>
     */
    public static function buildSshArgv(Nas $nas, string $command): array
    {
        $host = trim((string) $nas->nasname);
        if (! self::isValidHost($host)) {
            throw new InvalidArgumentException('Invalid NAS host for SSH execution.');
        }

        $username = trim((string) ($nas->api_username ?? 'admin'));
        if (! self::isValidUsername($username)) {
            throw new InvalidArgumentException('Invalid NAS username for SSH execution.');
        }

        $port = (int) ($nas->ssh_port ?? 22);
        if ($port < 1 || $port > 65535) {
            throw new InvalidArgumentException('Invalid NAS SSH port.');
        }

        if (str_contains($command, "\0")) {
            throw new InvalidArgumentException('SSH command must not contain null bytes.');
        }

        $strictPolicy = (string) Config::get('network.ssh_strict_host_key_checking', 'yes');
        if (! in_array($strictPolicy, ['yes', 'accept-new'], true)) {
            $strictPolicy = 'yes';
        }

        $connectTimeout = max(1, min(60, (int) Config::get('network.ssh_connect_timeout', 10)));

        $argv = [
            'ssh',
            '-o',
            'BatchMode=yes',
            '-o',
            "StrictHostKeyChecking={$strictPolicy}",
            '-o',
            "ConnectTimeout={$connectTimeout}",
        ];

        $knownHosts = Config::get('network.ssh_known_hosts_file');
        if (is_string($knownHosts) && $knownHosts !== '') {
            $argv[] = '-o';
            $argv[] = "UserKnownHostsFile={$knownHosts}";
        }

        $argv[] = '-p';
        $argv[] = (string) $port;
        $argv[] = '--';
        $argv[] = "{$username}@{$host}";
        $argv[] = $command;

        return $argv;
    }

    /**
     * Execute an SSH command via Process argv (never via a shell string).
     *
     * @return array{success: bool, output: string, error: string}
     */
    public static function runSsh(Nas $nas, string $command): array
    {
        $argv = self::buildSshArgv($nas, $command);
        $timeout = max(5, min(120, (int) Config::get('network.ssh_command_timeout', 30)));
        $result = Process::timeout($timeout)->run($argv);

        return [
            'success' => $result->successful(),
            'output' => $result->output(),
            'error' => $result->errorOutput(),
        ];
    }

    /**
     * Build a shell-free argv array for local accel-cmd execution.
     *
     * @return list<string>
     */
    public static function buildAccelCmdArgv(string $command): array
    {
        $trimmed = trim($command);
        if ($trimmed === '' || preg_match('/[;&|`$<>\\n\\r\\x00]/', $trimmed) === 1) {
            throw new InvalidArgumentException('Unsafe accel-cmd arguments rejected.');
        }

        $parts = preg_split('/\s+/', $trimmed);
        if (! is_array($parts) || $parts === []) {
            throw new InvalidArgumentException('Empty accel-cmd arguments.');
        }

        return array_values(array_merge(['accel-cmd'], $parts));
    }

    /**
     * Execute accel-cmd via Process argv without shell interpolation.
     *
     * @return array{success: bool, output: string, error: string}
     */
    public static function runAccelCmd(string $command): array
    {
        $argv = self::buildAccelCmdArgv($command);
        $timeout = max(5, min(60, (int) Config::get('network.ssh_command_timeout', 15)));
        $result = Process::timeout($timeout)->run($argv);

        return [
            'success' => $result->successful(),
            'output' => $result->output(),
            'error' => $result->errorOutput(),
        ];
    }

    private static function isValidHost(string $host): bool
    {
        if ($host === '' || str_starts_with($host, '-')) {
            return false;
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return true;
        }

        return preg_match('/^[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?(?:\.[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?)*$/', $host) === 1;
    }

    private static function isValidUsername(string $username): bool
    {
        if ($username === '' || str_starts_with($username, '-')) {
            return false;
        }

        return preg_match('/^[A-Za-z0-9._-]{1,64}$/', $username) === 1;
    }
}
