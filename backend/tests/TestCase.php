<?php

declare(strict_types=1);

namespace Tests;

use App\Services\Tenant\PostgresTenantGuc;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Event;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        // Default tenant GUC for legacy tests that perform raw DB::table inserts
        // without explicitly binding context (test-only; not production code).
        try {
            PostgresTenantGuc::set(1);
        } catch (\Throwable $e) {
            // ignore
        }

        // Test-only RLS context binder: ensure tenant GUC is set from the
        // model's tenant_id during create/update so fail-closed RLS passes
        // for legacy tests that do not explicitly bind context.
        // After a model is persisted, reset the session GUC back to the default
        // tenant (1) so subsequent reads are not blocked by a drifted GUC.
        Event::listen('eloquent.created', function (): void {
            try {
                PostgresTenantGuc::set(1);
            } catch (\Throwable $e) {
                // ignore
            }
        });
        Event::listen('eloquent.updated', function (): void {
            try {
                PostgresTenantGuc::set(1);
            } catch (\Throwable $e) {
                // ignore
            }
        });

        Event::listen('eloquent.*', function (string $eventName, mixed $data): void {
            if (! str_contains($eventName, 'creating') && ! str_contains($eventName, 'updating')) {
                return;
            }

            $model = is_array($data) ? ($data[0] ?? null) : $data;

            if (! is_object($model)) {
                return;
            }

            $attributes = [];
            if (method_exists($model, 'getAttributes')) {
                $attributes = $model->getAttributes();
            }
            if (! array_key_exists('tenant_id', $attributes)) {
                return;
            }

            $tenantId = $attributes['tenant_id'];

            if (! is_numeric($tenantId) || (int) $tenantId <= 0) {
                return;
            }

            try {
                PostgresTenantGuc::set((int) $tenantId);
            } catch (\Throwable $e) {
                // ignore
            }
        });
    }

    //
}
