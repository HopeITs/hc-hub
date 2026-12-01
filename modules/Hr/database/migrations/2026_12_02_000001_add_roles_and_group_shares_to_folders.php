<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Folders shared the Google Drive way: each person or group a folder is shared
 * with has a role (viewer or editor), a group is kept as the group (who joins it
 * later has access, who leaves loses it), and a subfolder takes its parent's
 * access. The policy library folder (is_policy_library) is open to everyone.
 *
 * Until now a subfolder took a copy of its parent's list when it was made, and
 * its owner could narrow it afterwards. Inheriting would give those people their
 * access back, so every subfolder whose list is narrower than its parent's keeps
 * its own list only (inherits_access = false). Nobody gains access here.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('folder_user', function (Blueprint $table): void {
            $table->string('role', 10)->default('viewer')->after('user_id');
        });

        Schema::table('folders', function (Blueprint $table): void {
            $table->boolean('inherits_access')->default(true)->after('is_shared');
            $table->boolean('is_policy_library')->default(false)->after('inherits_access');
        });

        Schema::create('folder_group_shares', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('folder_id')->constrained()->cascadeOnDelete();
            $table->string('group_type', 20);
            $table->unsignedBigInteger('group_id');
            $table->string('role', 10)->default('viewer');
            $table->foreignId('shared_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['folder_id', 'group_type', 'group_id']);
            $table->index(['group_type', 'group_id']);
        });

        $members = DB::table('folder_user')->get(['folder_id', 'user_id'])
            ->groupBy('folder_id')
            ->map(fn ($rows): array => $rows->pluck('user_id')->map(fn ($id): int => (int) $id)->all());

        DB::table('folders')->whereNotNull('parent_id')->orderBy('id')->get(['id', 'parent_id'])
            ->each(function (object $folder) use ($members): void {
                if (array_diff($members->get($folder->parent_id, []), $members->get($folder->id, [])) !== []) {
                    DB::table('folders')->where('id', $folder->id)->update(['inherits_access' => false]);
                }
            });
    }

    public function down(): void
    {
        Schema::dropIfExists('folder_group_shares');

        Schema::table('folders', function (Blueprint $table): void {
            $table->dropColumn(['inherits_access', 'is_policy_library']);
        });

        Schema::table('folder_user', function (Blueprint $table): void {
            $table->dropColumn('role');
        });
    }
};
