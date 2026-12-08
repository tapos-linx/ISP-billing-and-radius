<?php

declare(strict_types=1);

namespace Tests\Feature\SelfCare;

use App\Models\User;
use App\Services\Auth\TotpService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * P1-02: Self-care 2FA verification.
 *
 * Replaces the accept-any-code-except-000000 bypass with real time-bound
 * TOTP verification bound to the authenticated user, plus rate limiting.
 */
class TwoFactorTest extends TestCase
{
    use DatabaseTransactions;

    public function test_rejects_any_code_when_no_2fa_secret_enrolled(): void
    {
        $user = User::firstOrCreate(
            ['email' => 'no2fa.p1.02@example.isp'],
            ['name' => 'No 2FA', 'password' => bcrypt('password'), 'tenant_id' => 1, 'role' => 'ResellerAgent', 'status' => 'active'],
        );

        $this->actingAs($user);

        $response = $this->postJson('/two-factor-challenge', ['code' => '000000']);
        $response->assertStatus(422);

        $response = $this->postJson('/two-factor-challenge', ['code' => '123456']);
        $response->assertStatus(422);
        $response->assertJsonFragment(['error' => 'No 2FA secret enrolled for this account.']);
    }

    public function test_accepts_valid_totp_token_and_rejects_invalid_one(): void
    {
        $user = User::firstOrCreate(
            ['email' => 'totp.p1.02@example.isp'],
            ['name' => 'TOTP User', 'password' => bcrypt('password'), 'tenant_id' => 1, 'role' => 'ResellerAgent', 'status' => 'active'],
        );

        $secret = TotpService::generateSecret();
        $user->two_factor_secret = $secret;
        $user->save();

        $validCode = TotpService::generate($user->fresh()->two_factor_secret);

        $this->actingAs($user);

        $response = $this->postJson('/two-factor-challenge', ['code' => $validCode]);
        $response->assertStatus(200);
        $response->assertJson(['status' => 'authenticated']);
        $this->assertTrue($this->app['session']->get('2fa_verified'));

        $bad = $this->postJson('/two-factor-challenge', ['code' => '000000']);
        $bad->assertStatus(422);
        $bad->assertJsonFragment(['error' => 'Invalid authentication code.']);
    }

    public function test_2fa_verified_is_bound_to_authenticated_user(): void
    {
        $user = User::firstOrCreate(
            ['email' => 'bound.p1.02@example.isp'],
            ['name' => 'Bound User', 'password' => bcrypt('password'), 'tenant_id' => 1, 'role' => 'ResellerAgent', 'status' => 'active'],
        );
        $user->two_factor_secret = TotpService::generateSecret();
        $user->save();

        $this->actingAs($user);
        $code = TotpService::generate($user->fresh()->two_factor_secret);

        $this->postJson('/two-factor-challenge', ['code' => $code]);

        $this->assertTrue($this->app['session']->get('2fa_verified_'.$user->id));
        $this->assertTrue($this->app['session']->get('2fa_verified'));
    }

    public function test_rate_limits_repeated_2fa_failures(): void
    {
        $user = User::firstOrCreate(
            ['email' => 'ratelimit.p1.02@example.isp'],
            ['name' => 'Rate Limit', 'password' => bcrypt('password'), 'tenant_id' => 1, 'role' => 'ResellerAgent', 'status' => 'active'],
        );
        $user->two_factor_secret = TotpService::generateSecret();
        $user->save();

        $this->actingAs($user);

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/two-factor-challenge', ['code' => '000000']);
        }

        $response = $this->postJson('/two-factor-challenge', ['code' => '000000']);
        $response->assertStatus(429);
        $response->assertJsonFragment(['error' => 'Too many 2FA attempts. Try again later.']);
    }

    public function test_2fa_challenge_requires_authentication(): void
    {
        $response = $this->postJson('/two-factor-challenge', ['code' => '123456']);

        $this->assertTrue(in_array($response->status(), [302, 401], true), 'Unexpected status: '.$response->status());
    }

    public function test_toggle_two_factor_requires_authentication_and_persists(): void
    {
        $response = $this->postJson('/self-care/2fa/toggle');
        $this->assertTrue(in_array($response->status(), [302, 401], true));

        $user = User::firstOrCreate(
            ['email' => 'toggle.p1.02@example.isp'],
            ['name' => 'Toggle', 'password' => bcrypt('password'), 'tenant_id' => 1, 'role' => 'ResellerAgent', 'status' => 'active'],
        );

        $this->actingAs($user);
        $response = $this->postJson('/self-care/2fa/toggle');
        $response->assertStatus(200);
        $this->assertTrue($user->fresh()->two_factor_enabled);
        $response = $this->postJson('/self-care/2fa/toggle');
        $this->assertFalse($user->fresh()->two_factor_enabled);
    }
}
