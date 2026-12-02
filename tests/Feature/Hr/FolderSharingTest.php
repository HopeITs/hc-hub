<?php

use Livewire\Livewire;
use Modules\Core\Models\User;
use Modules\Hr\Models\Contract;
use Modules\Hr\Models\Department;
use Modules\Hr\Models\Employee;
use Modules\Hr\Models\Folder;
use Modules\Hr\Models\FolderGroupShare;
use Modules\Hr\Models\Position;
use Modules\Hr\Support\Employees\FolderAccess;
use Modules\Hr\Support\Policies\PolicyFolder;
use Spatie\Permission\Models\Permission;

/*
| Folders shared the Google Drive way: viewer / editor roles, groups kept as
| groups (who is in the group now has access), and subfolders taking their
| parent's access unless narrowed. Only the owner deletes.
*/

beforeEach(function () {
    $this->department = Department::factory()->create(['name' => 'Human Resources']);

    $this->person = function (?Department $department = null): User {
        $user = User::factory()->create(['employee_id' => Employee::factory()->create(['is_active' => true])->id]);

        foreach (['archives.view', 'archives.create', 'archives.share', 'archives.download'] as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }

        Contract::factory()->create([
            'employee_id' => $user->employee_id,
            'position_id' => ($department ? Position::factory()->create(['department_id' => $department->id]) : Position::factory()->create())->id,
            'is_active' => true,
        ]);

        return $user->fresh();
    };

    $this->folder = fn (User $owner, string $name, array $attributes = []): Folder => Folder::query()->forceCreate(['name' => $name, 'user_id' => $owner->id] + $attributes);

    $this->sharedPage = function (User $user) {
        app()->forgetScopedInstances();

        return $this->actingAs($user->fresh())->get(route('hr.archives.shared'));
    };
});

test('a group share follows who is in the group now', function () {
    $owner = ($this->person)();
    $member = ($this->person)($this->department);
    $later = ($this->person)();
    $folder = ($this->folder)($owner, 'HR handbook');

    Livewire::actingAs($owner)->test('hr::employees.archives')
        ->call('openShare', $folder->id)
        ->set('groupType', 'department')
        ->set('groupValue', (string) $this->department->id)
        ->call('addGroupShare')
        ->assertHasNoErrors()
        ->call('saveShare')
        ->assertHasNoErrors();

    expect(FolderGroupShare::query()->sole())
        ->folder_id->toBe($folder->id)
        ->group_type->toBe('department')
        ->role->toBe(FolderAccess::VIEWER);

    ($this->sharedPage)($member)->assertOk()->assertSee('HR handbook');
    ($this->sharedPage)($later)->assertOk()->assertDontSee('HR handbook');

    // Joins the department: access with no new share.
    Contract::factory()->create(['employee_id' => $later->employee_id, 'position_id' => Position::factory()->create(['department_id' => $this->department->id])->id, 'is_active' => true]);
    ($this->sharedPage)($later)->assertSee('HR handbook');

    // Leaves it: the contract ends, the access goes.
    Contract::query()->where('employee_id', $member->employee_id)->update(['end_date' => now()->subDay()]);
    expect((new FolderAccess(app(PolicyFolder::class)))->canView($member->fresh(), $folder))->toBeFalse();
});

test('a viewer opens, an editor changes and shares, only the owner deletes', function () {
    $owner = ($this->person)();
    $viewer = ($this->person)();
    $editor = ($this->person)();
    $folder = ($this->folder)($owner, 'Projects');
    $folder->users()->attach([$viewer->id => ['role' => FolderAccess::VIEWER], $editor->id => ['role' => FolderAccess::EDITOR]]);

    ($this->sharedPage)($viewer)->assertSee('Projects')->assertDontSeeHtml('openShare('.$folder->id.')');
    Livewire::actingAs($viewer)->test('hr::employees.archives')->call('openShare', $folder->id)->assertForbidden();
    Livewire::actingAs($viewer)->test('hr::employees.archives')->call('openRename', 'folder', $folder->id)->assertForbidden();

    Livewire::actingAs($editor)->test('hr::employees.archives')
        ->call('openRename', 'folder', $folder->id)->set('editingName', 'Projects 2026')->call('saveRename')
        ->assertHasNoErrors();
    expect($folder->fresh()->name)->toBe('Projects 2026');

    Livewire::actingAs($editor)->test('hr::employees.archives', ['folder' => $folder])
        ->call('openFolderModal')->set('newFolderName', 'Q3')->call('createFolder')->assertHasNoErrors();
    $sub = Folder::query()->where('name', 'Q3')->sole();
    expect($sub->parent_id)->toBe($folder->id);

    Livewire::actingAs($editor)->test('hr::employees.archives')->call('openShare', $folder->id)->assertSet('showShareModal', true);
    Livewire::actingAs($editor)->test('hr::employees.archives')->call('confirmDelete', 'folder', $folder->id)->assertForbidden();

    // The owner of the parent owns what is inside it too, and deletes.
    expect(app(FolderAccess::class)->role($owner, $sub))->toBe(FolderAccess::OWNER);
    Livewire::actingAs($owner)->test('hr::employees.archives')->call('confirmDelete', 'folder', $folder->id)->assertSet('showDeleteModal', true);
});

test('a subfolder takes its parent\'s access unless it was narrowed', function () {
    $owner = ($this->person)();
    $guest = ($this->person)();
    $folder = ($this->folder)($owner, 'Root');
    $folder->users()->attach($guest->id, ['role' => FolderAccess::VIEWER]);

    $open = ($this->folder)($owner, 'Open', ['parent_id' => $folder->id]);
    $narrowed = ($this->folder)($owner, 'Private', ['parent_id' => $folder->id, 'inherits_access' => false]);

    expect(app(FolderAccess::class)->canView($guest, $open->fresh()))->toBeTrue()
        ->and(app(FolderAccess::class)->canView($guest, $narrowed->fresh()))->toBeFalse();

    Livewire::actingAs($guest)->test('hr::employees.archives', ['folder' => $folder])
        ->assertSee('Open')->assertDontSee('Private');
});

test('roles and groups cannot be given outside the list', function () {
    $owner = ($this->person)();
    $guest = ($this->person)();
    $folder = ($this->folder)($owner, 'Docs');

    Livewire::actingAs($owner)->test('hr::employees.archives')
        ->call('openShare', $folder->id)
        ->set('shareWith', [(string) $guest->id])
        ->set('shareRoles.'.$guest->id, FolderAccess::OWNER)
        ->set('groupType', 'department')
        ->set('groupValue', '999999')
        ->call('addGroupShare')
        ->assertHasErrors('groupValue')
        ->call('saveShare');

    expect($folder->fresh()->users()->whereKey($guest->id)->sole()->pivot->role)->toBe(FolderAccess::VIEWER)
        ->and(FolderGroupShare::query()->count())->toBe(0);
});

test('a folder can be shared with chosen people, each with a role, and no group', function () {
    $owner = ($this->person)();
    $reader = ($this->person)($this->department);
    $writer = ($this->person)();
    $stranger = ($this->person)();
    $folder = ($this->folder)($owner, 'Hand picked');

    Livewire::actingAs($owner)->test('hr::employees.archives')
        ->call('openShare', $folder->id)
        ->set('shareWith', [(string) $reader->id, (string) $writer->id])
        ->set('shareRoles.'.$writer->id, FolderAccess::EDITOR)
        ->assertSeeHtml('data-test="share-people"')
        ->call('saveShare')
        ->assertHasNoErrors();

    expect(FolderGroupShare::query()->count())->toBe(0)
        ->and($folder->fresh()->users()->whereKey($reader->id)->sole()->pivot->role)->toBe(FolderAccess::VIEWER)
        ->and($folder->fresh()->users()->whereKey($writer->id)->sole()->pivot->role)->toBe(FolderAccess::EDITOR);

    ($this->sharedPage)($reader)->assertSee('Hand picked');
    ($this->sharedPage)($stranger)->assertDontSee('Hand picked');
});
