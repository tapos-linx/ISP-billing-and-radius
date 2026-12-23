<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Widgets\AiCopilotDrawerWidget;
use App\Filament\Widgets\NocTelemetryStripWidget;
use App\Models\User;
use App\Services\Rbac\RbacService;
use App\Services\Tenant\TenantContext;
use Filament\Widgets\Widget;
use Illuminate\Support\Str;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Auto-discovers every Filament Widget under app/Filament/ and verifies
 * explicit fail-closed canView() authorization and tenant scoping.
 */
class FilamentWidgetAccessTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        app(TenantContext::class)->reset();
    }

    protected function tearDown(): void
    {
        app(TenantContext::class)->reset();
        parent::tearDown();
    }

    private function makeUser(string $role, ?int $tenantId): User
    {
        $user = new User;
        $user->forceFill([
            'id' => random_int(100000, 999999),
            'name' => "{$role} User",
            'email' => Str::lower($role).'.'.Str::random(6).'@example.isp',
            'role' => $role,
            'tenant_id' => $tenantId,
            'status' => 'active',
        ]);

        return $user;
    }

    public function test_all_filament_widgets_override_can_view_and_fail_closed(): void
    {
        $files = glob(app_path('Filament/Widgets/*.php')) ?: [];
        $this->assertNotEmpty($files, 'Expected at least one Filament widget');

        $widgets = [];
        foreach ($files as $file) {
            $class = 'App\\Filament\\Widgets\\'.basename($file, '.php');
            if (class_exists($class) && is_subclass_of($class, Widget::class)) {
                $widgets[] = $class;
            }
        }

        $this->assertContains(AiCopilotDrawerWidget::class, $widgets);
        $this->assertContains(NocTelemetryStripWidget::class, $widgets);

        auth()->logout();
        foreach ($widgets as $widget) {
            $method = new ReflectionMethod($widget, 'canView');
            $this->assertSame(
                $widget,
                $method->getDeclaringClass()->getName(),
                "{$widget} must explicitly override canView()"
            );
            $this->assertFalse($widget::canView(), "{$widget} must deny unauthenticated users");
        }

        $deniedRoles = [
            RbacService::ROLE_BILLING_CLERK,
            RbacService::ROLE_BILLING_AUDITOR,
            RbacService::ROLE_HR_MANAGER,
            RbacService::ROLE_RESELLER_AGENT,
        ];
        foreach ($widgets as $widget) {
            foreach ($deniedRoles as $role) {
                $this->actingAs($this->makeUser($role, 1));
                $this->assertFalse($widget::canView(), "{$widget} must deny {$role}");
            }

            $this->actingAs($this->makeUser(RbacService::ROLE_TENANT_ADMIN, null));
            $this->assertFalse($widget::canView(), "{$widget} must deny null-tenant TenantAdmin");

            $this->actingAs($this->makeUser(RbacService::ROLE_NOC_ENGINEER, null));
            $this->assertFalse($widget::canView(), "{$widget} must deny null-tenant NocEngineer");

            $allowedRoles = [
                RbacService::ROLE_SUPER_ADMIN,
                RbacService::ROLE_TENANT_ADMIN,
                RbacService::ROLE_NOC_ENGINEER,
            ];
            foreach ($allowedRoles as $role) {
                $this->actingAs($this->makeUser($role, 1));
                $this->assertTrue($widget::canView(), "{$widget} should allow {$role} with tenant_id=1");
            }
        }
    }

    public function test_widgets_have_no_hardcoded_tenant_fallback_and_scope_queries(): void
    {
        $stripSrc = (string) file_get_contents(app_path('Filament/Widgets/NocTelemetryStripWidget.php'));
        $copilotSrc = (string) file_get_contents(app_path('Filament/Widgets/AiCopilotDrawerWidget.php'));

        $this->assertStringNotContainsString('?? 1', $stripSrc);
        $this->assertStringNotContainsString('?? 1', $copilotSrc);
        $this->assertStringContainsString("where('tenant_id', \$tenantId)", $stripSrc);
        $this->assertStringContainsString("where('subscribers.tenant_id', \$tenantId)", $stripSrc);
        $this->assertStringContainsString("where('tenant_id', (int) \$tenantId)", $copilotSrc);
    }
}
