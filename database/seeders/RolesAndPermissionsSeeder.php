<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Seeder;
use Spatie\Permission\PermissionRegistrar;

/**
 * Seeds the full access-control permission catalog and the 8 application
 * roles, each with its config('access-control.role_baselines') starting
 * permission set. Idempotent: safe to run more than once.
 */
class RolesAndPermissionsSeeder extends Seeder
{
    public function run(): void
    {
        foreach (config('access-control.groups') as $module => $actions) {
            foreach ($actions as $action) {
                Permission::query()->firstOrCreate([
                    'name' => "{$module}.{$action}",
                    'guard_name' => 'web',
                ]);
            }
        }

        // Person-only permissions are granted per user, never through a role.
        $personOnly = config('access-control.never_granted_to_roles', []);
        $allPermissions = Permission::query()->whereNotIn('name', $personOnly)->get();

        foreach (config('access-control.role_baselines') as $roleName => $permissionNames) {
            $role = Role::query()->firstOrCreate(['name' => $roleName, 'guard_name' => 'web']);
            $role->syncPermissions(array_values(array_diff($permissionNames, $personOnly)));
        }

        foreach (config('access-control.administrator_roles') as $roleName) {
            $role = Role::query()->firstOrCreate(['name' => $roleName, 'guard_name' => 'web']);
            $role->syncPermissions($allPermissions);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
