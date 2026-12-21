<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The last number handed out per city and program for asset tags (I04, D4),
 * read and written only by AssetTagGenerator under a row lock. A NULL
 * `program_id` is the GEN sequence; the unique pair does not stop two NULL
 * rows, so the generator locks the city row first.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('inventory_tag_sequences', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('city_id');
            $table->unsignedBigInteger('program_id')->nullable();
            $table->unsignedInteger('last_number');
            $table->timestamps();

            $table->unique(['city_id', 'program_id'], 'inv_tag_sequences_city_id_program_id_uq');
            $table->foreign('city_id', 'inv_tag_sequences_city_id_fk')->references('id')->on('cities')->restrictOnDelete();
            $table->foreign('program_id', 'inv_tag_sequences_program_id_fk')->references('id')->on('programs')->restrictOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('inventory_tag_sequences');
    }
};
