<?php

namespace Database\Seeders;

use App\Modules\AccessControl\Models\Permission;
use App\Modules\AccessControl\Models\Role;
use App\Modules\AccessControl\Services\PermissionResolver;
use App\Modules\AccessControl\Support\PermissionRegistry;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Synchronises PermissionRegistry into the permissions table and creates the default role
 * templates. Existing roles keep their customised permissions (only created when missing).
 */
class AccessControlSeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function (): void {
            foreach (PermissionRegistry::all() as $code => $description) {
                $parts = explode('.', $code);
                Permission::query()->updateOrCreate(['code' => $code], [
                    'module' => $parts[0],
                    'action' => end($parts),
                    'description' => $description,
                ]);
            }

            Role::query()->firstOrCreate(['code' => Role::SUPER_ADMINISTRATOR], [
                'name' => 'Super Administrator',
                'description' => 'Unrestricted access. Assign to as few people as possible.',
                'is_system' => true,
            ]);

            $permissionIds = Permission::query()->pluck('id', 'code');
            foreach (PermissionRegistry::defaultRoles() as $code => $definition) {
                $role = Role::query()->firstOrNew(['code' => $code]);
                if (! $role->exists) {
                    $role->fill(['name' => $definition['name'], 'is_system' => true])->save();
                    $role->permissions()->sync($permissionIds->only($definition['permissions'])->values()->all());
                }
            }
        });

        app(PermissionResolver::class)->flush();
    }
}
