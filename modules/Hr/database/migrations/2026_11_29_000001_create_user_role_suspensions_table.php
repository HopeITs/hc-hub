<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An HR raised role (HR-*, general-manager, super-admin) stood down because its holder has no
 * running contract. The row keeps what was taken so it comes back by itself when a contract runs
 * again (Modules\Hr\Support\Access\OrgRoleSync). Tracking roles never land here.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_role_suspensions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('role_id')->constrained('roles')->cascadeOnDelete();
            $table->string('reason', 40);
            $table->timestamp('suspended_at');
            $table->timestamps();

            $table->unique(['user_id', 'role_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_role_suspensions');
    }
};
