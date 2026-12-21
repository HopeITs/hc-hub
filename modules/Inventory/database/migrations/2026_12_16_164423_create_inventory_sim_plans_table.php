<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The mobile plans the organisation's SIM lines can be on (I15, contracts §2).
 * `data`, `sms` and `minutes` hold the plan's own wording ("1.5 GB",
 * "300 sms", "Unlimited"), so they are text, not numbers. A plan is retired
 * with `is_active = false`, never deleted.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('inventory_sim_plans', function (Blueprint $table) {
            $table->id();
            $table->string('operator', 30);
            $table->string('name', 100);
            $table->decimal('price', 10, 2)->nullable();
            $table->string('data', 30)->nullable();
            $table->string('sms', 30)->nullable();
            $table->string('minutes', 30)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['operator', 'name'], 'inv_sim_plans_operator_name_uq');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('inventory_sim_plans');
    }
};
