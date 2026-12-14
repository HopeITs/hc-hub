<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A new account's own temporary password (hc-hr, decided 2026-12-02, ported
 * 2026-12-11): HR hands it over on the first day, the person must change it
 * at the first sign-in, and it lapses unused after a while. Kept encrypted so
 * HR can read it out again; cleared by any new password.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->text('temporary_password')->nullable()->after('password');
            $table->timestamp('temporary_password_expires_at')->nullable()->after('temporary_password');
            $table->boolean('must_change_password')->default(false)->after('temporary_password_expires_at');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn(['temporary_password', 'temporary_password_expires_at', 'must_change_password']);
        });
    }
};
