<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * Role Model
 *
 * Represents a role in the RBAC system with associated permissions.
 */
class Role extends Model
{
    use BelongsToTenant;
    use HasFactory;

    protected $table = 'roles';

    protected $fillable = [
        'tenant_id',
        'name',
        'display_name',
        'description',
        'is_system',
    ];

    protected $casts = [
        'tenant_id' => 'integer',
        'is_system' => 'boolean',
    ];

    /**
     * Permissions associated with this role.
     */
    public function permissions(): BelongsToMany
    {
        return $this->belongsToMany(Permission::class, 'role_permission')
            ->withTimestamps();
    }

    /**
     * Users with this role.
     */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'user_role')
            ->withTimestamps();
    }

    /**
     * Check if role has a specific permission.
     */
    public function hasPermission(string $permission): bool
    {
        return $this->permissions()->where('name', $permission)->exists()
            || $this->permissions()->where('name', $this->getWildcardPermission($permission))->exists();
    }

    /**
     * Get wildcard permission for a specific permission.
     */
    protected function getWildcardPermission(string $permission): string
    {
        $parts = explode('.', $permission, 2);
        if (count($parts) === 2) {
            return $parts[0].'.*';
        }

        return $permission;
    }

    /**
     * Scope to system roles.
     */
    public function scopeSystem(Builder $query): Builder
    {
        return $query->where('is_system', true);
    }

    /**
     * Scope to custom (non-system) roles.
     */
    public function scopeCustom(Builder $query): Builder
    {
        return $query->where('is_system', false);
    }

    /**
     * Scope to tenant-specific roles.
     */
    public function scopeForTenant(Builder $query, int $tenantId): Builder
    {
        return $query->where(function (Builder $q) use ($tenantId) {
            $q->where('tenant_id', $tenantId)
                ->orWhereNull('tenant_id');
        });
    }
}
