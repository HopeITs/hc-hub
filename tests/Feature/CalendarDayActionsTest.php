<?php

use App\Support\Modules\ModuleRegistry;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Modules\Core\Models\User;
use Modules\Hr\Models\Employee;
use Modules\Hr\Support\Calendar\AddHolidayDayAction;
use Modules\Hr\Support\Calendar\RequestLeaveDayAction;
use Spatie\Permission\Models\Permission;
use Tests\Fixtures\Modules\Sample\SampleCalendarDayAction;
use Tests\Fixtures\Modules\Sample\SampleServiceProvider;

/*
| The calendar's click-a-day menu and top Add dropdown: "Show this day" is
| for everyone; the adds come from what modules register
| (ModuleRegistry::addCalendarDayAction), each shown only to who may use it.
*/

beforeEach(function () {
    $this->travelTo('2026-11-11 09:00:00');
});

function calendarViewer(string $role = 'Team Member'): User
{
    $user = User::factory()->role($role)->create();
    $user->employee_id = Employee::factory()->create()->id;
    $user->saveQuietly();

    return $user->refresh();
}

test('every viewer gets "Show this day" first in the click-a-day menu, even with nothing to add', function () {
    Livewire::actingAs(calendarViewer())
        ->test('tracking::calendar.index')
        ->assertSee('data-test="calendar-context-menu"', false)
        ->assertSeeInOrder(['data-test="calendar-context-menu"', '$wire.openDayDetail(menuDate)', 'calendar-context-show-day'], false)
        ->assertSee('menuOpen = true', false)
        ->assertDontSee('data-test="calendar-context-add-task"', false);
});

test('a registered action shows in the day menu and the Add dropdown for an allowed user, with the day swapped in the browser', function () {
    $this->app->register(SampleServiceProvider::class);

    Livewire::actingAs(calendarViewer())
        ->test('tracking::calendar.index')
        ->assertSee('data-test="calendar-context-action-sample-add"', false)
        ->assertSee('data-test="calendar-add-action-sample-add"', false)
        ->assertSee('Sample add')
        ->assertSee(e(route('sample.index', ['date' => '1900-01-01'])), false)
        ->assertSee("replace('1900-01-01', menuDate)", false)
        ->assertSee(e(route('sample.index', ['date' => '2026-11-11'])), false);
});

test('an action the user is not allowed is not offered', function () {
    $this->app->register(SampleServiceProvider::class);
    Gate::define(SampleServiceProvider::Ability, fn (): bool => false);

    Livewire::actingAs(calendarViewer())
        ->test('tracking::calendar.index')
        ->assertDontSee('data-test="calendar-context-action-sample-add"', false)
        ->assertDontSee('data-test="calendar-add-action-sample-add"', false)
        ->assertDontSee('data-test="calendar-add-button"', false);
});

test('registering the same action twice lists it once', function () {
    $registry = app(ModuleRegistry::class);
    $registry->addCalendarDayAction(SampleCalendarDayAction::class);
    $registry->addCalendarDayAction(SampleCalendarDayAction::class);

    $sampleActions = array_filter($registry->calendarDayActions(), fn ($action): bool => $action instanceof SampleCalendarDayAction);

    expect($sampleActions)->toHaveCount(1);
});

test('HR actions follow their permissions and carry the clicked day to their pages', function () {
    $allowed = calendarViewer();
    $allowed->givePermissionTo(Permission::findOrCreate('leaves.create', 'web'));
    $denied = calendarViewer();
    $denied->revokePermissionTo('leaves.create');

    expect(app(RequestLeaveDayAction::class)->allows($allowed))->toBeTrue()
        ->and(app(RequestLeaveDayAction::class)->allows($denied))->toBeFalse()
        ->and(app(AddHolidayDayAction::class)->allows(calendarViewer('super-admin')))->toBeTrue()
        ->and(app(AddHolidayDayAction::class)->allows($denied))->toBeFalse();

    Livewire::actingAs($allowed)
        ->test('tracking::calendar.index')
        ->assertSee('data-test="calendar-context-action-request-leave"', false)
        ->assertDontSee('data-test="calendar-context-action-add-holiday"', false);

    Livewire::withQueryParams(['new' => 1, 'date' => '2026-11-20'])
        ->actingAs($allowed)
        ->test('hr::leave.index')
        ->assertSet('showRequestModal', true)
        ->assertSet('startAt', '2026-11-20')
        ->assertSet('endAt', '2026-11-20');
});
