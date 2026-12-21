<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A request to take an asset out of the register: sold, scrapped or written
 * off as lost (I13, contracts §2). `pending_marker` is 1 while the request is
 * pending and null once decided, so unique(asset_id, pending_marker) lets an
 * asset have any number of decided requests but at most one pending one:
 * the database-level guard behind RequestDisposal. The decision moment is
 * DATETIME, not TIMESTAMP (see inventory_custodies).
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('inventory_disposals', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('asset_id');
            $table->string('type');
            $table->string('status');
            $table->text('reason');
            $table->decimal('price', 12, 2)->nullable();
            $table->string('currency', 3)->nullable();
            $table->unsignedBigInteger('buyer_employee_id')->nullable();
            $table->string('buyer_name')->nullable();
            $table->unsignedBigInteger('requested_by');
            $table->unsignedBigInteger('decided_by')->nullable();
            $table->dateTime('decided_at')->nullable();
            $table->text('decision_note')->nullable();
            $table->unsignedTinyInteger('pending_marker')->nullable();
            $table->timestamps();

            $table->index(['asset_id', 'status'], 'inv_disposals_asset_id_status_idx');
            $table->unique(['asset_id', 'pending_marker'], 'inv_disposals_asset_id_pending_marker_uq');
            $table->index('status', 'inv_disposals_status_idx');

            $table->foreign('asset_id', 'inv_disposals_asset_id_fk')->references('id')->on('inventory_assets')->restrictOnDelete();
            $table->foreign('buyer_employee_id', 'inv_disposals_buyer_employee_id_fk')->references('id')->on('employees')->restrictOnDelete();
            $table->foreign('requested_by', 'inv_disposals_requested_by_fk')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('decided_by', 'inv_disposals_decided_by_fk')->references('id')->on('users')->restrictOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('inventory_disposals');
    }
};
