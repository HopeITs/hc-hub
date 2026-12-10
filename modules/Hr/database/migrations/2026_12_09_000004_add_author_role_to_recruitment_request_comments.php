<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * M3: a note on a request records the role its author wrote it under, so
     * the request page can say "Accounts" or "HR Syria" next to the name.
     */
    public function up(): void
    {
        Schema::table('recruitment_request_comments', function (Blueprint $table): void {
            $table->string('author_role', 60)->nullable()->after('user_id');
        });
    }

    public function down(): void
    {
        Schema::table('recruitment_request_comments', function (Blueprint $table): void {
            $table->dropColumn('author_role');
        });
    }
};
