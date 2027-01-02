<?php

declare(strict_types=1);

namespace App\Providers\Filament;

use App\Filament\BankReconciliation\BankReconciliationPage;
use App\Filament\BankReconciliation\Pages\ImportBankStatementPage;
use App\Filament\Pages\ExecutiveDashboard;
use App\Filament\Pages\NocCommandCenter;
use App\Filament\Widgets\AiCopilotDrawerWidget;
use App\Filament\Widgets\ExecutiveKpiOverviewWidget;
use App\Filament\Widgets\NocTelemetryStripWidget;
use App\Filament\Widgets\RevenueTrendChartWidget;
use App\Http\Middleware\BindFilamentTenantPostgresGuc;
use App\Models\Tenant;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Pages;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\View\PanelsRenderHook;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->login()
            ->brandName(config('app.name', 'ISP Billing'))
            ->tenant(Tenant::class)
            ->tenantMiddleware([
                BindFilamentTenantPostgresGuc::class,
            ], isPersistent: true)
            ->brandLogo(asset('images/sb-networks-logo.svg'))
            ->brandLogoHeight('2.75rem')
            ->favicon(asset('images/sb-networks-favicon.svg'))
            ->colors([
                'primary' => Color::hex('#DC2626'),
                'danger' => Color::hex('#FF667B'),
                'info' => Color::hex('#60A5FA'),
                'success' => Color::hex('#34D399'),
                'warning' => Color::hex('#FBBF24'),
                'gray' => Color::Zinc,
            ])
            ->font('Inter')
            ->darkMode(true)
            ->sidebarCollapsibleOnDesktop()
            ->maxContentWidth('full')
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\\Filament\\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\\Filament\\Pages')
            ->discoverPages(in: app_path('Filament/BankReconciliation/Pages'), for: 'App\\Filament\\BankReconciliation\\Pages')
            ->pages([
                Pages\Dashboard::class,
                ExecutiveDashboard::class,
                BankReconciliationPage::class,
                ImportBankStatementPage::class,
                NocCommandCenter::class,
            ])
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\\Filament\\Widgets')
            ->widgets([
                ExecutiveKpiOverviewWidget::class,
                RevenueTrendChartWidget::class,
                NocTelemetryStripWidget::class,
                AiCopilotDrawerWidget::class,
            ])
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                VerifyCsrfToken::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                Authenticate::class,
            ])
            ->renderHook(
                PanelsRenderHook::HEAD_END,
                fn () => '<link rel="stylesheet" href="'.asset('css/sb-noc-theme.css?v=20261205').'">'
                    .'<link rel="stylesheet" href="'.asset('css/crimson-obsidian-theme.css?v=20261231').'">'
            );
    }
}
