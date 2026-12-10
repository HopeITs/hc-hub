<?php

declare(strict_types=1);

namespace Modules\MediaRequests\Support;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * The media team's working time (media-requests.work): working days and the
 * hours of a day, in the team's timezone. The reminders count only these.
 */
final class WorkingHours
{
    public function isWorkDay(CarbonInterface $date): bool
    {
        return in_array($date->isoWeekday(), $this->days(), true);
    }

    /**
     * The first working day after $date.
     */
    public function nextWorkDay(CarbonInterface $date): Carbon
    {
        $next = Carbon::instance($date)->addDay();

        while (! $this->isWorkDay($next)) {
            $next->addDay();
        }

        return $next;
    }

    /**
     * Working minutes between two moments: only working days, only between
     * the day's start and end, in the team's timezone.
     */
    public function workMinutesBetween(CarbonInterface $from, ?CarbonInterface $to = null): int
    {
        $from = Carbon::instance($from)->setTimezone($this->timezone());
        $to = Carbon::instance($to ?? now())->setTimezone($this->timezone());
        [$startHour, $startMinute] = $this->time('from', '09:00');
        [$endHour, $endMinute] = $this->time('to', '17:00');
        $minutes = 0;

        for ($day = $from->copy()->startOfDay(); $day->lte($to); $day->addDay()) {
            if (! $this->isWorkDay($day)) {
                continue;
            }

            $start = max($day->copy()->setTime($startHour, $startMinute)->getTimestamp(), $from->getTimestamp());
            $end = min($day->copy()->setTime($endHour, $endMinute)->getTimestamp(), $to->getTimestamp());
            $minutes += max(0, intdiv($end - $start, 60));
        }

        return $minutes;
    }

    public function timezone(): string
    {
        return (string) config('media-requests.work.timezone', 'Asia/Damascus');
    }

    /**
     * @return list<int> ISO weekdays
     */
    private function days(): array
    {
        return array_values(array_map(intval(...), (array) config('media-requests.work.days', [1, 2, 3, 4, 5])));
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function time(string $key, string $default): array
    {
        [$hour, $minute] = array_map(intval(...), explode(':', (string) config('media-requests.work.'.$key, $default)));

        return [$hour, $minute];
    }
}
