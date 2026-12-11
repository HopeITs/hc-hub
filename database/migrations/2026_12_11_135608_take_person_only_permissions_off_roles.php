<?php

declare(strict_types=1);

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * hc-hr's person-only permissions (config access-control.never_granted_to_roles
     * as of this migration): granted to one named person from admin/users, never
     * through a role. The administrator role got them with "every permission";
     * this takes them off every role. Direct grants to people stay.
     */
    private const array PERSON_ONLY = [
        'board-meetings.manage',
        'board-meetings.write-minutes',
        'recruitment-requests.submit-without-manager',
        'mail-lists.confirm',
        'recruitment-applicants.export',
        'recruitment-applicants.request-erasure',
        'recruitment-indicators.manage',
    ];

    public function up(): void
    {
        $permissionIds = Permission::query()->whereIn('name', self::PERSON_ONLY)->where('guard_name', 'web')->pluck('id');

        DB::table(config('permission.table_names.role_has_permissions'))->whereIn('permission_id', $permissionIds)->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        $permissions = Permission::query()->whereIn('name', self::PERSON_ONLY)->where('guard_name', 'web')->get();

        Role::query()->whereIn('name', config('access-control.administrator_roles', []))->get()
            ->each(fn (Role $role) => $role->givePermissionTo($permissions));

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
