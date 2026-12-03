<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Policies live in a folder of the archives (PolicyFolder): each PDF, Word or
 * text file there is a policy, read into text in the background. The Google
 * Drive sync is gone, so its rows and columns go; a policy now points at its
 * file (media_id, an hr_media row) and says whether its reading is done.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('policy_documents', 'source')) {
            DB::table('policy_documents')->where('source', 'drive')->delete();
        }

        if (Schema::hasColumn('policy_documents', 'external_id')) {
            Schema::table('policy_documents', function (Blueprint $table): void {
                $table->dropUnique(['external_id']);
            });
        }

        $dropped = array_values(array_filter(
            ['source', 'external_id', 'source_url', 'synced_at'],
            fn (string $column): bool => Schema::hasColumn('policy_documents', $column),
        ));

        if ($dropped !== []) {
            Schema::table('policy_documents', function (Blueprint $table) use ($dropped): void {
                $table->dropColumn($dropped);
            });
        }

        if (! Schema::hasColumn('policy_documents', 'media_id')) {
            Schema::table('policy_documents', function (Blueprint $table): void {
                $table->unsignedBigInteger('media_id')->nullable()->unique()->after('id');
                $table->string('read_status', 10)->default('ready')->after('content');
                $table->string('read_error', 20)->nullable()->after('read_status');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('policy_documents', 'media_id')) {
            Schema::table('policy_documents', function (Blueprint $table): void {
                $table->dropUnique(['media_id']);
                $table->dropColumn(['media_id', 'read_status', 'read_error']);
            });
        }

        if (! Schema::hasColumn('policy_documents', 'source')) {
            Schema::table('policy_documents', function (Blueprint $table): void {
                $table->string('source', 16)->default('drive')->after('id');
                $table->string('external_id')->nullable()->unique()->after('source');
                $table->string('source_url')->nullable();
                $table->timestamp('synced_at')->nullable();
            });
        }
    }
};
