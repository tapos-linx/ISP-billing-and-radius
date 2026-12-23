<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\Rbac\RbacService;
use Database\Factories\UserFactory;
use Filament\Models\Contracts\FilamentUser;
use Filament\Models\Contracts\HasTenants;
use Filament\Panel;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Collection;

class User extends Authenticatable implements FilamentUser, HasTenants
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'tenant_id',
        'role',
        'status',
    ];

    /**
     * Hash the API token at rest before persisting.
     *
     * API tokens are never stored plaintext. The token is HMAC-SHA256
     * keyed by the application key so a single lookup by the derived hash
     * is possible while verification stays constant-time (hash_equals).
     */
    public function setApiTokenAttribute(?string $value): void
    {
        $this->attributes['api_token'] = $value === null
            ? null
            : hash_hmac('sha256', $value, (string) config('app.key'));
    }

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'api_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'tenant_id' => 'integer',
            'two_factor_secret' => 'encrypted',
            'two_factor_enabled' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'tenant_id');
    }

    /**
     * Roles assigned to this user.
     */
    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class, 'user_role');
    }

    /**
     * Filament tenant contract: the tenant-scoped admin panel resolves
     * /admin/{tenant}/{slug} through this method, so a user that does not
     * implement it aborts 404 on every real panel page.
     *
     * A SuperAdmin can reach every tenant (platform-wide operator); every other
     * role is confined to the tenant its own tenant_id points at.
     */
    public function canAccessTenant(Model $tenant): bool
    {
        return $this->isSuperAdmin() || (int) $this->tenant_id === (int) $tenant->getKey();
    }

    /**
     * Tenants this user may switch into through the panel tenant switcher.
     */
    public function getTenants(Panel $panel): Collection
    {
        if ($this->isSuperAdmin()) {
            return Tenant::query()->orderBy('id')->get();
        }

        return $this->tenant ? Collection::make([$this->tenant]) : Collection::make();
    }

    public function isSuperAdmin(): bool
    {
        return $this->role === RbacService::ROLE_SUPER_ADMIN;
    }

    public function isTenantAdmin(): bool
    {
        return $this->role === RbacService::ROLE_TENANT_ADMIN;
    }

    public function isNocEngineer(): bool
    {
        return $this->role === RbacService::ROLE_NOC_ENGINEER;
    }

    public function isResellerAgent(): bool
    {
        return $this->role === RbacService::ROLE_RESELLER_AGENT;
    }

    public function isBillingAuditor(): bool
    {
        return $this->role === RbacService::ROLE_BILLING_AUDITOR;
    }

    public function isBillingClerk(): bool
    {
        return $this->role === RbacService::ROLE_BILLING_CLERK;
    }

    public function hasRole(string $role): bool
    {
        return $this->role === $role;
    }

    public function hasAnyRole(array $roles): bool
    {
        return in_array($this->role, $roles, true);
    }

    public function canAccess(string $permission, ?Model $resource = null): bool
    {
        return app(RbacService::class)->can($this, $permission, $resource);
    }

    public function canAccessPanel(Panel $panel): bool
    {
        // SuperAdmin always has access
        if ($this->role === RbacService::ROLE_SUPER_ADMIN) {
            return true;
        }

        // Allow TenantAdmin access to admin panel in both local and production
        if ($this->role === RbacService::ROLE_TENANT_ADMIN) {
            return true;
        }

        // Allow NocEngineer access
        if ($this->role === RbacService::ROLE_NOC_ENGINEER) {
            return true;
        }

        // Allow BillingAuditor access
        if ($this->role === RbacService::ROLE_BILLING_AUDITOR) {
            return true;
        }

        // Allow BillingClerk access
        if ($this->role === RbacService::ROLE_BILLING_CLERK) {
            return true;
        }

        // Allow ResellerAgent access
        if ($this->role === RbacService::ROLE_RESELLER_AGENT) {
            return true;
        }

        // Default deny for other roles
        return false;
    }

    /**
     * Compute the at-rest HMAC-SHA256 hash of a plaintext API token.
     */
    public static function hashApiToken(string $token): string
    {
        return hash_hmac('sha256', $token, (string) config('app.key'));
    }

    /**
     * Verify a plaintext API token against the stored hash in constant time.
     */
    public function verifyApiToken(?string $token): bool
    {
        if ($token === null || $token === '' || $this->api_token === null) {
            return false;
        }

        return hash_equals($this->api_token, static::hashApiToken($token));
    }
}
