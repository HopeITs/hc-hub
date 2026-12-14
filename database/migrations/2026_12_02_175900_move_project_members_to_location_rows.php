<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Y-18 (D-92): a project is a proposal location row, and `projects` goes
     * at 2026_12_02_180003. A team follows its row: each membership takes the
     * row that carried its project (`proposal_locations.project_id`, read here
     * before 2026_12_02_180002 drops it). A membership whose project no row
     * carries has no page left to show it and is removed.
     *
     * Self-contained: no application class.
     */
    public function up(): void
    {
        if (! Schema::hasTable('project_members') || ! Schema::hasColumn('project_members', 'project_id')) {
            return;
        }

        Schema::table('project_members', function (Blueprint $table): void {
            $table->unsignedBigInteger('proposal_location_id')->nullable()->after('id');
        });

        if (Schema::hasColumn('proposal_locations', 'project_id')) {
            DB::statement(<<<'SQL'
                UPDATE project_members
                JOIN (
                    SELECT project_id, MIN(id) AS location_id
                    FROM proposal_locations
                    WHERE project_id IS NOT NULL
                    GROUP BY project_id
                ) AS carriers ON carriers.project_id = project_members.project_id
                SET project_members.proposal_location_id = carriers.location_id
                SQL);
        }

        DB::table('project_members')->whereNull('proposal_location_id')->delete();

        Schema::table('project_members', function (Blueprint $table): void {
            $table->dropForeign(['project_id']);
            $table->dropUnique('project_members_open_unique');
            $table->dropIndex('project_members_project_ends_idx');
        });

        Schema::table('project_members', function (Blueprint $table): void {
            $table->dropColumn('project_id');
            $table->unsignedBigInteger('proposal_location_id')->nullable(false)->change();
        });

        Schema::table('project_members', function (Blueprint $table): void {
            $table->foreign('proposal_location_id')->references('id')->on('proposal_locations')->cascadeOnDelete();
            $table->unique(['proposal_location_id', 'employee_id', 'role', 'is_open'], 'project_members_open_unique');
            $table->index(['proposal_location_id', 'ends_on'], 'project_members_location_ends_idx');
        });
    }

    /**
     * The column comes back empty of memberships: rows cannot be mapped back
     * to projects once `projects` is gone.
     */
    public function down(): void
    {
        if (! Schema::hasTable('project_members') || Schema::hasColumn('project_members', 'project_id')) {
            return;
        }

        DB::table('project_members')->delete();

        Schema::table('project_members', function (Blueprint $table): void {
            $table->dropForeign(['proposal_location_id']);
            $table->dropUnique('project_members_open_unique');
            $table->dropIndex('project_members_location_ends_idx');
        });

        Schema::table('project_members', function (Blueprint $table): void {
            $table->dropColumn('proposal_location_id');
            $table->unsignedBigInteger('project_id')->after('id');
            $table->unique(['project_id', 'employee_id', 'role', 'is_open'], 'project_members_open_unique');
            $table->index(['project_id', 'ends_on'], 'project_members_project_ends_idx');
        });
    }
};
