<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Support\TokenAbilities;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class AuthController extends Controller
{
    /** A user keeps at most this many live tokens; the oldest ones are revoked first. */
    private const MAX_TOKENS_PER_USER = 10;

    /**
     * bcrypt hash of a throw-away value. It is checked when the e-mail is unknown so that
     * "no such user" takes as long as "wrong password" and cannot be told apart by timing.
     */
    private const DUMMY_HASH = '$2y$12$AbpGycaIA.7kO0djSWba7u2obXaoVwxej8EN9YXzMAeBwuww.zD9O';

    public function issueToken(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => 'required|email|max:255',
            'password' => 'required|string|max:255',
            'device_name' => 'nullable|string|max:100',
        ]);

        /** @var User|null $user */
        $user = User::where('email', Str::lower(trim($data['email'])))->first();

        $passwordOk = Hash::check($data['password'], $user->password ?? self::DUMMY_HASH);

        // One message for every failure (unknown e-mail, wrong password, deactivated account),
        // so the endpoint cannot be used to find out which e-mails have accounts.
        if (! $user || ! $passwordOk || ! $user->is_active) {
            return response()->json([
                'message' => 'The provided credentials are invalid or account is inactive.',
            ], 401);
        }

        // A password alone must not be enough for an account that has 2FA switched on.
        if ($user->two_factor_confirmed_at !== null) {
            return response()->json([
                'message' => 'Two-factor authentication is enabled for this account; API tokens cannot be issued with a password alone.',
            ], 403);
        }

        $deviceName = $data['device_name'] ?? 'api-token';
        $abilities = TokenAbilities::for($user);
        $expiresAt = config('sanctum.expiration') ? now()->addMinutes((int) config('sanctum.expiration')) : null;

        // Logging in again from the same device replaces its token instead of piling up.
        $user->tokens()->where('name', $deviceName)->delete();
        $this->trimOldTokens($user);

        $token = $user->createToken($deviceName, $abilities, $expiresAt)->plainTextToken;

        return response()->json([
            'token' => $token,
            'token_type' => 'Bearer',
            'abilities' => $abilities,
            'expires_at' => $expiresAt?->toIso8601String(),
            'user' => new UserResource($user),
        ]);
    }

    /** Revoke the token that made this request. */
    public function revokeToken(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json([
            'message' => 'Token revoked successfully.',
        ]);
    }

    /** Revoke every token of this user (every device), e.g. after a lost phone. */
    public function revokeAllTokens(Request $request): JsonResponse
    {
        $revoked = $request->user()->tokens()->delete();

        return response()->json([
            'message' => 'All tokens revoked successfully.',
            'revoked' => $revoked,
        ]);
    }

    /** The signed-in user's own tokens ("which devices are logged in?"). Never the secrets. */
    public function listTokens(Request $request): JsonResponse
    {
        $currentId = $request->user()->currentAccessToken()->getKey();

        return response()->json([
            'data' => $request->user()->tokens()->orderByDesc('id')->get()->map(fn ($token) => [
                'id' => $token->id,
                'name' => $token->name,
                'abilities' => $token->abilities,
                'last_used_at' => $token->last_used_at?->toIso8601String(),
                'expires_at' => $token->expires_at?->toIso8601String(),
                'current' => $token->id === $currentId,
            ]),
        ]);
    }

    /**
     * Revoke one token, e.g. a lost phone, without logging out every device. The query goes
     * through the user's own relation, so another person's token id is simply "not found".
     */
    public function destroyToken(Request $request, int $tokenId): JsonResponse
    {
        if (! $request->user()->tokens()->whereKey($tokenId)->delete()) {
            return response()->json(['message' => 'Token not found.'], 404);
        }

        return response()->json(['message' => 'Token revoked successfully.']);
    }

    public function me(Request $request): JsonResponse
    {
        $token = $request->user()->currentAccessToken();

        return response()->json([
            'user' => new UserResource($request->user()),
            'token' => [
                'name' => $token->name ?? null,
                'abilities' => $token->abilities ?? [],
                'expires_at' => ($token->expires_at ?? null)?->toIso8601String(),
            ],
        ]);
    }

    private function trimOldTokens(User $user): void
    {
        $stale = $user->tokens()
            ->orderByDesc('id')
            ->skip(self::MAX_TOKENS_PER_USER - 1)   // leave room for the one about to be created
            ->take(1000)
            ->pluck('id');

        if ($stale->isNotEmpty()) {
            $user->tokens()->whereIn('id', $stale)->delete();
        }
    }
}
