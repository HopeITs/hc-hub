<?php

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Modules\Core\Models\User;
use Modules\Hr\Actions\Employees\ManageArchive;
use Modules\Hr\Models\PolicyDocument;
use Modules\Hr\Support\Employees\HrMedia;
use Modules\Hr\Support\Policies\PolicyFolder;
use Modules\Hr\Support\Settings\HrAccess;
use Spatie\Permission\Models\Permission;

/*
| A text file is a policy like a Word file; a policy whose file could not be
| read is replaced or removed in place, by HR only. Text files go through the
| action: the hub-wide Livewire upload rules (App\Enums\FileType) do not take
| .txt yet.
*/

beforeEach(function () {
    Storage::fake('hr');
    HrAccess::flush();

    $this->hr = User::factory()->role('HR-SYR')->create();
    foreach (['employees.update', 'archives.view', 'archives.create', 'archives.download'] as $permission) {
        $this->hr->givePermissionTo(Permission::findOrCreate($permission, 'web'));
    }
    $this->hr = $this->hr->fresh();

    $this->employee = User::factory()->create();
    foreach (['archives.view', 'archives.download'] as $permission) {
        $this->employee->givePermissionTo(Permission::findOrCreate($permission, 'web'));
    }
    $this->employee = $this->employee->fresh();

    $this->uploadTxt = function (string $name): PolicyDocument {
        app(ManageArchive::class)->upload($this->hr, app(PolicyFolder::class)->library(), [UploadedFile::fake()->createWithContent($name, "First version of the policy.\n")]);

        return PolicyDocument::query()->latest('id')->firstOrFail();
    };

    $this->failed = function (): PolicyDocument {
        $document = ($this->uploadTxt)('Leave.txt');
        $document->forceFill(['read_status' => PolicyDocument::FAILED, 'read_error' => 'unreadable'])->save();

        return $document;
    };
});

test('a text file is a policy, shown in the folder and downloaded by everyone', function () {
    $document = ($this->uploadTxt)('Policy Travel.txt');
    $media = HrMedia::find($document->media_id);

    expect($document->read_status)->toBe(PolicyDocument::READY)
        ->and($document->title)->toBe('Policy Travel')
        ->and($document->content)->toContain('First version')
        ->and(HrMedia::extension($media))->toBe('txt');

    Livewire::actingAs($this->hr)->test('hr::employees.archives', ['folder' => app(PolicyFolder::class)->library()])
        ->assertSee('Policy Travel');

    $this->actingAs($this->hr)->get(route('hr.archives.files.download', $media->id))->assertOk();
    $this->actingAs($this->employee)->get(route('hr.archives.files.download', $media->id))->assertOk();
});

test('a binary file named txt is refused', function () {
    expect(fn () => app(ManageArchive::class)->upload($this->hr, app(PolicyFolder::class)->library(), [UploadedFile::fake()->createWithContent('bad.txt', "abc\0def")]))
        ->toThrow(ValidationException::class);

    expect(PolicyDocument::query()->count())->toBe(0);
});

test('a failed policy can be replaced in place and read again', function () {
    $document = ($this->failed)();
    $oldMedia = $document->media_id;

    Livewire::actingAs($this->hr)->test('hr::policies.index')
        ->assertSeeHtml('data-test="policy-replace-'.$document->id.'"')
        ->assertSeeHtml('data-test="policy-remove-'.$document->id.'"')
        ->call('startReplace', $document->id)
        ->assertSee('Leave');

    app(ManageArchive::class)->replacePolicyFile($this->hr, app(PolicyFolder::class)->library(), $oldMedia, UploadedFile::fake()->createWithContent('Leave v2.txt', 'Second version of the leave policy.'));

    $document->refresh();
    expect(PolicyDocument::query()->count())->toBe(1)
        ->and($document->media_id)->not->toBe($oldMedia)
        ->and(HrMedia::find($oldMedia))->toBeNull()
        ->and($document->read_status)->toBe(PolicyDocument::READY)
        ->and($document->content)->toContain('Second version');
});

test('a failed replacement keeps the existing policy and its file', function () {
    $document = ($this->failed)();
    $media = $document->media_id;

    Livewire::actingAs($this->hr)->test('hr::policies.index')
        ->call('startReplace', $document->id)
        ->set('replacement', UploadedFile::fake()->create('pic.png', 5))
        ->assertHasErrors('replacement');

    expect($document->fresh()->media_id)->toBe($media)
        ->and(HrMedia::find($media))->not->toBeNull();
});

test('a failed policy can be deleted from the page with its file', function () {
    $document = ($this->failed)();
    $media = $document->media_id;

    Livewire::actingAs($this->hr)->test('hr::policies.index')->call('remove', $document->id);

    expect(PolicyDocument::query()->count())->toBe(0)
        ->and(HrMedia::find($media))->toBeNull();
});

test('others cannot manage policies', function () {
    $document = ($this->uploadTxt)('Leave.txt');

    Livewire::actingAs($this->employee)->test('hr::policies.index')->assertForbidden();

    expect(PolicyFolder::canManage($this->employee))->toBeFalse()
        ->and(PolicyDocument::query()->whereKey($document->id)->exists())->toBeTrue();
});
