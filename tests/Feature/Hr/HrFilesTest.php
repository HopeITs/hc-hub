<?php

use App\Models\Media;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Modules\Core\Models\User;
use Modules\Hr\Support\Employees\HrMedia;
use Modules\Hr\Support\Files\HrFiles;

/*
| HR's files are kept encrypted in the hub's file store (D8): new uploads never
| reach the HR disk in the clear, files not yet copied are still read from
| there, and switching filesystems.hr_files_encrypted off is the way back.
*/

beforeEach(function () {
    Storage::fake('hr');
    Storage::fake('local');
    $this->employee = insertHrEmployee();
    $this->actingAs(User::factory()->create());
});

test('an upload is stored encrypted only, and reads back as the original', function () {
    $id = HrMedia::store(UploadedFile::fake()->createWithContent('passport.pdf', '%PDF-1.4 passport'), HrMedia::EMPLOYEE, $this->employee, 'attachments');
    $row = HrMedia::find($id);
    $copy = Media::query()->where('hr_media_id', $id)->sole();

    expect(Storage::disk('hr')->allFiles())->toBe([])
        ->and($copy->isEncrypted())->toBeTrue()
        ->and($copy->mediable_type)->toBe('employee')
        ->and(Storage::disk('local')->get($copy->path))->not->toContain('passport')
        ->and(HrFiles::contents($row))->toBe('%PDF-1.4 passport');
});

test('a file not yet copied is still read from the HR disk', function () {
    $id = insertHrAvatar($this->employee, 'sami.png');
    Storage::disk('hr')->put("public/{$id}/sami.png", 'old-photo');

    expect(HrFiles::contents(HrMedia::find($id)))->toBe('old-photo')
        ->and(HrFiles::exists(HrMedia::find($id)))->toBeTrue();
});

test('switched off, uploads go to the HR disk again and a file stored encrypted stays readable', function () {
    $encrypted = HrMedia::store(UploadedFile::fake()->createWithContent('before.pdf', 'stored-encrypted'), HrMedia::EMPLOYEE, $this->employee, 'attachments');

    config(['filesystems.hr_files_encrypted' => false]);
    $plain = HrMedia::store(UploadedFile::fake()->createWithContent('after.pdf', 'stored-plain'), HrMedia::EMPLOYEE, $this->employee, 'attachments');

    expect(Media::query()->where('hr_media_id', $plain)->exists())->toBeFalse()
        ->and(Storage::disk('hr')->get(HrMedia::path(HrMedia::find($plain))))->toBe('stored-plain')
        ->and(HrFiles::contents(HrMedia::find($encrypted)))->toBe('stored-encrypted');
});

test('a file whose type has no place in the store is kept on the HR disk, never lost', function () {
    $id = HrMedia::store(UploadedFile::fake()->createWithContent('notes.svg', '<svg/>'), HrMedia::EMPLOYEE, $this->employee, 'attachments');

    expect(Media::query()->where('hr_media_id', $id)->exists())->toBeFalse()
        ->and(HrFiles::contents(HrMedia::find($id)))->toBe('<svg/>');
});

test('deleting a file removes its encrypted copy with its row', function () {
    $id = HrMedia::store(UploadedFile::fake()->createWithContent('old.pdf', 'gone-soon'), HrMedia::EMPLOYEE, $this->employee, 'attachments');
    $path = Media::query()->where('hr_media_id', $id)->value('path');

    HrMedia::delete($id);

    expect(DB::table('hr_media')->where('id', $id)->exists())->toBeFalse()
        ->and(Media::query()->where('hr_media_id', $id)->exists())->toBeFalse()
        ->and(Storage::disk('local')->exists($path))->toBeFalse();
});

test('a reader that needs a path gets a decrypted temporary file that is removed afterwards', function () {
    $id = HrMedia::store(UploadedFile::fake()->createWithContent('policy.txt', 'policy text'), HrMedia::FOLDER, 1, 'archived_files');

    $seen = HrFiles::withLocalPath(HrMedia::find($id), fn (string $path): array => [$path, file_get_contents($path)]);

    expect($seen[1])->toBe('policy text')
        ->and(file_exists($seen[0]))->toBeFalse();
});

test('an employee photo stored encrypted is served to a signed-in user', function () {
    $id = HrMedia::store(UploadedFile::fake()->createWithContent('face.png', 'not-a-real-png'), HrMedia::EMPLOYEE, $this->employee, 'avatar');
    DB::table('hr_media')->where('id', $id)->update(['mime_type' => 'image/png']);
    cache()->memo()->flush();

    $response = $this->get(route('employees.avatar', ['employee' => $this->employee]))->assertOk();

    expect(Storage::disk('hr')->allFiles())->toBe([])
        ->and($response->streamedContent())->toBe('not-a-real-png');
});

test('the copy command takes the signed timesheets and amendments the old tables lacked', function () {
    foreach (['App\Models\AttendanceMonth' => 'march.pdf', 'App\Models\ContractAmendment' => 'signed.pdf'] as $type => $fileName) {
        $id = insertHrAvatar($this->employee, $fileName, 'local');
        DB::table('hr_media')->where('id', $id)->update(['model_type' => $type, 'collection_name' => 'signed']);
        Storage::disk('hr')->put("private/{$id}/{$fileName}", 'signed-bytes');
    }

    $this->artisan('hub:move-hr-media', ['--copy' => true, '--uploaded-by' => (string) auth()->id()])->assertSuccessful();

    expect(Media::query()->pluck('mediable_type')->sort()->values()->all())->toBe(['attendance_month', 'contract_amendment'])
        ->and(Media::query()->pluck('collection')->map->value->sort()->values()->all())->toBe(['signed_amendment', 'signed_timesheet']);
});
