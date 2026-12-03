<?php

declare(strict_types=1);

namespace Tests\Fixtures\Modules\Sample;

use App\Support\Modules\Contracts\CalendarDayAction;
use Carbon\CarbonImmutable;
use Modules\Core\Models\User;

final class SampleCalendarDayAction implements CalendarDayAction
{
    public function key(): string
    {
        return 'sample-add';
    }

    public function label(): string
    {
        return 'Sample add';
    }

    public function icon(): string
    {
        return 'plus';
    }

    public function allows(User $user): bool
    {
        return $user->can(SampleServiceProvider::Ability);
    }

    public function href(CarbonImmutable $day): string
    {
        return route('sample.index', ['date' => $day->toDateString()]);
    }
}
