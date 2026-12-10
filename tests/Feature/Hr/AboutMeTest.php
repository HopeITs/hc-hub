<?php

use App\Models\UserNotification;
use Livewire\Livewire;
use Modules\Core\Models\City;
use Modules\Core\Models\User;
use Modules\Hr\Models\Employee;
use Modules\Hr\Models\Interest;
use Modules\Hr\Support\AboutMe\AboutMeMatchNotifier;
use Modules\Hr\Support\AboutMe\InterestSync;
use Modules\Hr\Support\Employees\ProfileEditNotifier;
use Modules\Hr\Support\Settings\HrAccess;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/*
| "About me" (ported from hc-hr, 2026-12-03): a personal space on the profile
| with interests colleagues can share. Only the owner edits it, colleagues see
| it once it is shared, HR of the city always does, and people who asked are
| told (at most once a day) when a sharing colleague adds an interest they have.
*/

beforeEach(function () {
    HrAccess::flush();

    $this->city = City::factory()->create();
    $person = function (string $username, array $attributes = []): array {
        $employee = Employee::factory()->create(['city_id' => $this->city->id, 'username' => $username, 'is_active' => true, ...$attributes]);

        return [$employee, User::factory()->create(['employee_id' => $employee->id])->fresh()];
    };

    [$this->lina, $this->linaUser] = $person('lina.saleh');
    [$this->omar, $this->omarUser] = $person('omar.haddad');

    Role::findOrCreate('HR-'.strtoupper($this->city->slug), 'web')->givePermissionTo(
        Permission::findOrCreate('employees.view', 'web'),
        Permission::findOrCreate('employees.update', 'web'),
    );
    $this->hr = User::factory()->role('HR-'.strtoupper($this->city->slug))->create()->fresh();
});

function aboutMe(User $user, Employee $employee)
{
    return Livewire::actingAs($user)->test('hr::employees.about-me', ['employeeId' => $employee->id]);
}

function matchNotices(User $user)
{
    return UserNotification::query()->where('notifiable_id', $user->id)->where('group_key', 'like', AboutMeMatchNotifier::GROUP_PREFIX.'%')->get();
}

test('matching ignores Arabic spelling variants, the article and case', function () {
    expect(Interest::normalize('القراءة'))->toBe(Interest::normalize('قراءه'))
        ->and(Interest::normalize('الأفلام'))->toBe(Interest::normalize('افلام'))
        ->and(Interest::normalize('Board  Games '))->toBe(Interest::normalize('board games'));
});

test('setting interests writes the shared tags and the older column, and an edit of the column carries back', function () {
    app(InterestSync::class)->set($this->lina, ['Chess', 'القراءة', 'chess']);

    $lina = $this->lina->fresh();
    // "القراءة" is the suggested Reading row, so one interest stands for both languages.
    expect($lina->interestTags->pluck('key_en')->sort()->values()->all())->toBe(['chess', 'reading'])
        ->and(json_decode((string) $lina->interests, true))->toBe(['Chess', 'Reading']);

    $lina->forceFill(['interests' => 'Hiking, Chess'])->save();

    expect($lina->fresh()->interestTags->map->label->sort()->values()->all())->toBe(['Chess', 'Hiking']);
});

test('the owner saves their space and HR of the city is told what changed', function () {
    aboutMe($this->linaUser, $this->lina)
        ->call('edit')
        ->set('aboutMe', 'From Aleppo.')
        ->set('askMeAbout', 'Excel tricks')
        ->set('newTag', 'Chess')->call('addTag')
        ->set('shared', true)
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('editing', false);

    $lina = $this->lina->fresh();
    expect([$lina->about_me, $lina->ask_me_about, $lina->about_shared])->toBe(['From Aleppo.', 'Excel tricks', true])
        ->and($lina->interestTags->map->label->all())->toBe(['Chess'])
        ->and(UserNotification::query()->where('notifiable_id', $this->hr->id)->where('module', ProfileEditNotifier::MODULE)->count())->toBe(1);
});

test('only the owner may edit their space', function () {
    aboutMe($this->omarUser, $this->lina)->call('edit')->assertForbidden();
    aboutMe($this->hr, $this->lina)->call('save')->assertForbidden();
});

test('a colleague sees the space only once it is shared, while the owner and HR always do', function () {
    $this->lina->forceFill(['about_me' => 'From Aleppo.'])->save();

    aboutMe($this->omarUser, $this->lina)->assertDontSee('From Aleppo.');
    aboutMe($this->linaUser, $this->lina)->assertSee('From Aleppo.');
    aboutMe($this->hr, $this->lina)->assertSee('From Aleppo.')->assertSee(__('hr_about_me.sharing.hr_only'));

    $this->lina->forceFill(['about_shared' => true])->save();

    aboutMe($this->omarUser, $this->lina)->assertSee('From Aleppo.');
});

test('a sharing colleague adding an interest tells only those who asked, once a day', function () {
    app(InterestSync::class)->set($this->omar, ['Chess']);
    $this->omar->forceFill(['about_notify_matches' => true])->save();
    $quiet = Employee::factory()->create(['city_id' => $this->city->id, 'is_active' => true]);
    User::factory()->create(['employee_id' => $quiet->id]);
    app(InterestSync::class)->set($quiet, ['Chess']);

    $notifier = app(AboutMeMatchNotifier::class);
    $this->lina->forceFill(['about_shared' => true])->save();

    expect($notifier->added($this->lina, app(InterestSync::class)->set($this->lina, ['Chess'])))->toBe(1)
        ->and(matchNotices($this->omarUser))->toHaveCount(1)
        ->and($notifier->added($this->lina, app(InterestSync::class)->set($this->lina, ['Chess', 'Hiking'])))->toBe(0);
});

test('nothing is sent while the person does not share their space', function () {
    app(InterestSync::class)->set($this->omar, ['Chess']);
    $this->omar->forceFill(['about_notify_matches' => true])->save();

    $added = app(InterestSync::class)->set($this->lina, ['Chess']);

    expect(app(AboutMeMatchNotifier::class)->added($this->lina->fresh(), $added))->toBe(0)
        ->and(matchNotices($this->omarUser))->toBeEmpty();
});

test('the interest page lists only active colleagues who share their space', function () {
    app(InterestSync::class)->set($this->lina, ['Chess']);
    app(InterestSync::class)->set($this->omar, ['Chess']);
    $this->lina->forceFill(['about_shared' => true])->save();
    $chess = Interest::query()->where('key_en', 'chess')->sole();

    $this->actingAs($this->omarUser)->get(route('hr.employees.interests', $chess))
        ->assertOk()
        ->assertSee(route('hr.employees.show', 'lina.saleh'))
        ->assertDontSee(route('hr.employees.show', 'omar.haddad'));
});

test('the interest page needs a signed-in user', function () {
    $this->get(route('hr.employees.interests'))->assertRedirect(route('login'));
});
