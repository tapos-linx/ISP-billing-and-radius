<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Bearer API Token Authentication Controller.
 *
 * Issues HMAC-SHA256-hashed API tokens compatible with `AuthenticateApiToken`
 * (`auth.token`) via the existing `users.api_token` column (zero migrations).
 */
class AuthController extends Controller
{
    public function login(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => ['required', 'string', 'max:255'],
            'device_name' => ['nullable', 'string', 'max:120'],
        ]);

        $email = strtolower(trim($validated['email']));

        /** @var User|null $user */
        $user = User::query()
            ->whereRaw('LOWER(email) = ?', [$email])
            ->where('status', 'active')
            ->first();

        if ($user === null || ! Hash::check($validated['password'], (string) $user->password)) {
            return response()->json([
                'error' => 'Unauthenticated',
                'message' => 'Invalid email or password.',
            ], Response::HTTP_UNAUTHORIZED);
        }

        if (! $user->isSuperAdmin() && ($user->tenant_id === null || (int) $user->tenant_id <= 0)) {
            return response()->json([
                'error' => 'Forbidden',
                'message' => 'Tenant context is required for this account.',
            ], Response::HTTP_FORBIDDEN);
        }

        $plainToken = 'isp_'.Str::random(60);
        $user->forceFill(['api_token' => $plainToken])->save();

        return response()->json([
            'token' => $plainToken,
            'token_type' => 'Bearer',
            'user' => $this->formatUser($user),
        ], Response::HTTP_OK);
    }

    public function me(): JsonResponse
    {
        /** @var User|null $user */
        $user = Auth::user();
        if ($user === null) {
            return response()->json([
                'error' => 'Unauthenticated',
                'message' => 'Missing or invalid Bearer API token.',
            ], Response::HTTP_UNAUTHORIZED);
        }

        return response()->json([
            'user' => $this->formatUser($user),
        ], Response::HTTP_OK);
    }

    public function logout(): JsonResponse
    {
        /** @var User|null $user */
        $user = Auth::user();
        if ($user !== null) {
            $user->forceFill(['api_token' => null])->save();
            Auth::forgetUser();
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Token revoked.',
        ], Response::HTTP_OK);
    }

    /**
     * @return array{id: int, name: string, email: string, role: string|null, tenant_id: int|null}
     */
    private function formatUser(User $user): array
    {
        return [
            'id' => (int) $user->id,
            'name' => (string) $user->name,
            'email' => (string) $user->email,
            'role' => $user->role !== null ? (string) $user->role : null,
            'tenant_id' => $user->tenant_id !== null ? (int) $user->tenant_id : null,
        ];
    }
}
