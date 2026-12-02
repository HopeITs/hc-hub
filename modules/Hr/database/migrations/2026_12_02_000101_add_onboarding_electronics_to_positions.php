<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('positions', function (Blueprint $table): void {
            // The electronics items a new holder is asked for at onboarding
            // (checklist item ids). Null = every electronics item, so nothing
            // changes for the positions that already exist.
            $table->json('onboarding_electronics')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('positions', function (Blueprint $table): void {
            $table->dropColumn('onboarding_electronics');
        });
    }
};
