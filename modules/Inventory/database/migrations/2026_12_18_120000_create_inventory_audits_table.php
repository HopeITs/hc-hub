<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A stock-take of a city, or of one center of it (I14, contracts §2). An audit
 * is open while `closed_at` is null. The moments are DATETIME, not TIMESTAMP:
 * a NOT NULL TIMESTAMP without a default would get MariaDB's implicit
 * ON UPDATE CURRENT_TIMESTAMP and move on every save. "One open audit per
 * city and center" is held by StartAudit under a lock on the city row: a
 * unique index cannot express it (a NULL center means the whole city).
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('inventory_audits', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('city_id');
            $table->unsignedBigInteger('center_id')->nullable();
            $table->unsignedBigInteger('started_by');
            $table->dateTime('started_at');
            $table->unsignedBigInteger('closed_by')->nullable();
            $table->dateTime('closed_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['city_id', 'closed_at'], 'inv_audits_city_id_closed_at_idx');
            $table->index('center_id', 'inv_audits_center_id_idx');

            $table->foreign('city_id', 'inv_audits_city_id_fk')->references('id')->on('cities')->restrictOnDelete();
            $table->foreign('center_id', 'inv_audits_center_id_fk')->references('id')->on('centers')->restrictOnDelete();
            $table->foreign('started_by', 'inv_audits_started_by_fk')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('closed_by', 'inv_audits_closed_by_fk')->references('id')->on('users')->restrictOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('inventory_audits');
    }
};
