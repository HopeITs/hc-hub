<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The register of the organisation's mobile lines (I15, contracts §2).
 * `number` is the normalised national form (09XXXXXXXX), unique; `status`
 * stores a SimStatus value. The holder is an employee or a free-text label
 * (a shared or office line), never both. A line has no soft delete: a
 * cancelled line stays as the record of what was paid for.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('inventory_sim_lines', function (Blueprint $table) {
            $table->id();
            $table->string('number', 20);
            $table->string('operator', 30);
            $table->string('account_name', 150)->nullable();
            $table->string('status', 20);
            $table->decimal('credit_limit', 10, 2)->nullable();
            $table->decimal('balance', 10, 2)->nullable();
            $table->unsignedBigInteger('plan_id')->nullable();
            $table->unsignedBigInteger('city_id')->nullable();
            $table->unsignedBigInteger('center_id')->nullable();
            $table->unsignedBigInteger('employee_id')->nullable();
            $table->string('holder_label', 150)->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->unique('number', 'inv_sim_lines_number_uq');
            $table->index('operator', 'inv_sim_lines_operator_idx');
            $table->index('status', 'inv_sim_lines_status_idx');

            $table->foreign('plan_id', 'inv_sim_lines_plan_id_fk')->references('id')->on('inventory_sim_plans')->restrictOnDelete();
            $table->foreign('city_id', 'inv_sim_lines_city_id_fk')->references('id')->on('cities')->restrictOnDelete();
            $table->foreign('center_id', 'inv_sim_lines_center_id_fk')->references('id')->on('centers')->restrictOnDelete();
            $table->foreign('employee_id', 'inv_sim_lines_employee_id_fk')->references('id')->on('employees')->restrictOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('inventory_sim_lines');
    }
};
