<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Http\Middleware\AuthenticateApiToken;
use App\Models\Subscriber;
use App\Models\User;
use App\Services\Tenant\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Tests\TestCase;

require_once __DIR__.'/../../../database/migrations/2026_12_09_000002_hash_api_tokens_in_users_table.php';

/**
 * P1-03: API token at-rest hashing and constant-time verification.
 *
 * Covers:
 *  - User::setApiTokenAttribute() stores an HMAC-SHA256 hash, never plaintext.
 *  - AuthenticateApiToken verifies the presented token via hash_equals.
 *  - Existing plaintext tokens are hashed by the migration.
 *  - SubscriberController@store no longer writes Cleartext-Password to radcheck.
 *
 * Runs entirely in MIKROTIK_MOCK_MODE with no live router/RADIUS/payment calls.
 */
class ApiTokenHashingTest extends TestCase
{
    public function test_hash_api_token_is_sha256_and_never_plaintext(): void
    {
        $plaintext = 'tok_superadmin_carrier_2026';
        $hash = User::hashApiToken($plaintext);

        $this->assertNotEquals($plaintext, $hash);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $hash);
        $this->assertSame($hash, User::hashApiToken($plaintext), 'hash must be deterministic');
    }

    public function test_user_stores_hashed_api_token_and_verifies_constant_time(): void
    {
        $plaintext = 'tok_test_user_2026';
        // api_token is intentionally removed from $fillable; set it via the explicit setter.
        $user = User::create([
            'name' => 'Token Hash User',
            'email' => 'tok_user_'.Str::random(6).'@example.com',
            'password' => Hash::make('password'),
            'role' => 'ResellerAgent',
            'status' => 'active',
            'tenant_id' => 1,
        ]);
        $user->api_token = $plaintext; // triggers setApiTokenAttribute() mutator
        $user->save();

        $this->assertNotEquals($plaintext, $user->api_token, 'api_token must not be stored plaintext');
        $this->assertTrue($user->verifyApiToken($plaintext), 'correct token must verify');
        $this->assertFalse($user->verifyApiToken('wrong_token_2026'), 'wrong token must not verify');
        $this->assertFalse($user->verifyApiToken(null), 'null token must not verify');
    }

    public function test_authenticate_api_token_accepts_plaintext_and_rejects_wrong(): void
    {
        $plaintext = 'tok_middleware_test_2026';
        // api_token is set via the explicit setter (mutator), not mass assignment.
        $user = User::create([
            'name' => 'Middleware User',
            'email' => 'tok_mw_'.Str::random(6).'@example.com',
            'password' => Hash::make('password'),
            'role' => 'SuperAdmin',
            'status' => 'active',
            'tenant_id' => null,
        ]);
        $user->api_token = $plaintext;
        $user->save();

        $this->assertNotNull($user->id);

        $middleware = new AuthenticateApiToken(app(TenantContext::class));
        $next = fn (Request $request): SymfonyResponse => new SymfonyResponse('ok', SymfonyResponse::HTTP_OK);

        // Correct Bearer token passes through to the next handler.
        $request = Request::create('/', 'GET', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer '.$plaintext]);
        $response = $middleware->handle($request, $next);
        $this->assertSame(SymfonyResponse::HTTP_OK, $response->getStatusCode());

        // Wrong token is rejected with 401 Unauthorized (never plaintext match).
        $request = Request::create('/', 'GET', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer wrong_token']);
        $response = $middleware->handle($request, $next);
        $this->assertSame(SymfonyResponse::HTTP_UNAUTHORIZED, $response->getStatusCode());
        $this->assertStringContainsString('Invalid or expired API token', $response->getContent());

        // Missing token is rejected with 401.
        $request = Request::create('/', 'GET');
        $response = $middleware->handle($request, $next);
        $this->assertSame(SymfonyResponse::HTTP_UNAUTHORIZED, $response->getStatusCode());
    }

    public function test_migration_hashes_existing_plaintext_api_tokens(): void
    {
        $email = 'tok_mig_'.Str::random(6).'@example.com';
        $plaintext = 'plaintext_migration_token_2026';

        // Simulate pre-migration data: plaintext token stored directly in DB.
        DB::table('users')->insert([
            'name' => 'Migration User',
            'email' => $email,
            'password' => Hash::make('password'),
            'role' => 'ResellerAgent',
            'status' => 'active',
            'tenant_id' => 1,
            'api_token' => $plaintext,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertDatabaseHas('users', ['email' => $email, 'api_token' => $plaintext]);

        // Run the migration one-time hash.
        (new \HashApiTokensInUsersTable)->up();

        $user = DB::table('users')->where('email', $email)->first();
        $this->assertNotNull($user);
        $this->assertNotEquals($plaintext, $user->api_token, 'plaintext token must be replaced by hash');
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $user->api_token);

        // A User model loaded from the hashed value must still verify the plaintext.
        $eloquent = User::where('email', $email)->first();
        $this->assertNotNull($eloquent);
        $this->assertTrue($eloquent->verifyApiToken($plaintext));
        $this->assertFalse($eloquent->verifyApiToken('wrong_token_2026'));
    }

    public function test_subscriber_controller_store_no_longer_writes_cleartext_password(): void
    {
        // SuperAdmin actor with a valid API token (auth.token middleware guards the route).
        $plaintext = 'tok_sub_controller_2026';
        // api_token is set via the explicit setter (mutator), not mass assignment.
        $actor = User::create([
            'name' => 'Sub Controller Actor',
            'email' => 'tok_sub_actor_'.Str::random(6).'@example.com',
            'password' => Hash::make('password'),
            'role' => 'SuperAdmin',
            'status' => 'active',
            'tenant_id' => null,
        ]);
        $actor->api_token = $plaintext;
        $actor->save();

        $username = 'tok_sub_'.Str::random(6);

        $response = $this->withHeader('Authorization', 'Bearer '.$plaintext)
            ->postJson('/api/v1/subscribers', [
                'username' => $username,
                'password' => 'TokSubscriber@2026',
                'bandwidth_profile' => '20M/20M',
                'status' => 'active',
            ]);

        $this->assertTrue(
            $response->status() === 201 || $response->status() === 200,
            'subscriber store should succeed; got '.$response->status().': '.$response->getContent()
        );

        $subscriber = Subscriber::where('username', $username)->first();
        $this->assertNotNull($subscriber);

        $radcheck = DB::table('radcheck')->where('subscriber_id', $subscriber->subscriber_id)->first();
        $this->assertNotNull($radcheck, 'radcheck credential row must exist');
        $this->assertSame('SSHA-Password', $radcheck->attribute, 'attribute must be hashed SSHA-Password, not Cleartext-Password');
        $this->assertNotEquals('TokSubscriber@2026', $radcheck->value, 'password must not be stored plaintext');
        $this->assertStringStartsWith('{SSHA}', $radcheck->value);
    }
}
