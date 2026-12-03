<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * P2: a public link without an expiry stays open while the campaign
     * runs (expires_at null); follows_campaign_end records that its end is
     * the campaign's, not a date HR picked.
     */
    public function up(): void
    {
        Schema::table('public_recruitment_links', function (Blueprint $table): void {
            $table->dateTime('expires_at')->nullable()->change();
            $table->boolean('follows_campaign_end')->default(false);
        });
    }

    public function down(): void
    {
        DB::table('public_recruitment_links')->whereNull('expires_at')->update(['expires_at' => now()->addDays(30)->endOfDay()]);

        Schema::table('public_recruitment_links', function (Blueprint $table): void {
            $table->dateTime('expires_at')->nullable(false)->change();
            $table->dropColumn('follows_campaign_end');
        });
    }
};
