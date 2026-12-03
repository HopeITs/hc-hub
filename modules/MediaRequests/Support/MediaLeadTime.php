<?php

declare(strict_types=1);

namespace Modules\MediaRequests\Support;

use Carbon\CarbonInterface;
use Closure;
use Illuminate\Support\Carbon;

/**
 * The media team's working time, for deadlines.
 *
 * The team works Monday to Friday, 9:00 to 17:00 (Damascus). A request counts
 * from the moment the team can start on it: sent on a working day before
 * 13:00, that day counts; later, or on a weekend, it starts the next working
 * day. Each request type takes a number of working days (config
 * media-requests.work.turnaround); anything done outside (print shop, market)
 * then also needs days when the market is open, which closes on Friday.
 *
 *   Friday 16:30, new design (4 days)  ->  Monday, Tuesday, Wednesday, Thursday
 *
 * A needed-by date earlier than that is a rush and needs a reason.
 */
final class MediaLeadTime
{
    /**
     * The earliest date the team can deliver this request, if sent at $now.
     *
     * @param  array<string, mixed>  $answers
     */
    public function earliest(?string $service, ?string $type, array $answers = [], ?CarbonInterface $now = null): ?Carbon
    {
        $plan = $this->plan($service, $type, $answers);

        if ($plan === null) {
            return null;
        }

        [$teamDays, $outsideDays] = $plan;
        $day = $this->firstDay($now);

        // The first working day counts as day one.
        $day = $this->addDays($day, max(0, $teamDays - 1), $this->workDays());

        if ($outsideDays > 0) {
            $day = $this->addDays($day->copy()->addDay(), $outsideDays - 1, $this->outsideDays());
        }

        return $day->startOfDay();
    }

    /**
     * [team working days, outside days] for a request type, or null when the type is unknown.
     *
     * @param  array<string, mixed>  $answers
     * @return array{0: int, 1: int}|null
     */
    public function plan(?string $service, ?string $type, array $answers = []): ?array
    {
        $plan = config('media-requests.work.turnaround', [])[$service.'.'.$type] ?? null;

        if ($plan === null) {
            return null;
        }

        [$team, $outside] = [(int) $plan[0], (int) $plan[1]];

        if ($service === '001' && $type === 'new' && ($answers['alsoPrint'] ?? null) === 'yes') {
            $outside += (int) config('media-requests.work.print_with_design', 2);
        }

        return [max(1, $team), $outside];
    }

    /**
     * @param  array<string, mixed>  $answers
     */
    public function needsOutside(?string $service, ?string $type, array $answers = []): bool
    {
        return ($this->plan($service, $type, $answers)[1] ?? 0) > 0;
    }

    public function isWorkDay(CarbonInterface $date): bool
    {
        return in_array($date->isoWeekday(), $this->workDays(), true);
    }

    /**
     * The day work can start: today if it is a working day and early enough, else the next working day.
     */
    public function firstDay(?CarbonInterface $now = null): Carbon
    {
        $now = Carbon::instance($now ?? now())->setTimezone($this->timezone());
        [$hour, $minute] = array_map(intval(...), explode(':', (string) config('media-requests.work.same_day_until', '13:00')));

        $day = $now->copy()->startOfDay();

        if (! $this->isWorkDay($day) || $now->hour * 60 + $now->minute >= $hour * 60 + $minute) {
            $day = $this->next($day->addDay(), $this->workDays());
        }

        return $day;
    }

    /**
     * Earlier than the team can do it in working time, so it needs a reason.
     * Before the type is known, a plain "less than rush_days" rule.
     *
     * @param  array<string, mixed>  $answers
     */
    public function isRush(?string $date, ?string $service = null, ?string $type = null, array $answers = []): bool
    {
        if ($date === null || $date === '') {
            return false;
        }

        try {
            $needed = Carbon::parse($date)->startOfDay();
        } catch (\Throwable) {
            return false;
        }

        $earliest = $this->earliest($service, $type, $answers);

        if ($earliest !== null) {
            return $needed->lt($earliest);
        }

        return today()->diffInDays($needed, false) < (int) config('media-requests.rush_days', 2);
    }

    /**
     * Validation rule: the needed-by date is a working day.
     */
    public function workDayRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            try {
                $day = Carbon::parse((string) $value);
            } catch (\Throwable) {
                return;
            }

            if (! $this->isWorkDay($day)) {
                $fail(__('media_requests.errors.weekend'));
            }
        };
    }

    /**
     * @return list<int>
     */
    private function workDays(): array
    {
        return array_values(array_map(intval(...), (array) config('media-requests.work.days', [1, 2, 3, 4, 5])));
    }

    /**
     * @return list<int>
     */
    private function outsideDays(): array
    {
        return array_values(array_map(intval(...), (array) config('media-requests.work.outside_days', [1, 2, 3, 4])));
    }

    private function timezone(): string
    {
        return (string) config('media-requests.work.timezone', 'Asia/Damascus');
    }

    /**
     * @param  list<int>  $allowed
     */
    private function next(Carbon $day, array $allowed): Carbon
    {
        while (! in_array($day->isoWeekday(), $allowed, true)) {
            $day->addDay();
        }

        return $day;
    }

    /**
     * Move forward $n allowed days from $day (which is moved onto an allowed day first).
     *
     * @param  list<int>  $allowed
     */
    private function addDays(Carbon $day, int $n, array $allowed): Carbon
    {
        $day = $this->next($day->copy(), $allowed);

        while ($n > 0) {
            $day = $this->next($day->addDay(), $allowed);
            $n--;
        }

        return $day;
    }
}
