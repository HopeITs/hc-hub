<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The register of the organisation's software licences (I16, contracts §2).
 * `license_key` is the one secret the module stores: a `text` column holding
 * Laravel's `encrypted` cast output (never the plaintext, never searched).
 * The user is an employee or a free-text `holder_label`, never both; the
 * device (`asset_id`) is independent of the user. `legacy_source` +
 * `legacy_row` let an import skip rows it has already read. A licence is not
 * deleted: it expires.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('inventory_licenses', function (Blueprint $table) {
            $table->id();
            $table->string('product', 100);
            $table->string('type', 50)->nullable();
            $table->text('license_key');
            $table->date('expires_at')->nullable();
            $table->unsignedBigInteger('program_id')->nullable();
            $table->unsignedBigInteger('city_id')->nullable();
            $table->unsignedBigInteger('employee_id')->nullable();
            $table->unsignedBigInteger('asset_id')->nullable();
            $table->string('holder_label', 150)->nullable();
            $table->boolean('is_needed')->default(true);
            $table->text('notes')->nullable();
            $table->string('legacy_source', 30)->nullable();
            $table->unsignedInteger('legacy_row')->nullable();
            $table->timestamps();

            $table->index('product', 'inv_licenses_product_idx');
            $table->index('expires_at', 'inv_licenses_expires_at_idx');
            $table->unique(['legacy_source', 'legacy_row'], 'inv_licenses_legacy_uq');

            $table->foreign('program_id', 'inv_licenses_program_id_fk')->references('id')->on('programs')->restrictOnDelete();
            $table->foreign('city_id', 'inv_licenses_city_id_fk')->references('id')->on('cities')->restrictOnDelete();
            $table->foreign('employee_id', 'inv_licenses_employee_id_fk')->references('id')->on('employees')->restrictOnDelete();
            $table->foreign('asset_id', 'inv_licenses_asset_id_fk')->references('id')->on('inventory_assets')->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('inventory_licenses');
    }
};
