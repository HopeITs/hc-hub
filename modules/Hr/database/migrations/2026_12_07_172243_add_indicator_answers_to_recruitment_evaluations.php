<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * M6: an evaluation's answers per indicator (a null column marks an
     * evaluation written before indicators, in the old recommendation format),
     * and the indicator an HR flag was raised on.
     */
    public function up(): void
    {
        foreach (['recruitment_interview_evaluations', 'recruitment_interview_evaluation_revisions'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->json('indicator_answers')->nullable();
            });
        }

        Schema::table('recruitment_application_flags', function (Blueprint $table): void {
            $table->json('indicator_snapshot')->nullable();
        });
    }

    public function down(): void
    {
        foreach (['recruitment_interview_evaluations', 'recruitment_interview_evaluation_revisions'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->dropColumn('indicator_answers');
            });
        }

        Schema::table('recruitment_application_flags', function (Blueprint $table): void {
            $table->dropColumn('indicator_snapshot');
        });
    }
};
