<?php

namespace App\Modules\Identity\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Core\Http\ApiResponse;
use App\Modules\Core\Http\ListQuery;
use App\Modules\Identity\Http\Requests\StoreUserRequest;
use App\Modules\Identity\Http\Requests\UpdateUserRequest;
use App\Modules\Identity\Http\Resources\UserResource;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Services\UserService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rules\Password;

/**
 * @tags Users
 */
class UserController extends Controller
{
    public function __construct(private readonly UserService $users) {}

    /**
     * List users. `search` matches name, username, email or phone; `role` takes a role code.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $validated = $request->validate(ListQuery::rules(['name', 'username', 'last_login_at', 'created_at'], [
            'status' => ['nullable', 'string', 'max:20'],
            'role' => ['nullable', 'string', 'max:50'],
        ]));

        $query = User::query()
            ->with(['roles', 'defaultBranch'])
            ->when($validated['status'] ?? null, fn ($q, string $status) => $q->where('status', $status))
            ->when($validated['role'] ?? null, fn ($q, string $role) => $q->whereHas('roles', fn ($r) => $r->where('code', $role)));
        ListQuery::search($query, $validated['search'] ?? null, ['name', 'username', 'email', 'phone']);
        ListQuery::sort($query, $validated['sort'] ?? null, 'name');

        return UserResource::collection($query->paginate(ListQuery::perPage($validated)));
    }

    /**
     * Create a user. Giving roles at creation needs roles.manage, the same as changing them later.
     */
    public function store(StoreUserRequest $request): JsonResponse
    {
        $data = $request->validated();
        if (! empty($data['roles']) && ! $request->user()->hasPermission('roles.manage')) {
            throw new BusinessRuleException('FORBIDDEN', 'Assigning roles needs the roles.manage permission.', status: 403);
        }

        $user = $this->users->create($data);

        return ApiResponse::success(new UserResource($user->load(['roles', 'defaultBranch'])), 201);
    }

    public function show(User $user): UserResource
    {
        return new UserResource($user->load(['roles', 'defaultBranch']));
    }

    public function update(UpdateUserRequest $request, User $user): UserResource
    {
        return new UserResource($this->users->update($user, $request->validated())->load(['roles', 'defaultBranch']));
    }

    /**
     * Replace the user's roles.
     */
    public function syncRoles(Request $request, User $user): UserResource
    {
        $validated = $request->validate([
            'roles' => ['present', 'array'],
            'roles.*' => ['string', 'exists:roles,code'],
        ]);

        $this->users->syncRoles($user, $validated['roles']);

        return new UserResource($user->load(['roles', 'defaultBranch']));
    }

    /**
     * Issue a temporary password (user must change it at next sign-in).
     */
    public function resetPassword(Request $request, User $user): JsonResponse
    {
        $validated = $request->validate([
            'temporary_password' => ['required', 'string', Password::min(10)->letters()->mixedCase()->numbers()],
        ]);

        $this->users->resetPassword($user, $validated['temporary_password']);

        return ApiResponse::success(['password_reset' => true]);
    }
}
