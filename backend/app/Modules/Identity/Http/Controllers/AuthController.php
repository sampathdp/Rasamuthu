<?php

namespace App\Modules\Identity\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\AccessControl\Services\PermissionResolver;
use App\Modules\Core\Http\ApiResponse;
use App\Modules\Identity\Http\Requests\ChangePasswordRequest;
use App\Modules\Identity\Http\Requests\LoginRequest;
use App\Modules\Identity\Http\Resources\UserResource;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Services\AuthenticationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * @tags Authentication
 */
class AuthController extends Controller
{
    public function __construct(
        private readonly AuthenticationService $authentication,
        private readonly PermissionResolver $permissions,
    ) {}

    /**
     * Sign in and obtain a bearer token.
     *
     * @unauthenticated
     */
    public function login(LoginRequest $request): JsonResponse
    {
        $result = $this->authentication->login(
            $request->string('login')->toString(),
            $request->string('password')->toString(),
            $request->string('device_name')->toString(),
            $request->ip(),
            $request->userAgent(),
            $request->input('device_identifier'),
        );

        return ApiResponse::success([
            'token_type' => 'Bearer',
            'access_token' => $result['token']->plainTextToken,
            'expires_at' => $result['token']->accessToken->expires_at?->toIso8601ZuluString(),
            'user' => new UserResource($result['user']->load('roles')),
            'permissions' => $this->permissions->permissionsFor($result['user']),
        ]);
    }

    /**
     * Revoke the current token.
     */
    public function logout(Request $request): JsonResponse
    {
        $this->authentication->logout($this->user($request));

        return ApiResponse::success(['signed_out' => true]);
    }

    /**
     * The authenticated user with roles and effective permissions.
     */
    public function me(Request $request): JsonResponse
    {
        $user = $this->user($request)->load('roles');

        return ApiResponse::success([
            'user' => new UserResource($user),
            'permissions' => $this->permissions->permissionsFor($user),
            'is_super_administrator' => $user->isSuperAdministrator(),
        ]);
    }

    /**
     * Change own password. Other sessions are revoked.
     */
    public function changePassword(ChangePasswordRequest $request): JsonResponse
    {
        $this->authentication->changePassword(
            $this->user($request),
            $request->string('current_password')->toString(),
            $request->string('password')->toString(),
        );

        return ApiResponse::success(['password_changed' => true]);
    }

    private function user(Request $request): User
    {
        /** @var User */
        return $request->user();
    }
}
