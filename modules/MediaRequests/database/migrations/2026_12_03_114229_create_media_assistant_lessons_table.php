<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the media manager taught the request assistant: a phrase people write
 * (and its synonyms), and what it leads to.
 *
 *   meaning  request   a kind of media request (service, type, format)
 *            generator a tool on HC Generator (tool)
 *            pack      a ready file in HC_PACK (pack_query)
 *            reply     something else: what to tell the person (reply)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('media_assistant_lessons', function (Blueprint $table): void {
            $table->id();
            $table->string('phrase', 120);
            $table->json('keywords')->nullable()->comment('More words for the same thing');
            $table->string('meaning', 12)->default('request');
            $table->string('service', 3)->nullable();
            $table->string('type', 20)->nullable();
            $table->string('format', 20)->nullable()->comment('Design kind for a new design: poster, cert...');
            $table->string('tool', 30)->nullable();
            $table->string('pack_query', 120)->nullable();
            $table->string('reply', 500)->nullable();
            $table->foreignId('program_id')->nullable()->constrained('programs')->nullOnDelete();
            $table->foreignId('city_id')->nullable()->constrained('cities')->nullOnDelete();
            $table->foreignId('employee_id')->nullable()->comment('Who taught it')->constrained('employees')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('media_assistant_lessons');
    }
};
