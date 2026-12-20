<?php

declare(strict_types=1);

namespace App\Filament\Resources\IpamDashboard;

use App\Filament\Resources\IpamDashboard\Pages\IndexPage;
use App\Models\IpPool;
use App\Services\Rbac\RbacService;
use Filament\Resources\Resource;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

class IpamDashboard extends Resource
{
    protected static ?string $model = IpPool::class;

    protected static ?string $navigationIcon = 'heroicon-o-squares-2x2';

    protected static ?string $navigationGroup = 'Network & IPAM';

    protected static ?int $navigationSort = 3;

    /**
     * Fail-closed role and tenant access gate for the IPAM Dashboard.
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

    public static function canViewAny(): bool
    {
        return self::canAccess();
    }

    public static function canCreate(): bool
    {
        return Gate::allows('create', IpPool::class);
    }

    public static function canEdit(Model $record): bool
    {
        return Gate::allows('update', $record);
    }

    public static function canDelete(Model $record): bool
    {
        return Gate::allows('delete', $record);
    }

    public static function canDeleteAny(): bool
    {
        return Gate::allows('deleteAny', IpPool::class);
    }

    /**
     * @return Builder<IpPool>
     */
    public static function getEloquentQuery(): Builder
    {
        /** @var Builder<IpPool> $query */
        $query = parent::getEloquentQuery();
        $user = auth()->user();

        if ($user === null) {
            return $query->whereRaw('1 = 0');
        }

        if (app(RbacService::class)->normalizeRole($user->role) === RbacService::ROLE_SUPER_ADMIN) {
            return $query;
        }

        if ($user->tenant_id === null) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where('tenant_id', (int) $user->tenant_id);
    }

    public static function getNavigationLabel(): string
    {
        return 'IPAM Dashboard';
    }

    public static function getNavigationBadge(): ?string
    {
        return null;
    }

    public static function getPages(): array
    {
        return [
            'index' => IndexPage::route('/'),
        ];
    }
}
