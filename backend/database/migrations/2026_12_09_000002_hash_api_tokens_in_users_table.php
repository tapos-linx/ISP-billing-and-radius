<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Database\Migrations\Migration;

/**
 * P1-03: Hash existing plaintext `api_token` values in-place.
 *
 * One-time, backward-compatible migration: every non-null `api_token` that
 * is not already a 64-character SHA-256 hex digest is treated as plaintext
 * and replaced with its HMAC-SHA256 hash (keyed by the application key).
 * New writes go through `User::setApiTokenAttribute()`, so tokens written
 * after this migration are already hashed. Tokens are rotated after the
 * migration as part of the rollout.
 */
class HashApiTokensInUsersTable extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('users') || ! Schema::hasColumn('users', 'api_token')) {
            return;
        }

        $users = DB::table('users')->whereNotNull('api_token')->get();

        foreach ($users as $user) {
            /** @var mixed $current */
            $current = $user->api_token;

            // Skip null tokens (shouldn't happen given the whereNotNull constraint, but type-safe)
            if ($current === null) {
                continue;
            }

            // Skip tokens already hashed by this migration (64 hex chars).
            /** @var string $current */
            if (preg_match('/^[0-9a-f]{64}$/', $current)) {
                continue;
            }

            DB::table('users')
                ->where('id', $user->id)
                ->update(['api_token' => User::hashApiToken($current)]);
        }
    }

    public function down(): void
    {
        // Intentionally no-op: hashed tokens cannot be restored to plaintext.
        // Rotating/re-issuing tokens is the supported rollback path.
    }
}
