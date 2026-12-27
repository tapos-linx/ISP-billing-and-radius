<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Models\Scopes\TenantScope;
use App\Models\Subscriber;
use App\Models\User;
use App\Services\Tenant\TenantContext;
use Tests\TestCase;

final class TenantScopeMissingContextTest extends TestCase
{
    public function test_scope_denies_missing_context_and_honours_explicit_admin_filter(): void
    {
        // Derived rows isolate the Eloquent predicate from database RLS and fixtures.
        $visible = static fn () => Subscriber::query()
            ->fromRaw('(select 11 as tenant_id union all select 22) as subscribers')
            ->orderBy('tenant_id')->pluck('tenant_id')->all();

        $context = app(TenantContext::class);
        $context->reset();

        try {
            $this->assertSame([], $visible());
            $context->setTenantId(11);
            $this->assertSame([11], $visible());
            $context->setFromUser(null);
            $this->assertSame([], $visible());
            $context->setSuperAdmin(true);
            $this->assertSame([11, 22], $visible());
            $context->setTenantId(22);
            $this->assertSame([22], $visible());
            $context->setTenantId(0);
            $this->assertSame([], $visible());
        } finally {
            $context->reset();
        }
    }

    public function test_login_identity_is_available_before_tenant_binding(): void
    {
        app(TenantContext::class)->reset();
        $this->assertFalse((new User)->hasGlobalScope(TenantScope::class));
    }
}
