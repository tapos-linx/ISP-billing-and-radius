<?php

declare(strict_types=1);

namespace Tests\Unit\Network;

use App\Models\Nas;
use App\Services\Network\Support\SafeSshExecutor;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Process;
use InvalidArgumentException;
use Tests\TestCase;

final class SafeSshExecutorTest extends TestCase
{
    public function test_builds_strict_argv_without_disabling_host_key_checking(): void
    {
        Config::set('network.ssh_strict_host_key_checking', 'no');
        Config::set('network.ssh_known_hosts_file', '/etc/isp/known_hosts');

        $nas = new Nas;
        $nas->nasname = '10.20.30.40';
        $nas->ssh_port = 2222;
        $nas->api_username = 'noc_ops';

        $argv = SafeSshExecutor::buildSshArgv($nas, 'show subscribers');

        $this->assertSame('ssh', $argv[0]);
        $this->assertContains('StrictHostKeyChecking=yes', $argv);
        $this->assertNotContains('StrictHostKeyChecking=no', $argv);
        $this->assertContains('UserKnownHostsFile=/etc/isp/known_hosts', $argv);
        $this->assertContains('BatchMode=yes', $argv);
        $this->assertContains('--', $argv);
        $this->assertContains('noc_ops@10.20.30.40', $argv);
        $this->assertSame('show subscribers', end($argv));
    }

    public function test_rejects_shell_injection_in_host(): void
    {
        $nas = new Nas;
        $nas->nasname = '10.0.0.1; rm -rf /';
        $nas->api_username = 'admin';

        $this->expectException(InvalidArgumentException::class);
        SafeSshExecutor::buildSshArgv($nas, 'show version');
    }

    public function test_rejects_ssh_option_injection_in_username(): void
    {
        $nas = new Nas;
        $nas->nasname = 'bng1.isp.local';
        $nas->api_username = '-oProxyCommand=id';

        $this->expectException(InvalidArgumentException::class);
        SafeSshExecutor::buildSshArgv($nas, 'show version');
    }

    public function test_rejects_invalid_port(): void
    {
        $nas = new Nas;
        $nas->nasname = '10.0.0.1';
        $nas->ssh_port = 70000;

        $this->expectException(InvalidArgumentException::class);
        SafeSshExecutor::buildSshArgv($nas, 'show version');
    }

    public function test_run_ssh_invokes_process_with_argv_array(): void
    {
        Process::fake();

        $nas = new Nas;
        $nas->nasname = '10.20.30.40';
        $nas->ssh_port = 22;
        $nas->api_username = 'admin';

        $result = SafeSshExecutor::runSsh($nas, "show user 'alice'");

        $this->assertTrue($result['success']);
        Process::assertRan(function ($process): bool {
            return is_array($process->command)
                && $process->command[0] === 'ssh'
                && in_array('StrictHostKeyChecking=yes', $process->command, true)
                && in_array("show user 'alice'", $process->command, true);
        });
    }

    public function test_accel_cmd_rejects_shell_metacharacters(): void
    {
        $this->expectException(InvalidArgumentException::class);
        SafeSshExecutor::buildAccelCmdArgv('terminate username alice; id');
    }

    public function test_accel_cmd_builds_safe_argv(): void
    {
        $argv = SafeSshExecutor::buildAccelCmdArgv('show sessions');
        $this->assertSame(['accel-cmd', 'show', 'sessions'], $argv);
    }
}
