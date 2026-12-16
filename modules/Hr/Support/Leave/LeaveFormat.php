<?php

declare(strict_types=1);

namespace Modules\Hr\Support\Leave;

use Modules\Hr\Enums\LeaveRequestStatus;
use Modules\Hr\Models\LeaveBalance;
use Modules\Hr\Models\LeaveRequest;

/**
 * Leave amounts in words: hours worded as days + hours + minutes with the
 * contract's day length (the old LeaveBalance::getFormattedLabel and
 * LeaveRequest::duration), plain text only.
 */
final class LeaveFormat
{
    /**
     * @param  string  $units  the lang group holding days / hours / minutes / and (hr_leave.my.units words them as hc-hr's own leave page)
     */
    public static function hours(float $hours, ?float $hoursPerDay, string $units = 'hr_leave.units'): string
    {
        $negative = $hours < 0;
        [$days, $rest] = LeaveRequestPricing::splitDays(abs($hours), $hoursPerDay);
        $wholeHours = (int) floor($rest + 1e-9);
        $minutes = (int) round(($rest - $wholeHours) * 60);

        if ($minutes >= 60) {
            $wholeHours += intdiv($minutes, 60);
            $minutes %= 60;
        }

        $parts = [];

        if ($days > 0) {
            $parts[] = trans_choice($units.'.days', $days, ['count' => $days]);
        }

        if ($wholeHours > 0) {
            $parts[] = trans_choice($units.'.hours', $wholeHours, ['count' => $wholeHours]);
        }

        if ($minutes > 0) {
            $parts[] = trans_choice($units.'.minutes', $minutes, ['count' => $minutes]);
        }

        if ($parts === []) {
            return trans_choice($units.'.days', 0, ['count' => 0]);
        }

        $text = implode(__($units.'.and'), $parts);

        return $negative ? '−'.$text : $text;
    }

    /**
     * The same amounts in whole and half hours, for the employee's own cards: "6 days
     * and 1 hour" reads at a glance where "6 days, 1 hour and 20 minutes" does not.
     * Rounds DOWN to the half hour, so what may still be taken never promises time the
     * request form would refuse. Display only: requests still take any number of
     * minutes, and HR's tables keep the exact figures (see hours()).
     */
    public static function rounded(float $hours, ?float $hoursPerDay, string $units = 'hr_leave.units'): string
    {
        $negative = $hours < 0;
        [$days, $rest] = LeaveRequestPricing::splitDays(abs($hours), $hoursPerDay);
        // A hair under a half hour after float arithmetic is that half hour, not the one below.
        $halves = (int) floor(($rest + 0.001) * 2);
        $wholeHours = intdiv($halves, 2);
        $parts = [];

        if ($days > 0) {
            $parts[] = trans_choice($units.'.days', $days, ['count' => $days]);
        }

        if ($halves % 2 === 1) {
            $parts[] = trans_choice($units.'.hours_half', $wholeHours, ['count' => $wholeHours]);
        } elseif ($wholeHours > 0) {
            $parts[] = trans_choice($units.'.hours', $wholeHours, ['count' => $wholeHours]);
        }

        if ($parts === []) {
            return trans_choice($units.'.days', 0, ['count' => 0]);
        }

        $text = implode(__($units.'.and'), $parts);

        return $negative ? '−'.$text : $text;
    }

    /**
     * A balance figure for the employee's own cards. A contract under the
     * 2027 rules keeps half days and minutes, so it is shown as it is: "17½
     * days" when exactly half a working day is left over, otherwise days,
     * hours and minutes, never below zero (R7, R13). Older balances keep
     * rounded().
     */
    public static function forBalance(LeaveBalance $balance, float $hours, ?float $hoursPerDay, string $units = 'hr_leave.units'): string
    {
        if (! $balance->usesNewRules()) {
            return self::rounded($hours, $hoursPerDay, $units);
        }

        $hours = max(0.0, round($hours, 2));
        [$days, $rest] = LeaveRequestPricing::splitDays($hours, $hoursPerDay);

        if ($hoursPerDay && $rest > 0 && abs($rest - $hoursPerDay / 2) < 0.01) {
            return trans_choice($units.'.days_half', (int) $days, ['count' => DayFigure::format($days + 0.5)]);
        }

        return self::hours($hours, $hoursPerDay, $units);
    }

    /** How long a stored request is (its snapshot, else the legacy rule). */
    public static function duration(LeaveRequest $leaveRequest, ?float $hoursPerDay, string $units = 'hr_leave.units'): string
    {
        $hours = app(LeaveRequestPricing::class)->deductionHours($leaveRequest);

        return self::hours($hours, $leaveRequest->type === LeaveWindow::HOUR ? null : $hoursPerDay, $units);
    }

    /** "25-10-2026 → 26-10-2026" / "25-10-2026, 09:00 → 11:00". */
    public static function period(LeaveRequest $leaveRequest): string
    {
        return LeaveRequestDraft::describePeriod($leaveRequest);
    }

    public static function status(LeaveRequest $leaveRequest): LeaveRequestStatus
    {
        return LeaveRequestStatus::of($leaveRequest->status);
    }
}
