<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The assets on a transfer (I12, contracts §2). An item is received once
 * (`received_at`, `received_by`, `note`); a transfer holds an asset at most
 * once. Removing a transfer removes its items.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('inventory_transfer_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('transfer_id');
            $table->unsignedBigInteger('asset_id');
            $table->dateTime('received_at')->nullable();
            $table->unsignedBigInteger('received_by')->nullable();
            $table->text('note')->nullable();
            $table->timestamps();

            $table->unique(['transfer_id', 'asset_id'], 'inv_transfer_items_transfer_id_asset_id_uq');
            $table->index('asset_id', 'inv_transfer_items_asset_id_idx');

            $table->foreign('transfer_id', 'inv_transfer_items_transfer_id_fk')->references('id')->on('inventory_transfers')->cascadeOnDelete();
            $table->foreign('asset_id', 'inv_transfer_items_asset_id_fk')->references('id')->on('inventory_assets')->restrictOnDelete();
            $table->foreign('received_by', 'inv_transfer_items_received_by_fk')->references('id')->on('users')->restrictOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('inventory_transfer_items');
    }
};
