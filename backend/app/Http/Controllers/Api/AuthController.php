<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\LoginRequest;
use App\Http\Requests\RegisterRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Bearer-token authentication for the mobile app (Laravel Sanctum).
 * The first account ever registered becomes the lab administrator.
 */
class AuthController extends Controller
{
    public function register(RegisterRequest $request): JsonResponse
    {
        $user = DB::transaction(function () use ($request) {
            DB::statement('select pg_advisory_xact_lock(4242001)');
            $isFirst = User::query()->doesntExist();

            if (! $isFirst && ! config('lab.registration_open')) {
                abort(403, 'Registration is closed. Ask the lab administrator for an account.');
            }

            $user = User::query()->create($request->safe()->only(['name', 'email', 'password']));
            $user->forceFill(['is_admin' => $isFirst])->save();

            return $user;
        });

        return $this->tokenResponse($user, $request->validated('device_name'), 201);
    }

    public function login(LoginRequest $request): JsonResponse
    {
        return $this->tokenResponse($request->authenticatedUser(), $request->validated('device_name'));
    }

    public function me(Request $request): UserResource
    {
        return new UserResource($request->user());
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json(['message' => 'Signed out.']);
    }

    private function tokenResponse(User $user, ?string $deviceName, int $status = 200): JsonResponse
    {
        $minutes = (int) config('sanctum.expiration');
        $token = $user->createToken($deviceName ?: 'mobile', ['*'], $minutes > 0 ? now()->addMinutes($minutes) : null);

        return response()->json([
            'token' => $token->plainTextToken,
            'token_type' => 'Bearer',
            'expires_at' => $token->accessToken->expires_at?->toIso8601ZuluString(),
            'user' => new UserResource($user),
        ], $status);
    }
}
