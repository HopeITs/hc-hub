<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * M3: who was told of each submitted request version without being asked
     * to decide it — the city's accountants and HR Syria.
     *
     * The foreign keys are named by hand: the generated names run past
     * MySQL's 64-character limit for identifiers.
     */
    public function up(): void
    {
        Schema::dropIfExists('recruitment_request_notified_parties');

        Schema::create('recruitment_request_notified_parties', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('request_id')->constrained('recruitment_requests', indexName: 'rrnp_request_fk')->cascadeOnDelete();
            $table->foreignId('request_version_id')->nullable()->constrained('recruitment_request_versions', indexName: 'rrnp_version_fk')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users', indexName: 'rrnp_user_fk')->cascadeOnDelete();
            // RecruitmentRequestNotifiedParty::ACCOUNTANT or ::HR_SYRIA.
            $table->string('party', 20);
            $table->timestamp('notified_at');
            $table->timestamps();

            $table->unique(['request_version_id', 'user_id', 'party'], 'rrnp_version_user_party_unique');
            $table->index(['request_id', 'party'], 'rrnp_request_party_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('recruitment_request_notified_parties');
    }
};
