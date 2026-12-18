<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Who held an asset, from when to when (I07, contracts §2). One row per
 * hand-over; `returned_at` closes it. `open_marker` is 1 while the custody is
 * open and null once returned, so unique(asset_id, open_marker) lets an asset
 * have any number of closed custodies but at most one open one (§6.1): MySQL
 * and MariaDB allow repeated NULLs in a unique index. The moments are
 * DATETIME, not TIMESTAMP: a NOT NULL TIMESTAMP without a default would get
 * MariaDB's implicit ON UPDATE CURRENT_TIMESTAMP and move on every save.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('inventory_custodies', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('asset_id');
            $table->string('holder_type');
            $table->unsignedBigInteger('employee_id')->nullable();
            $table->unsignedBigInteger('center_id')->nullable();
            $table->unsignedBigInteger('department_id')->nullable();
            $table->unsignedBigInteger('handed_by');
            $table->dateTime('handed_at');
            $table->string('condition_out');
            $table->dateTime('acknowledged_at')->nullable();
            $table->unsignedBigInteger('acknowledged_by')->nullable();
            $table->dateTime('returned_at')->nullable();
            $table->unsignedBigInteger('received_by')->nullable();
            $table->string('condition_in')->nullable();
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('checklist_id')->nullable();
            $table->unsignedTinyInteger('open_marker')->nullable();
            $table->timestamps();

            $table->index('asset_id', 'inv_custodies_asset_id_idx');
            $table->unique(['asset_id', 'open_marker'], 'inv_custodies_asset_id_open_marker_uq');
            $table->index('employee_id', 'inv_custodies_employee_id_idx');

            $table->foreign('asset_id', 'inv_custodies_asset_id_fk')->references('id')->on('inventory_assets')->restrictOnDelete();
            $table->foreign('employee_id', 'inv_custodies_employee_id_fk')->references('id')->on('employees')->restrictOnDelete();
            $table->foreign('center_id', 'inv_custodies_center_id_fk')->references('id')->on('centers')->restrictOnDelete();
            $table->foreign('department_id', 'inv_custodies_department_id_fk')->references('id')->on('departments')->restrictOnDelete();
            $table->foreign('handed_by', 'inv_custodies_handed_by_fk')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('acknowledged_by', 'inv_custodies_acknowledged_by_fk')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('received_by', 'inv_custodies_received_by_fk')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('checklist_id', 'inv_custodies_checklist_id_fk')->references('id')->on('checklists')->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('inventory_custodies');
    }
};
