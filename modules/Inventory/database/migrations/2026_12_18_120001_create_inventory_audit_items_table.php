<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One asset on an audit's list (I14, contracts §2): snapshotted when the audit
 * starts, or added later as "found but not on the list" (`is_added`). `result`
 * stays null until it is recorded. unique(audit_id, asset_id) keeps an asset
 * on a list once; the rows go with their audit.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('inventory_audit_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('audit_id');
            $table->unsignedBigInteger('asset_id');
            $table->string('result')->nullable();
            $table->text('note')->nullable();
            $table->boolean('is_added')->default(false);
            $table->unsignedBigInteger('checked_by')->nullable();
            $table->dateTime('checked_at')->nullable();
            $table->timestamps();

            $table->unique(['audit_id', 'asset_id'], 'inv_audit_items_audit_id_asset_id_uq');
            $table->index('asset_id', 'inv_audit_items_asset_id_idx');

            $table->foreign('audit_id', 'inv_audit_items_audit_id_fk')->references('id')->on('inventory_audits')->cascadeOnDelete();
            $table->foreign('asset_id', 'inv_audit_items_asset_id_fk')->references('id')->on('inventory_assets')->restrictOnDelete();
            $table->foreign('checked_by', 'inv_audit_items_checked_by_fk')->references('id')->on('users')->restrictOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('inventory_audit_items');
    }
};
