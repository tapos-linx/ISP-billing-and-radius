<?php

declare(strict_types=1);

namespace Tests\Feature\Radius;

use PHPUnit\Framework\TestCase;

class RadiusCoaWorkerConfigurationTest extends TestCase
{
    public function test_horizon_and_kubernetes_consume_radius_coa_queue(): void
    {
        $horizonPath = dirname(__DIR__, 3).'/config/horizon.php';
        $this->assertFileExists($horizonPath);
        $horizon = require $horizonPath;
        $this->assertIsArray($horizon);

        foreach (['local', 'production'] as $environment) {
            $this->assertArrayHasKey('environments', $horizon);
            $this->assertArrayHasKey($environment, $horizon['environments']);
            $found = false;
            foreach ($horizon['environments'][$environment] as $supervisor) {
                if (in_array('radius-coa', $supervisor['queue'] ?? [], true)) {
                    $found = true;
                    break;
                }
            }
            $this->assertTrue($found, "Horizon {$environment} must supervise radius-coa queue.");
        }

        foreach ([
            dirname(__DIR__, 4).'/deploy/kubernetes/laravel-carrier-bss.yaml',
            dirname(__DIR__, 3).'/deploy/kubernetes/laravel-carrier-bss.yaml',
        ] as $k8sPath) {
            if (! is_file($k8sPath)) {
                continue;
            }
            $contents = (string) file_get_contents($k8sPath);
            $this->assertStringContainsString('radius-coa', $contents, "K8s manifest {$k8sPath} must reference radius-coa queue.");
        }
    }
}
