<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Shipments of assets between cities or centers (I12, contracts §2).
 * `reference` is `TR-{YYYY}-{0001}`, numbered per year from
 * `inventory_transfer_sequences` (one row per year, locked while a number is
 * taken; the unique index is the last guard). `created_by` is the author of
 * the draft. The moments are DATETIME, not TIMESTAMP: a NOT NULL TIMESTAMP
 * without a default would get MariaDB's implicit ON UPDATE CURRENT_TIMESTAMP.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('inventory_transfer_sequences', function (Blueprint $table) {
            $table->id();
            $table->unsignedSmallInteger('year');
            $table->unsignedInteger('last_number')->default(0);
            $table->timestamps();

            $table->unique('year', 'inv_transfer_sequences_year_uq');
        });

        Schema::create('inventory_transfers', function (Blueprint $table) {
            $table->id();
            $table->string('reference', 20);
            $table->unsignedBigInteger('from_city_id');
            $table->unsignedBigInteger('from_center_id')->nullable();
            $table->unsignedBigInteger('to_city_id');
            $table->unsignedBigInteger('to_center_id')->nullable();
            $table->string('status', 20);
            $table->unsignedBigInteger('sent_by')->nullable();
            $table->dateTime('sent_at')->nullable();
            $table->unsignedBigInteger('received_by')->nullable();
            $table->dateTime('received_at')->nullable();
            $table->unsignedBigInteger('created_by');
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->unique('reference', 'inv_transfers_reference_uq');
            $table->index('status', 'inv_transfers_status_idx');
            $table->index('from_city_id', 'inv_transfers_from_city_id_idx');
            $table->index('to_city_id', 'inv_transfers_to_city_id_idx');

            $table->foreign('from_city_id', 'inv_transfers_from_city_id_fk')->references('id')->on('cities')->restrictOnDelete();
            $table->foreign('from_center_id', 'inv_transfers_from_center_id_fk')->references('id')->on('centers')->restrictOnDelete();
            $table->foreign('to_city_id', 'inv_transfers_to_city_id_fk')->references('id')->on('cities')->restrictOnDelete();
            $table->foreign('to_center_id', 'inv_transfers_to_center_id_fk')->references('id')->on('centers')->restrictOnDelete();
            $table->foreign('sent_by', 'inv_transfers_sent_by_fk')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('received_by', 'inv_transfers_received_by_fk')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('created_by', 'inv_transfers_created_by_fk')->references('id')->on('users')->restrictOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('inventory_transfers');
        Schema::dropIfExists('inventory_transfer_sequences');
    }
};
