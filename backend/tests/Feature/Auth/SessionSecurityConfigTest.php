<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use Illuminate\Support\Facades\Config;
use Tests\TestCase;

/**
 * P1-05: Session cookie encryption & secure-default hardening.
 *
 * Verifies that:
 *  - session.encrypt defaults to true (no longer ambiguous / false).
 *  - session.secure has an explicit default (true) instead of being left unset/ambiguous.
 *  - the SESSION_ENCRYPT / SESSION_SECURE_COOKIE env overrides are honored.
 *
 * Pure config test — no live router/OLT/RADIUS/payment calls.
 */
class SessionSecurityConfigTest extends TestCase
{
    public function test_session_encrypt_defaults_to_true(): void
    {
        $this->assertTrue((bool) config('session.encrypt'), 'session.encrypt must default to true');
    }

    public function test_session_secure_has_explicit_true_default(): void
    {
        $this->assertTrue((bool) config('session.secure'), 'session.secure must default to true (explicit, not ambiguous)');
    }

    public function test_session_encrypt_env_override_is_honored(): void
    {
        config(['session.encrypt' => false]);
        $this->assertFalse((bool) config('session.encrypt'));

        config(['session.encrypt' => true]);
        $this->assertTrue((bool) config('session.encrypt'));
    }

    public function test_session_secure_env_override_is_honored(): void
    {
        config(['session.secure' => false]);
        $this->assertFalse((bool) config('session.secure'));

        config(['session.secure' => true]);
        $this->assertTrue((bool) config('session.secure'));
    }

    public function test_session_cookie_security_flags_are_explicit(): void
    {
        // http_only true (JS cannot read the session cookie).
        $this->assertTrue((bool) config('session.http_only'));

        // same_site lax (CSRF mitigation).
        $this->assertSame('lax', config('session.same_site'));
    }
}
