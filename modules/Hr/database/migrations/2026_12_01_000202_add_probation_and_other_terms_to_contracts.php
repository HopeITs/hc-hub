<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contracts', function (Blueprint $table): void {
            // What a hire's accepted offer said, printed on the contract as accepted.
            $table->unsignedInteger('probation_days')->nullable()->after('auto_renew');
            $table->text('other_terms')->nullable()->after('probation_days');
        });
    }

    public function down(): void
    {
        Schema::table('contracts', function (Blueprint $table): void {
            $table->dropColumn(['probation_days', 'other_terms']);
        });
    }
};
