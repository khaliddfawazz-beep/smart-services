<?php

namespace App\Http\Controllers\Api;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\LoginRequest;
use App\Http\Requests\Api\RegisterRequest;
use App\Http\Requests\Api\UpdateUserPasswordRequest;
use App\Http\Requests\Api\UpdateUserProfileRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * @see https://laravel.com/docs/12.x/sanctum#issuing-api-tokens
 * @see https://laravel.com/docs/12.x/validation#form-request-validation
 */
class AuthController extends Controller
{
    public function register(RegisterRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $user = User::query()->create([
            'name' => $validated['full_name'],
            'email' => $validated['email'],
            'student_id' => $validated['student_id'],
            'password' => $validated['password'],
            'role' => UserRole::STUDENT,
        ]);

        return response()->json([
            'token' => $user->createToken('mobile')->plainTextToken,
            'user' => new UserResource($user),
        ], 201);
    }

    public function login(LoginRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $user = User::query()->where('email', $validated['email'])->first();

        if (! $user || ! Hash::check($validated['password'], $user->password) || $user->role !== UserRole::STUDENT) {
            return response()->json([
                'code' => 'invalid_credentials',
                'message' => __('api.errors.invalid_credentials'),
            ], 401);
        }

        return response()->json([
            'token' => $user->createToken('mobile')->plainTextToken,
            'user' => new UserResource($user),
        ]);
    }

    public function logout(Request $request): JsonResponse|Response
    {
        $token = $request->user()->currentAccessToken();

        if ($token instanceof PersonalAccessToken) {
            $token->delete();
        }

        return response()->noContent();
    }

    public function user(Request $request): JsonResponse
    {
        return response()->json([
            'user' => new UserResource($request->user()),
        ]);
    }

    public function updateProfile(UpdateUserProfileRequest $request): JsonResponse
    {
        $user = $request->user();
        $user->forceFill(['name' => $request->validated('full_name')])->save();

        return response()->json([
            'user' => new UserResource($user),
        ]);
    }

    public function updatePassword(UpdateUserPasswordRequest $request): Response
    {
        $user = $request->user();
        $password = $request->validated('password');

        DB::transaction(function () use ($user, $password): void {
            $user->forceFill(['password' => $password])->save();
            $user->tokens()->delete();
        });

        return response()->noContent();
    }
}
