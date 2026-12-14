<?php

use App\Models\Media;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Modules\Core\Models\City;
use Modules\Core\Models\User;
use Modules\Hr\Models\Employee;
use Modules\Hr\Models\Relative;
use Modules\Hr\Support\Employees\HrMedia;
use Modules\Hr\Support\Files\HrFiles;
use Modules\Hr\Support\Settings\HrAccess;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/*
| The Relatives and Attachments tabs of the employee form edit their rows in
| place, as HR's tabs do: add a row, remove a row, one Save for the tab. Same
| access as the profile's Family tab, same rules as its record dialog.
*/

beforeEach(function () {
    HrAccess::flush();
    Storage::fake('hr');

    $this->city = City::factory()->create();
    $this->employee = Employee::factory()->create(['city_id' => $this->city->id, 'username' => 'lina.saleh', 'is_active' => true]);
    $this->self = User::factory()->create(['employee_id' => $this->employee->id])->fresh();

    Role::findOrCreate('HR-'.strtoupper($this->city->slug), 'web')->givePermissionTo(
        Permission::findOrCreate('employees.view', 'web'),
        Permission::findOrCreate('employees.update', 'web'),
    );
    $this->hr = User::factory()->role('HR-'.strtoupper($this->city->slug))->create()->fresh();
    $this->colleague = User::factory()->create(['employee_id' => Employee::factory()->create(['city_id' => $this->city->id])->id])->fresh();
});

function familyTab(User $user, Employee $employee, string $kind)
{
    return Livewire::actingAs($user)->test('hr::employees.form-family', ['employeeId' => $employee->id, 'kind' => $kind]);
}

test('the relatives tab lists the saved rows for HR', function () {
    Relative::query()->create(['employee_id' => $this->employee->id, 'name' => 'Sami Saleh', 'phone' => '0911111111', 'relation' => '1']);

    familyTab($this->hr, $this->employee, 'relative')
        ->assertSet('rows.0.name', 'Sami Saleh')
        ->assertSeeHtml('data-test="save-family"');
});

test('adding relative rows and saving persists them', function () {
    familyTab($this->hr, $this->employee, 'relative')
        ->call('addRow')->call('addRow')
        ->set('rows.0.name', 'Sami Saleh')->set('rows.0.relation', '1')->set('rows.0.phone', '0911111111')
        ->set('rows.1.name', 'Mona Saleh')->set('rows.1.relation', '3')
        ->call('save')->assertHasNoErrors()
        ->assertSet('rows.0.id', fn ($id) => $id !== null);

    expect($this->employee->relatives()->orderBy('id')->pluck('name')->all())->toBe(['Sami Saleh', 'Mona Saleh']);
});

test('removing a saved relative deletes it and an unsaved row just disappears', function () {
    $relative = Relative::query()->create(['employee_id' => $this->employee->id, 'name' => 'Sami Saleh', 'phone' => null, 'relation' => '1']);

    familyTab($this->hr, $this->employee, 'relative')
        ->call('addRow')->call('removeRow', 1)->assertCount('rows', 1)
        ->call('removeRow', 0)->assertCount('rows', 0);

    expect(Relative::query()->whereKey($relative->id)->exists())->toBeFalse();
});

test('a relative row without a name or relation shows validation errors', function () {
    familyTab($this->hr, $this->employee, 'relative')
        ->call('addRow')
        ->call('save')
        ->assertHasErrors(['rows.0.name' => 'required', 'rows.0.relation' => 'required']);

    expect($this->employee->relatives()->count())->toBe(0);
});

test('an attachment row needs a file and saves with its name and category', function () {
    familyTab($this->hr, $this->employee, 'attachment')
        ->call('addRow')
        ->set('rows.0.name', 'ID copy')->set('rows.0.category', 'personal_documents')
        ->call('save')->assertHasErrors(['rows.0.file' => 'required'])
        ->set('rows.0.file', UploadedFile::fake()->create('id.pdf', 20, 'application/pdf'))
        ->call('save')->assertHasNoErrors()
        ->assertSet('rows.0.name', 'ID copy');

    $media = HrMedia::for(HrMedia::EMPLOYEE, $this->employee->id, 'attachments');
    expect($media)->toHaveCount(1)
        ->and(HrMedia::property($media->first(), 'category'))->toBe('personal_documents');
    // Stored encrypted in the hub's file store, never in the clear on the HR disk (D8).
    Storage::disk('hr')->assertMissing(HrMedia::path($media->first()));
    expect(Media::query()->where('hr_media_id', $media->first()->id)->sole()->isEncrypted())->toBeTrue()
        ->and(HrFiles::contents($media->first()))->not->toBeNull();
});

test('removing a saved attachment deletes its row and file', function () {
    $component = familyTab($this->hr, $this->employee, 'attachment')
        ->call('addRow')->set('rows.0.name', 'CV')->set('rows.0.file', UploadedFile::fake()->create('cv.pdf', 20, 'application/pdf'))
        ->call('save')->assertHasNoErrors();

    $media = HrMedia::for(HrMedia::EMPLOYEE, $this->employee->id, 'attachments')->first();

    $component->call('removeRow', 0)->assertCount('rows', 0);

    expect(DB::table('hr_media')->where('id', $media->id)->exists())->toBeFalse();
    Storage::disk('hr')->assertMissing(HrMedia::path($media));
});

test('a colleague is refused both tabs', function () {
    familyTab($this->colleague, $this->employee, 'relative')->assertForbidden();
    familyTab($this->colleague, $this->employee, 'attachment')->assertForbidden();
});

test('the employee may add relatives to their own record but not documents or removals', function () {
    $existing = Relative::query()->create(['employee_id' => $this->employee->id, 'name' => 'Sami Saleh', 'phone' => null, 'relation' => '1']);

    familyTab($this->self, $this->employee, 'relative')
        ->call('addRow')->set('rows.1.name', 'Mona Saleh')->set('rows.1.relation', '3')
        ->call('save')->assertHasNoErrors()
        ->call('removeRow', 0)->assertForbidden();

    expect($this->employee->relatives()->count())->toBe(2)->and(Relative::query()->whereKey($existing->id)->exists())->toBeTrue();

    familyTab($this->self, $this->employee, 'attachment')->assertForbidden();
});
