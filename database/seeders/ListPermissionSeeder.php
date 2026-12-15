<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\PermissionRoute;
use App\Models\Role;
use App\Support\SystemPermissions;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

class ListPermissionSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $permissions = collect(SystemPermissions::permissionDefinitions());

        $permissions->each(function (array $definition, string $name) {
            Permission::updateOrCreate(
                ['name' => $name],
                [
                    'label' => $definition['label'],
                    'group_name' => $definition['group'],
                    'description' => $definition['description'] ?? null,
                    'is_active' => true,
                ]
            );
        });

        collect(SystemPermissions::ROUTE_PERMISSIONS)->each(function (string $permissionName, string $routeName) {
            $permission = Permission::firstWhere('name', $permissionName);

            if (! $permission) {
                return;
            }

            PermissionRoute::updateOrCreate(
                ['route_name' => $routeName],
                ['permission_id' => $permission->id]
            );
        });

        Role::with('permissions')->get()->each(function (Role $role) {
            $roleName = Str::lower($role->name);
            $permissionNames = SystemPermissions::ROLE_PERMISSIONS[$roleName] ?? [];

            if (in_array('*', $permissionNames, true)) {
                $role->permissions()->sync(Permission::pluck('id')->all());

                return;
            }

            $permissionIds = Permission::whereIn('name', $permissionNames)->pluck('id')->all();
            $role->permissions()->sync($permissionIds);
        });
    }
}
