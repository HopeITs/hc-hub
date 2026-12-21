<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The device an HR checklist line handed over (I09, decision D2). Nullable:
 * a line delivered without a device keeps today's behaviour. The index and
 * the foreign key carry the inventory prefix because the table belongs to Hr.
 * MySQL does not roll back DDL, so the column is checked before anything is
 * created.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (Schema::hasColumn('checklists', 'asset_id')) {
            throw new RuntimeException('checklists.asset_id already exists: nothing was changed.');
        }

        Schema::table('checklists', function (Blueprint $table) {
            $table->unsignedBigInteger('asset_id')->nullable();

            $table->index('asset_id', 'inv_checklists_asset_id_idx');
            $table->foreign('asset_id', 'inv_checklists_asset_id_fk')->references('id')->on('inventory_assets')->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (! Schema::hasColumn('checklists', 'asset_id')) {
            return;
        }

        Schema::table('checklists', function (Blueprint $table) {
            $table->dropForeign('inv_checklists_asset_id_fk');
            $table->dropIndex('inv_checklists_asset_id_idx');
            $table->dropColumn('asset_id');
        });
    }
};
