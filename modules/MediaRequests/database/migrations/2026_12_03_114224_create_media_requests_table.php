<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Media requests: what the media team receives from everyone else (design 001,
 * photography 002, videography 003, LinkedIn posts 004, HC_PACK files 000).
 *
 * People are hub employees; program and city are hub rows. Every open status
 * has one owner, and status_changed_at is what "late" is measured from.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('media_requests', function (Blueprint $table): void {
            $table->id();
            $table->string('reference', 24)->unique()->comment('MR-{service}-{yy}-{0001}');
            $table->foreignId('requester_id')->constrained('employees')->restrictOnDelete();
            $table->foreignId('program_id')->nullable()->constrained('programs')->nullOnDelete();
            $table->foreignId('city_id')->nullable()->constrained('cities')->nullOnDelete();
            $table->string('service', 3)->comment('001 design, 002 photo, 003 video, 004 LinkedIn, 000 HC_PACK');
            $table->string('type', 20);
            $table->string('item_code', 40)->comment('Certificate, ID, Photos... part of the archive name');
            $table->string('title', 120)->comment('Short name typed after the automatic prefix');
            $table->text('description')->nullable();
            $table->json('answers')->nullable()->comment('Answers to the type-specific questions');
            $table->json('pack_files')->nullable()->comment('HC_PACK paths for service 000');
            $table->date('needed_by')->nullable();
            $table->text('rush_reason')->nullable();
            $table->string('delivery_channel', 20)->nullable();
            $table->string('delivery_contact', 190)->nullable();
            $table->string('status', 20)->index();
            $table->timestamp('status_changed_at')->nullable();
            $table->string('return_to', 20)->nullable()->comment('Status to resume after needs_info / on_hold');
            $table->string('held_by', 20)->nullable()->comment('Which side put it on hold');
            $table->boolean('needs_program_approval')->default(true);
            $table->foreignId('program_approver_id')->nullable()->constrained('employees')->nullOnDelete();
            $table->timestamp('program_approved_at')->nullable();
            $table->foreignId('media_approver_id')->nullable()->constrained('employees')->nullOnDelete();
            $table->timestamp('media_approved_at')->nullable();
            $table->foreignId('assignee_id')->nullable()->constrained('employees')->nullOnDelete();
            $table->string('priority', 10)->nullable();
            $table->date('planned_for')->nullable();
            $table->boolean('internal_ok')->default(false)->comment('After the first media-manager check, revisions go straight to the requester');
            $table->unsignedSmallInteger('revisions')->default(0);
            $table->string('draft_link', 500)->nullable();
            $table->string('result_link', 500)->nullable();
            $table->string('archive_link', 500)->nullable();
            $table->string('archive_name', 160)->nullable();
            $table->timestamp('last_nudged_at')->nullable();
            $table->date('last_reminded_on')->nullable();
            $table->timestamp('review_alerted_at')->nullable();
            $table->timestamp('text_ok_at')->nullable()->comment('LinkedIn: the text was checked');
            $table->foreignId('text_ok_by')->nullable()->constrained('employees')->nullOnDelete();
            $table->timestamp('delivered_at')->nullable();
            $table->string('imported_from', 40)->nullable()->unique()->comment('e.g. "sheet:123" for the old Google sheet');
            $table->timestamps();
            $table->softDeletes();

            $table->index(['service', 'status']);
            $table->index(['program_id', 'status']);
            $table->index(['assignee_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('media_requests');
    }
};
