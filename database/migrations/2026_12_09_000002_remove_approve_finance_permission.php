<?php

declare(strict_types=1);

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * M3: the financial approval step of recruitment was retired, so its
     * permission goes too: permissions:sync only ever adds, and would leave a
     * checkbox on the roles tab that grants nothing.
     */
    public function up(): void
    {
        Permission::query()->where('name', 'recruitment-requests.approve-finance')->where('guard_name', 'web')->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Permission::query()->firstOrCreate(['name' => 'recruitment-requests.approve-finance', 'guard_name' => 'web']);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
