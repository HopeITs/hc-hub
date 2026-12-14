<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Groundwork for the 2027 annual leave rules (hc-hr docs/annual-leave-2027-tasks-ar.md).
 *
 * - contracts.leave_notice_at: the date a resignation or a termination was
 *   announced; accrual stops there (R3, R12).
 * - contracts.leave_carry_over: HR's choice after a gap of more than 30 days,
 *   'carry' or 'reset' (R10). Null when the question was never asked.
 * - leave_balances.deserved: integer → decimal(10,2), so half days and
 *   fractions of an hour are kept (R7, R8).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contracts', function (Blueprint $table) {
            $table->date('leave_notice_at')->nullable();
            $table->string('leave_carry_over', 8)->nullable();
        });

        Schema::table('leave_balances', function (Blueprint $table) {
            $table->decimal('deserved', 10, 2)->change();
        });
    }

    public function down(): void
    {
        // Back to whole hours: MySQL rounds a fraction half away from zero as it narrows.
        Schema::table('leave_balances', function (Blueprint $table) {
            $table->integer('deserved')->change();
        });

        Schema::table('contracts', function (Blueprint $table) {
            $table->dropColumn(['leave_notice_at', 'leave_carry_over']);
        });
    }
};
