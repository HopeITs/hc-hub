<?php

use App\Models\UserNotification;
use Livewire\Livewire;
use Modules\Core\Models\City;
use Modules\Core\Models\User;
use Modules\Hr\Enums\MaritalStatus;
use Modules\Hr\Models\Employee;
use Modules\Hr\Support\Employees\ProfileEditNotifier;
use Modules\Hr\Support\Settings\HrAccess;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/*
| Meeting 19/11 (HR 043946942 "Profile: employees edit their own record
| directly and HR is told"): an active employee edits every section of their own
| profile (contact, skills, work contact, marital status and children) and adds
| education, experience, course and relative rows, with no approval. HR of the
| employee's city reads what changed; sensitive values are withheld.
*/

beforeEach(function () {
    HrAccess::flush();

    $this->city = City::factory()->create();
    $this->other = City::factory()->create();
    $this->employee = Employee::factory()->create([
        'city_id' => $this->city->id,
        'username' => 'lina.saleh',
        'is_active' => true,
        'skills' => 'reading',
        'personal_phone' => '0922222222',
        'marital_status' => MaritalStatus::Single->value,
    ]);
    $this->self = User::factory()->create(['employee_id' => $this->employee->id])->fresh();

    $hrRole = fn (City $city) => tap(Role::findOrCreate('HR-'.strtoupper($city->slug), 'web'), fn (Role $role) => $role->givePermissionTo(
        Permission::findOrCreate('employees.view', 'web'),
        Permission::findOrCreate('employees.update', 'web'),
    ));
    $hrRole($this->city);
    $hrRole($this->other);

    $this->hr = User::factory()->role('HR-'.strtoupper($this->city->slug))->create()->fresh();
    $this->otherHr = User::factory()->role('HR-'.strtoupper($this->other->slug))->create()->fresh();
    $this->colleague = User::factory()->create(['employee_id' => Employee::factory()->create(['city_id' => $this->city->id])->id])->fresh();
});

function ownProfile(User $user, Employee $employee)
{
    return Livewire::actingAs($user)->test('hr::employees.show', ['employee' => $employee]);
}

function profileNotices(User $user)
{
    return UserNotification::query()->where('notifiable_id', $user->id)->where('module', ProfileEditNotifier::MODULE)->get();
}

test('the owner edits work contact and family status, and no other section is open to them', function () {
    ownProfile($this->self, $this->employee)->call('openSection', 'work-contact')
        ->set('sectionFields.work_phone', '٠٩٣٣٣٣٣٣٣٣')
        ->set('sectionFields.telegram_work', '@lina')
        ->call('saveSection')->assertHasNoErrors();

    ownProfile($this->self, $this->employee->fresh())->call('openSection', 'family-status')
        ->set('sectionFields.marital_status', (string) MaritalStatus::Married->value)
        ->set('sectionFields.children', '2')
        ->call('saveSection')->assertHasNoErrors();

    $fresh = $this->employee->fresh();
    expect([$fresh->work_phone, $fresh->telegram_work, (int) $fresh->marital_status, $fresh->children])->toBe(['0933333333', '@lina', MaritalStatus::Married->value, 2]);

    foreach (['identity', 'contracts', 'salary'] as $section) {
        ownProfile($this->self, $this->employee)->call('openSection', $section)->assertNotFound();
    }

    ownProfile($this->colleague, $this->employee)->call('openSection', 'family-status')->assertNotFound();
    ownProfile($this->otherHr, $this->employee)->call('openSection', 'work-contact')->assertNotFound();
});

test('family status is validated and a refused save writes nothing', function () {
    ownProfile($this->self, $this->employee)->call('openSection', 'family-status')
        ->set('sectionFields.marital_status', '99')
        ->set('sectionFields.children', '-1')
        ->call('saveSection')
        ->assertHasErrors(['sectionFields.marital_status', 'sectionFields.children']);

    expect((int) $this->employee->fresh()->marital_status)->toBe(MaritalStatus::Single->value);
});

test('hr of the city reads what changed, with sensitive values withheld', function () {
    ownProfile($this->self, $this->employee)->call('openSection', 'skills')
        ->set('sectionFields.skills', 'teamwork,first aid')
        ->set('sectionFields.interests', '')
        ->call('saveSection')->assertHasNoErrors();
    ownProfile($this->self, $this->employee->fresh())->call('openSection', 'personal-contact')
        ->set('sectionFields.personal_phone', '0966666666')
        ->call('saveSection')->assertHasNoErrors();

    $notices = profileNotices($this->hr);
    expect($notices)->toHaveCount(2)
        ->and(profileNotices($this->otherHr))->toBeEmpty()
        ->and(profileNotices($this->self))->toBeEmpty()
        ->and(profileNotices($this->colleague))->toBeEmpty();

    $text = $notices->map(fn ($notice) => json_encode($notice->toArray()))->implode(' ');
    expect($text)->toContain('teamwork,first aid')->and($text)->not->toContain('0966666666')->and($text)->not->toContain('0922222222');
});

test('nothing is sent without a change or when hr edits', function () {
    ownProfile($this->self, $this->employee)->call('openSection', 'skills')->call('saveSection')->assertHasNoErrors();
    ownProfile($this->hr, $this->employee)->call('openSection', 'skills')
        ->set('sectionFields.skills', 'leadership')->call('saveSection')->assertHasNoErrors();

    expect(profileNotices($this->hr))->toBeEmpty();
});

test('the owner adds new rows to their own record and hr is told, nothing else is open to them', function () {
    ownProfile($this->self, $this->employee)->call('openRecord', 'relative')
        ->set('record.name', 'Sami')->set('record.relation', '1')->set('record.phone', '0900000000')
        ->call('saveRecord')->assertHasNoErrors();

    expect($this->employee->relatives()->pluck('name')->all())->toBe(['Sami'])
        ->and(profileNotices($this->hr))->toHaveCount(1)
        ->and(json_encode(profileNotices($this->hr)->first()->toArray()))->toContain('Sami')->not->toContain('0900000000');

    $row = $this->employee->relatives()->first();

    // Editing, removing and documents stay with HR; a colleague cannot add to someone else.
    ownProfile($this->self, $this->employee)->call('openRecord', 'relative', $row->id)->assertNotFound();
    ownProfile($this->self, $this->employee)->call('confirmRecordDelete', 'relative', $row->id)->assertNotFound();
    ownProfile($this->self, $this->employee)->call('openRecord', 'attachment')->assertNotFound();
    ownProfile($this->colleague, $this->employee)->call('openRecord', 'education')->assertNotFound();
});

test('a former employee cannot edit or add anything to their own record', function () {
    $this->employee->update(['is_active' => false]);

    ownProfile($this->self, $this->employee->fresh())->call('openSection', 'skills')->assertNotFound();
    ownProfile($this->self, $this->employee->fresh())->call('openRecord', 'education')->assertNotFound();
});
