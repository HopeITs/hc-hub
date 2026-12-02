<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * An exceptional (December) leave needs the direct manager and then HR
     * (T1): the manager's approval is kept here while the request stays
     * pending for HR's decision.
     */
    public function up(): void
    {
        Schema::table('leave_requests', function (Blueprint $table): void {
            $table->timestamp('manager_approved_at')->nullable()->after('decided_on_behalf_of');
            $table->unsignedBigInteger('manager_approved_by')->nullable()->after('manager_approved_at');
        });
    }

    public function down(): void
    {
        Schema::table('leave_requests', function (Blueprint $table): void {
            $table->dropColumn(['manager_approved_at', 'manager_approved_by']);
        });
    }
};
