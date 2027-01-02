<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Filament\Widgets\ExecutiveKpiOverviewWidget;
use App\Filament\Widgets\RevenueTrendChartWidget;
use App\Services\Rbac\RbacService;
use Filament\Pages\Dashboard;
use Filament\Widgets\Widget;
use Illuminate\Contracts\Support\Htmlable;

/**
 * Crimson Obsidian Phase 2A — Executive Dashboard page.
 *
 * Registered as an extension of the default Dashboard: it reuses the
 * package dashboard view (no new blade files), preserves the existing
 * Dashboard route, and renders only read-only executive widgets backed by
 * ExecutiveKpiProjectionService.
 */
class ExecutiveDashboard extends Dashboard
{
    protected static ?string $slug = 'executive-dashboard';

    protected static string $routePath = 'executive-dashboard';

    protected static ?string $navigationIcon = 'heroicon-o-chart-bar';

    protected static ?int $navigationSort = -1;

    /**
     * Fail-closed role and tenant access gate.
     */
    public static function canAccess(): bool
    {
        $user = auth()->user();
        if ($user === null) {
            return false;
        }

        $rbac = app(RbacService::class);
        $role = $rbac->normalizeRole($user->role);

        if ($role === RbacService::ROLE_SUPER_ADMIN) {
            return true;
        }

        if (! in_array($role, [
            RbacService::ROLE_TENANT_ADMIN,
            RbacService::ROLE_NOC_ENGINEER,
        ], true)) {
            return false;
        }

        return $user->tenant_id !== null;
    }

    public static function getNavigationGroup(): ?string
    {
        return __('crimson_obsidian.navigation.group');
    }

    public static function getNavigationLabel(): string
    {
        return __('crimson_obsidian.executive_dashboard.navigation_label');
    }

    public function getTitle(): string|Htmlable
    {
        return __('crimson_obsidian.executive_dashboard.title');
    }

    /**
     * @return array<class-string<Widget>>
     */
    public function getWidgets(): array
    {
        return [
            ExecutiveKpiOverviewWidget::class,
            RevenueTrendChartWidget::class,
        ];
    }

    public function getColumns(): int|string|array
    {
        return 2;
    }
}
