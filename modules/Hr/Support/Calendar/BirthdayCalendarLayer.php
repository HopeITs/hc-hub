<?php

declare(strict_types=1);

namespace Modules\Hr\Support\Calendar;

use App\Enums\StatusTone;
use App\Support\Modules\Contracts\CalendarLayerSource;
use Carbon\CarbonImmutable;
use Modules\Core\Models\User;
use Modules\Hr\Models\Employee;
use Modules\Hr\Support\Desk\HrViewer;

/**
 * The birthdays layer of the calendar: the active people of the viewer's
 * team (HrViewer, the same people the Birthdays Desk card is about) on the
 * day of their birthday, every year the days on screen cover. Only the name
 * is shown, never the year of birth or the age. Someone born on 29 February
 * is shown on 1 March in a year without one, as the Desk card greets them.
 */
final class BirthdayCalendarLayer implements CalendarLayerSource
{
    public function key(): string
    {
        return 'birthday';
    }

    public function label(): string
    {
        return __('hr_leave.calendar.layers.birthday');
    }

    public function icon(): string
    {
        return 'cake';
    }

    public function tone(): StatusTone
    {
        return StatusTone::Neutral;
    }

    public function leads(): bool
    {
        return false;
    }

    public function allows(User $user): bool
    {
        return $user->employee_id !== null;
    }

    /**
     * @return array<string, list<array{id: string, title: string, context: string|null, href: string|null}>>
     */
    public function between(User $user, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $ids = HrViewer::for($user)->teamIds();
        $datesByMonthDay = $this->datesByMonthDay($from->startOfDay(), $to->startOfDay());

        if ($ids === [] || $datesByMonthDay === []) {
            return [];
        }

        $monthDays = array_keys($datesByMonthDay);

        $employees = Employee::query()
            ->select([...Employee::NameColumns, 'actual_dob'])
            ->whereIn('id', $ids)
            ->where('is_active', true)
            ->whereNotNull('actual_dob')
            ->whereRaw("DATE_FORMAT(actual_dob, '%m-%d') IN (".implode(', ', array_fill(0, count($monthDays), '?')).')', $monthDays)
            ->get()
            ->sortBy(fn (Employee $employee): string => (string) $employee->name);

        $days = [];

        foreach ($employees as $employee) {
            foreach ($datesByMonthDay[$employee->actual_dob->format('m-d')] ?? [] as $date) {
                $days[$date][] = [
                    'id' => 'birthday-'.$employee->id,
                    'title' => (string) $employee->name,
                    'context' => null,
                    'href' => null,
                ];
            }
        }

        ksort($days);

        return $days;
    }

    /**
     * Each day between two days under its 'm-d', the range possibly crossing
     * a year. In a year without 29 February, its 1 March also stands for it.
     *
     * @return array<string, list<string>> 'm-d' => Y-m-d days
     */
    private function datesByMonthDay(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $dates = [];

        for ($day = $from; $day->lte($to); $day = $day->addDay()) {
            $dates[$day->format('m-d')][] = $day->toDateString();

            if ($day->format('m-d') === '03-01' && ! $day->isLeapYear()) {
                $dates['02-29'][] = $day->toDateString();
            }
        }

        return $dates;
    }
}
