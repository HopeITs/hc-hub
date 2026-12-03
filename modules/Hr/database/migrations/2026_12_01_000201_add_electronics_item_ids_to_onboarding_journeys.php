<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('onboarding_journeys', function (Blueprint $table): void {
            // The electronics HR left ticked on the hire page (checklist item ids).
            // Null = every electronics item; [] = none needed, so the step is done.
            $table->json('electronics_item_ids')->nullable()->after('electronics_deliverer_id');
        });
    }

    public function down(): void
    {
        Schema::table('onboarding_journeys', function (Blueprint $table): void {
            $table->dropColumn('electronics_item_ids');
        });
    }
};
