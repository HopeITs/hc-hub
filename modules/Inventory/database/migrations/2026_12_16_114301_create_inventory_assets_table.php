<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The asset register (I04, contracts §2). `status`, `condition` and
 * `holder_type` store AssetStatus, AssetCondition and HolderType values; no
 * column carries a default the contract does not state, so every writer (the
 * Actions of contracts §5) says what it means. `legacy_source` + `legacy_row`
 * make the importer idempotent (I10).
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('inventory_assets', function (Blueprint $table) {
            $table->id();
            $table->string('asset_tag', 32);
            $table->unsignedBigInteger('category_id');
            $table->string('brand')->nullable();
            $table->string('model')->nullable();
            $table->string('serial_number')->nullable();
            $table->string('status');
            $table->string('condition');
            $table->unsignedBigInteger('city_id');
            $table->unsignedBigInteger('center_id')->nullable();
            $table->unsignedBigInteger('program_id')->nullable();
            $table->string('holder_type');
            $table->unsignedBigInteger('employee_id')->nullable();
            $table->unsignedBigInteger('department_id')->nullable();
            $table->string('holder_label')->nullable();
            $table->json('specs')->nullable();
            $table->date('purchased_at')->nullable();
            $table->date('entered_at')->nullable();
            $table->string('invoice_number')->nullable();
            $table->decimal('purchase_price', 12, 2)->nullable();
            $table->string('currency', 3)->nullable();
            $table->text('notes')->nullable();
            $table->timestamp('last_verified_at')->nullable();
            $table->unsignedBigInteger('last_verified_by')->nullable();
            $table->string('legacy_source')->nullable();
            $table->unsignedInteger('legacy_row')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique('asset_tag', 'inv_assets_asset_tag_uq');
            $table->unique('serial_number', 'inv_assets_serial_number_uq');
            $table->unique(['legacy_source', 'legacy_row'], 'inv_assets_legacy_source_legacy_row_uq');
            $table->index('status', 'inv_assets_status_idx');
            $table->index('city_id', 'inv_assets_city_id_idx');
            $table->index(['city_id', 'status'], 'inv_assets_city_id_status_idx');
            $table->index('employee_id', 'inv_assets_employee_id_idx');
            $table->index('category_id', 'inv_assets_category_id_idx');

            $table->foreign('category_id', 'inv_assets_category_id_fk')->references('id')->on('inventory_categories')->restrictOnDelete();
            $table->foreign('city_id', 'inv_assets_city_id_fk')->references('id')->on('cities')->restrictOnDelete();
            $table->foreign('center_id', 'inv_assets_center_id_fk')->references('id')->on('centers')->restrictOnDelete();
            $table->foreign('program_id', 'inv_assets_program_id_fk')->references('id')->on('programs')->restrictOnDelete();
            $table->foreign('employee_id', 'inv_assets_employee_id_fk')->references('id')->on('employees')->restrictOnDelete();
            $table->foreign('department_id', 'inv_assets_department_id_fk')->references('id')->on('departments')->restrictOnDelete();
            $table->foreign('last_verified_by', 'inv_assets_last_verified_by_fk')->references('id')->on('users')->restrictOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('inventory_assets');
    }
};
