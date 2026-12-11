<?php

namespace App\Modules\AccessControl\Services;

use App\Modules\AccessControl\Models\Permission;
use App\Modules\AccessControl\Models\Role;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Core\Exceptions\BusinessRuleException;
use Illuminate\Support\Facades\DB;

class RoleService
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
        private readonly PermissionResolver $permissionResolver,
    ) {}

    /**
     * @param  array{code: string, name: string, description?: string|null, permissions?: list<string>}  $data
     */
    public function create(array $data): Role
    {
        return DB::transaction(function () use ($data): Role {
            $role = Role::query()->create([
                'code' => $data['code'],
                'name' => $data['name'],
                'description' => $data['description'] ?? null,
                'is_system' => false,
            ]);
            $this->auditLogger->record('role_created', 'access_control', $role, newValues: $role->only(['code', 'name']));
            $this->syncPermissions($role, $data['permissions'] ?? []);

            return $role;
        });
    }

    /**
     * @param  array{name?: string, description?: string|null, permissions?: list<string>}  $data
     */
    public function update(Role $role, array $data): Role
    {
        $this->guardEditable($role);

        return DB::transaction(function () use ($role, $data): Role {
            $role->fill(array_intersect_key($data, array_flip(['name', 'description'])));
            if ($role->isDirty()) {
                $this->auditLogger->recordModelChanges('role_updated', 'access_control', $role);
                $role->save();
            }
            if (array_key_exists('permissions', $data)) {
                $this->syncPermissions($role, $data['permissions']);
            }

            return $role;
        });
    }

    /**
     * @param  list<string>  $permissionCodes
     */
    public function syncPermissions(Role $role, array $permissionCodes): void
    {
        $this->guardEditable($role);

        $permissions = Permission::query()->whereIn('code', $permissionCodes)->pluck('id', 'code');
        $unknown = array_diff(array_unique($permissionCodes), $permissions->keys()->all());
        if ($unknown !== []) {
            throw new BusinessRuleException('UNKNOWN_PERMISSION', 'Unknown permissions: '.implode(', ', $unknown));
        }

        $before = $role->permissions()->pluck('code')->sort()->values()->all();
        $role->permissions()->sync($permissions->values()->all());
        $after = $permissions->keys()->sort()->values()->all();

        if ($before !== $after) {
            $this->auditLogger->record('role_permissions_changed', 'access_control', $role, ['permissions' => $before], ['permissions' => $after]);
        }

        $this->permissionResolver->flush();
    }

    private function guardEditable(Role $role): void
    {
        if ($role->code === Role::SUPER_ADMINISTRATOR) {
            throw new BusinessRuleException('SYSTEM_ROLE_LOCKED', 'The super administrator role cannot be modified.', status: 403);
        }
    }
}
