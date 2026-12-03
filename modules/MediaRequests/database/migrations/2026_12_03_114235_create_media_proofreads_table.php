<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Each person's proofreading checks, private to the employee who ran them.
 * `source` is "text" or the Word file name; `result` holds changes,
 * suggestions, summary and language.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('media_proofreads', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->string('source', 190)->default('text');
            $table->text('original');
            $table->text('corrected');
            $table->json('result')->nullable();
            $table->timestamps();

            $table->index(['employee_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('media_proofreads');
    }
};
