<?php

declare(strict_types=1);

namespace Modules\Hr\Support\Inbox;

use App\Support\Modules\Contracts\DeskAgendaSource;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Route;
use Modules\Core\Models\User;
use Modules\Hr\Models\LeaveRequest;
use Modules\Hr\Support\Desk\HrViewer;
use Modules\Hr\Support\Desk\TeamLeaves;
use Modules\Hr\Support\Desk\UpcomingHolidays;

/**
 * The HR rows of the Desk's agenda: the holidays that apply to the viewer's
 * program and governorate, and the approved leave of the people in their team
 * (the same reads the HR calendar card makes). Always today or later; a past
 * day is never overdue, so a window that ends before today gets nothing.
 *
 * @phpstan-type Item array{key: string, kind: string, date: CarbonImmutable, title: string, context: string, project: string|null, href: string}
 */
final class DeskAgenda implements DeskAgendaSource
{
    /**
     * The furthest day ahead holidays are read.
     */
    private const int HolidayDays = 60;

    /**
     * @return Collection<int, Item>
     */
    public function between(User $user, CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        $today = CarbonImmutable::today();

        if ($user->employee_id === null || $to->lt($today)) {
            return new Collection;
        }

        $viewer = HrViewer::for($user);
        $from = $from->lt($today) ? $today : $from;

        $holidays = app(UpcomingHolidays::class)->for($viewer->programId(), $viewer->cityId(), self::HolidayDays)
            ->filter(fn (array $holiday): bool => $holiday['from']->lte($to))
            ->map(fn (array $holiday): array => $this->item(
                'holiday-'.$holiday['id'].'-'.$holiday['from']->toDateString(),
                'holiday',
                $holiday['from']->lt($from) ? $from : $holiday['from'],
                $holiday['name'],
                $holiday['length'] > 1 ? $holiday['from']->translatedFormat('j M').' – '.$holiday['to']->translatedFormat('j M') : $holiday['from']->translatedFormat('j M'),
                $this->link('hr.leave.holidays'),
            ));

        $leaves = app(TeamLeaves::class)->between($viewer->othersIds(), $from, $to)
            ->map(function (LeaveRequest $leave) use ($from): array {
                $start = CarbonImmutable::instance($leave->start_at)->startOfDay();

                return $this->item(
                    'team-leave-'.$leave->id,
                    'team-leave',
                    $start->lt($from) ? $from : $start,
                    (string) (TeamLeaves::employeeOf($leave)->name ?? '—'),
                    (string) ($leave->leaveBalance?->leaveType->name ?? ''),
                    $this->link('hr.leave.team-calendar'),
                );
            });

        return $holidays->concat($leaves)->whereNotIn('href', [''])->values();
    }

    /**
     * @return Item
     */
    private function item(string $key, string $kind, CarbonImmutable $date, string $title, string $context, string $href): array
    {
        return ['key' => $key, 'kind' => $kind, 'date' => $date, 'title' => $title, 'context' => $context, 'project' => null, 'href' => $href];
    }

    private function link(string $route): string
    {
        return Route::has($route) ? route($route) : '';
    }
}
