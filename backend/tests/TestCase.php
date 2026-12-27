<?php

declare(strict_types=1);

namespace Tests;

use App\Services\Tenant\PostgresTenantGuc;
use App\Services\Tenant\TenantContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

abstract class TestCase extends BaseTestCase
{
    // Wrap every test in a database transaction so Citus 12.1 propagates
    // SET LOCAL tenant GUCs to worker shards and each test rolls back cleanly.
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        // Default super-admin RLS/scope context for legacy tests that create and
        // read tenant-scoped fixtures without explicitly binding a tenant.
        // Security/RLS tests reset or bind their own explicit context.
        try {
            app(TenantContext::class)->setSuperAdmin(true);
        } catch (\Throwable $e) {
            // ignore
        }

        // Test-only RLS context binder: bind the model's tenant_id during
        // create/update so fail-closed RLS accepts the write, then restore the
        // previous session GUC state so explicit test context is not clobbered.
        $previousGuc = [];

        Event::listen('eloquent.*', function (string $eventName, mixed $data) use (&$previousGuc): void {
            $model = is_array($data) ? ($data[0] ?? null) : $data;

            if (! is_object($model)) {
                return;
            }

            $key = spl_object_id($model);

            if (str_contains($eventName, 'created') || str_contains($eventName, 'updated')) {
                if (! array_key_exists($key, $previousGuc)) {
                    return;
                }

                $previous = $previousGuc[$key];
                unset($previousGuc[$key]);

                try {
                    if ($previous['super'] === 'true') {
                        PostgresTenantGuc::setSuperAdmin(true);
                    } elseif (is_numeric($previous['tenant']) && (int) $previous['tenant'] > 0) {
                        PostgresTenantGuc::set((int) $previous['tenant']);
                    } else {
                        PostgresTenantGuc::clear();
                    }
                } catch (\Throwable $e) {
                    // ignore
                }

                return;
            }

            if (! str_contains($eventName, 'creating') && ! str_contains($eventName, 'updating')) {
                return;
            }

            $attributes = method_exists($model, 'getAttributes') ? $model->getAttributes() : [];
            if (! array_key_exists('tenant_id', $attributes)) {
                return;
            }

            $tenantId = $attributes['tenant_id'];

            if (! is_numeric($tenantId) || (int) $tenantId <= 0) {
                return;
            }

            try {
                $previousGuc[$key] = [
                    'tenant' => DB::scalar("SELECT current_setting('app.current_tenant_id', true)"),
                    'super' => DB::scalar("SELECT current_setting('app.is_super_admin', true)"),
                ];
                PostgresTenantGuc::set((int) $tenantId);
            } catch (\Throwable $e) {
                // ignore
            }
        });
    }
}
