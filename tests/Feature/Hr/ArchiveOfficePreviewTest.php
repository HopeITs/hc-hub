<?php

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Modules\Core\Models\User;
use Modules\Hr\Models\Folder;
use Modules\Hr\Support\Employees\HrMedia;
use Modules\Hr\Support\Settings\HrAccess;
use Spatie\Permission\Models\Permission;

/*
| A Word or Excel file in an archive folder previews as a page of its text
| (ported from hc-hr's office preview): the paragraphs of a .docx, the first
| rows of an .xlsx. The file follows its folder, like every other preview.
*/

function officeZip(string $name, array $parts): UploadedFile
{
    $path = (string) tempnam(sys_get_temp_dir(), 'office');
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::OVERWRITE);

    foreach ($parts as $entry => $contents) {
        $zip->addFromString($entry, $contents);
    }

    $zip->close();

    return UploadedFile::fake()->createWithContent($name, (string) file_get_contents($path));
}

beforeEach(function () {
    Storage::fake('hr');
    HrAccess::flush();

    $this->owner = User::factory()->create();
    $this->stranger = User::factory()->create();

    foreach ([$this->owner, $this->stranger] as $user) {
        $user->givePermissionTo(Permission::findOrCreate('archives.view', 'web'), Permission::findOrCreate('archives.download', 'web'));
    }

    $this->folder = Folder::query()->create(['name' => 'Contracts', 'user_id' => $this->owner->id, 'is_shared' => false, 'inherits_access' => false]);
    $this->store = fn (UploadedFile $file, string $name): int => HrMedia::store($file, HrMedia::FOLDER, $this->folder->id, 'files', [], $name);
});

test('a word file previews as its paragraphs', function () {
    $w = 'xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"';
    $id = ($this->store)(officeZip('leave.docx', [
        'word/document.xml' => "<?xml version=\"1.0\"?><w:document {$w}><w:body><w:p><w:r><w:t>سياسة الإجازات</w:t></w:r></w:p><w:p><w:r><w:t xml:space=\"preserve\">Twenty-one days </w:t></w:r><w:r><w:t>a year.</w:t></w:r></w:p></w:body></w:document>",
    ]), 'leave.docx');

    $this->actingAs($this->owner)->get(route('hr.archives.files.preview', $id))
        ->assertOk()
        ->assertSee('سياسة الإجازات')
        ->assertSee('Twenty-one days a year.')
        ->assertSee(route('hr.archives.files.download', $id));
});

test('an excel file previews as the rows of its first sheet', function () {
    $id = ($this->store)(officeZip('days.xlsx', [
        'xl/sharedStrings.xml' => '<?xml version="1.0"?><sst><si><t>Name</t></si><si><t>Days</t></si><si><t>Rami</t></si></sst>',
        'xl/worksheets/sheet1.xml' => '<?xml version="1.0"?><worksheet><sheetData><row><c t="s"><v>0</v></c><c t="s"><v>1</v></c></row><row><c t="s"><v>2</v></c><c><v>14</v></c></row></sheetData></worksheet>',
    ]), 'days.xlsx');

    $this->actingAs($this->owner)->get(route('hr.archives.files.preview', $id))
        ->assertOk()
        ->assertSeeInOrder(['Name', 'Days', 'Rami', '14']);
});

test('a file that is not a readable zip says so instead of failing', function () {
    $id = ($this->store)(UploadedFile::fake()->createWithContent('broken.docx', 'not a zip'), 'broken.docx');

    $this->actingAs($this->owner)->get(route('hr.archives.files.preview', $id))
        ->assertOk()
        ->assertSee(__('hr_employees.archives.office_preview.unavailable'));
});

test('the preview follows the folder', function () {
    $id = ($this->store)(officeZip('leave.docx', ['word/document.xml' => '<w:document/>']), 'leave.docx');

    $this->actingAs($this->stranger)->get(route('hr.archives.files.preview', $id))->assertForbidden();
});
