<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * M4: one match score per application, stored so the applicants list can
     * sort on it. Added columns only; nothing is rebuilt.
     */
    public function up(): void
    {
        Schema::table('recruitment_applications', function (Blueprint $table): void {
            // 0-100; null until the application has been scored.
            $table->unsignedTinyInteger('match_score')->nullable();
            // recruitment.cv.score_version at the time, so an old score stays explainable.
            $table->string('match_score_version', 20)->nullable();
            $table->dateTime('match_scored_at')->nullable();

            $table->index(['campaign_id', 'match_score'], 'ra_campaign_match_score_idx');
        });
    }

    public function down(): void
    {
        Schema::table('recruitment_applications', function (Blueprint $table): void {
            $table->dropIndex('ra_campaign_match_score_idx');
            $table->dropColumn(['match_score', 'match_score_version', 'match_scored_at']);
        });
    }
};
