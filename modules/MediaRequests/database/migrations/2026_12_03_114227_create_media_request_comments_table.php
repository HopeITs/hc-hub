<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The conversation between a requester and the media team on one request.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('media_request_comments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('media_request_id')->constrained()->cascadeOnDelete();
            $table->foreignId('employee_id')->nullable()->constrained('employees')->nullOnDelete();
            $table->text('body');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('media_request_comments');
    }
};
