<?php

declare(strict_types=1);

namespace App\Filament\Resources\IpamDashboard;

use App\Filament\Resources\IpamDashboard\Pages\IndexPage;
use App\Models\IpPool;
use Filament\Panel;
use Filament\Resources\Resource;

class IpamDashboard extends Resource
{
    protected static ?string $model = IpPool::class;

    protected static ?string $navigationIcon = 'heroicon-o-dashboard';

    protected static ?string $navigationGroup = 'Network & IPAM';

    protected static ?int $navigationSort = 3;

    public static function canViewAny(): bool
    {
        return true;
    }

    public static function getNavigationLabel(): string
    {
        return 'IPAM Dashboard';
    }

    public static function getNavigationBadge(): ?string
    {
        return null;
    }

    public static function register(Panel $panel): void
    {
        $panel->pages([
            IndexPage::class,
        ]);
    }
}
