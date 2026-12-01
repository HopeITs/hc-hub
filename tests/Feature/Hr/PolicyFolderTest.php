<?php

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Modules\Core\Models\User;
use Modules\Hr\Models\Employee;
use Modules\Hr\Models\Folder;
use Modules\Hr\Models\PolicyDocument;
use Modules\Hr\Support\Employees\FolderAccess;
use Modules\Hr\Support\Employees\HrMedia;
use Modules\Hr\Support\Journeys\PolicyAcknowledgements;
use Modules\Hr\Support\Policies\DocxMarkdown;
use Modules\Hr\Support\Policies\PolicyFolder;
use Modules\Hr\Support\Policies\PolicyLibrary;
use Modules\Hr\Support\Settings\HrAccess;
use Spatie\Permission\Models\Permission;

/*
| Policies live in the policy library folder: a PDF, Word or text file put
| there is a policy, read into Markdown and shown as a formatted page in its
| own language's direction; replacing the file is a new version everyone who
| agreed is asked to agree to again.
*/

/** A real .docx: a title, a heading by style name, numbered clauses, bold, a table and a line that looks like a list. */
function policyDocxPath(string $extra = ''): string
{
    $w = 'xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"';
    $p = fn (string $text, string $ppr = '', string $rpr = ''): string => "<w:p><w:pPr>{$ppr}</w:pPr><w:r><w:rPr>{$rpr}</w:rPr><w:t xml:space=\"preserve\">{$text}</w:t></w:r></w:p>";
    $numbered = '<w:numPr><w:ilvl w:val="0"/><w:numId w:val="1"/></w:numPr>';

    $body = $p('سياسة الإجازات', '<w:pStyle w:val="a3"/>')
        .$p('المادة الأولى: الإجازة السنوية', '<w:pStyle w:val="1"/>')
        .'<w:p><w:r><w:t xml:space="preserve">يستحق الموظف </w:t></w:r><w:r><w:rPr><w:b/></w:rPr><w:t>واحداً وعشرين يوماً</w:t></w:r><w:r><w:t xml:space="preserve"> في السنة.</w:t></w:r></w:p>'
        .$p('تُطلب الإجازة عبر النظام.', $numbered)
        .$p('يوافق عليها المدير المباشر.', $numbered)
        .'<w:tbl><w:tr><w:tc>'.$p('النوع').'</w:tc><w:tc>'.$p('المدة').'</w:tc></w:tr><w:tr><w:tc>'.$p('مرضية').'</w:tc><w:tc>'.$p('10 أيام').'</w:tc></w:tr></w:tbl>'
        .$p('1. سطر يبدو قائمة لكنه فقرة')
        .$extra;

    $styles = "<w:styles {$w}><w:style w:type=\"paragraph\" w:styleId=\"a3\"><w:name w:val=\"Title\"/></w:style><w:style w:type=\"paragraph\" w:styleId=\"1\"><w:name w:val=\"heading 1\"/></w:style></w:styles>";
    $numbering = "<w:numbering {$w}><w:abstractNum w:abstractNumId=\"0\"><w:lvl w:ilvl=\"0\"><w:numFmt w:val=\"decimal\"/></w:lvl></w:abstractNum><w:num w:numId=\"1\"><w:abstractNumId w:val=\"0\"/></w:num></w:numbering>";

    $path = (string) tempnam(sys_get_temp_dir(), 'docx');
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::OVERWRITE);
    $zip->addFromString('[Content_Types].xml', '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"/>');
    $zip->addFromString('word/document.xml', "<?xml version=\"1.0\" encoding=\"UTF-8\"?><w:document {$w}><w:body>{$body}</w:body></w:document>");
    $zip->addFromString('word/styles.xml', "<?xml version=\"1.0\" encoding=\"UTF-8\"?>{$styles}");
    $zip->addFromString('word/numbering.xml', "<?xml version=\"1.0\" encoding=\"UTF-8\"?>{$numbering}");
    $zip->close();

    return $path;
}

function policyDocx(string $name = 'سياسة الإجازات.docx', string $extra = ''): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, (string) file_get_contents(policyDocxPath($extra)))
        ->mimeType('application/vnd.openxmlformats-officedocument.wordprocessingml.document');
}

beforeEach(function () {
    Storage::fake('hr');
    HrAccess::flush();

    $this->hr = User::factory()->role('HR-SYR')->create();
    foreach (['employees.update', 'archives.view', 'archives.create', 'archives.download'] as $permission) {
        $this->hr->givePermissionTo(Permission::findOrCreate($permission, 'web'));
    }
    $this->hr = $this->hr->fresh();

    $this->employee = User::factory()->create(['employee_id' => Employee::factory()->create(['is_active' => true])->id]);
    foreach (['archives.view', 'archives.download'] as $permission) {
        $this->employee->givePermissionTo(Permission::findOrCreate($permission, 'web'));
    }
    $this->employee = $this->employee->fresh();

    $this->library = fn (): Folder => app(PolicyFolder::class)->library();

    $this->upload = function (UploadedFile $file): PolicyDocument {
        Livewire::actingAs($this->hr)->test('hr::employees.archives', ['folder' => ($this->library)()])
            ->set('uploads', [$file])
            ->assertHasNoErrors();

        return PolicyDocument::query()->latest('id')->firstOrFail();
    };
});

test('word structure becomes markdown', function () {
    $markdown = app(DocxMarkdown::class)->convert(policyDocxPath());

    expect($markdown)
        ->toContain("# سياسة الإجازات\n")
        ->toContain('# المادة الأولى: الإجازة السنوية')
        ->toContain('يستحق الموظف **واحداً وعشرين يوماً** في السنة.')
        ->toContain("1. تُطلب الإجازة عبر النظام.\n2. يوافق عليها المدير المباشر.")
        ->toContain("| النوع | المدة |\n| --- | --- |\n| مرضية | 10 أيام |")
        ->toContain('1\\. سطر يبدو قائمة لكنه فقرة');
});

test('a word file put in the folder becomes a policy shown as a formatted rtl page', function () {
    $document = ($this->upload)(policyDocx());

    expect($document)
        ->title->toBe('سياسة الإجازات')
        ->read_status->toBe(PolicyDocument::READY)
        ->source_modified_at->not->toBeNull()
        ->and($document->direction())->toBe('rtl');

    Livewire::actingAs($this->employee)->withQueryParams(['q' => 'الإجازة'])->test('hr::policies.show', ['document' => $document->id])
        ->assertSeeHtml('dir="rtl"')
        ->assertSeeHtml('<strong>واحداً وعشرين يوماً</strong>')
        ->assertSeeHtml('<ol>')
        ->assertSeeHtml('<table>')
        ->assertSeeHtml('<mark class="policy-mark">')
        ->assertSeeHtml(route('hr.archives.files.download', $document->media_id))
        ->assertDontSeeHtml('data-test="policy-agree"')
        ->assertDontSeeHtml('data-test="policy-manage"');

    $this->actingAs($this->employee)->get(route('hr.policies.show', $document->id))->assertOk()->assertSee('dir="rtl"', false);
    $this->actingAs($this->employee)->get(route('hr.archives.files.download', $document->media_id))->assertOk();

    expect(app(PolicyLibrary::class)->search('مرضية')[0]['id'])->toBe($document->id);
});

test('every employee reads the library but only hr changes it, and it is never deleted or shared', function () {
    ($this->upload)(policyDocx());
    $library = ($this->library)();
    $access = app(FolderAccess::class);

    expect($access->role($this->employee, $library))->toBe(FolderAccess::VIEWER)
        ->and($access->role($this->hr, $library))->toBe(FolderAccess::OWNER);

    Livewire::actingAs($this->employee)->test('hr::employees.archives', ['folder' => $library])
        ->assertSeeHtml('data-test="policy-folder-banner"')
        ->set('uploads', [policyDocx('another.docx')])
        ->assertForbidden();

    Livewire::actingAs($this->hr)->test('hr::employees.archives')
        ->call('confirmDelete', 'folder', $library->id)
        ->call('deleteConfirmed')
        ->assertForbidden();
    Livewire::actingAs($this->hr)->test('hr::employees.archives')
        ->call('openShare', $library->id)
        ->assertForbidden();

    expect($library->fresh())->not->toBeNull()
        ->and(PolicyDocument::query()->count())->toBe(1);
});

test('replacing the file is a new version everyone who agreed agrees to again', function () {
    $document = ($this->upload)(policyDocx());
    $document->forceFill(['required_for_onboarding' => true])->save();
    $oldMedia = $document->media_id;
    $employee = Employee::query()->findOrFail($this->employee->employee_id);

    $acknowledgements = app(PolicyAcknowledgements::class);
    expect($acknowledgements->acknowledge($employee, $document))->toBeTrue()
        ->and($acknowledgements->standing($employee, $document))->toBe('agreed');

    $this->travel(1)->minute();

    Livewire::actingAs($this->hr)->test('hr::policies.index')
        ->call('startReplace', $document->id)
        ->assertSeeHtml('data-test="policy-replace"')
        ->set('replacement', policyDocx('سياسة الإجازات 2026.docx', '<w:p><w:r><w:t>المادة الثانية: الإجازة الأبوية</w:t></w:r></w:p>'))
        ->assertHasNoErrors()
        ->assertSet('replacingId', null);

    $document->refresh();
    expect(PolicyDocument::query()->count())->toBe(1)
        ->and($document->media_id)->not->toBe($oldMedia)
        ->and(HrMedia::find($oldMedia))->toBeNull()
        ->and($document->content)->toContain('الإجازة الأبوية')
        ->and($document->title)->toBe('سياسة الإجازات 2026')
        ->and($acknowledgements->standing($employee, $document))->toBe('outdated')
        ->and($acknowledgements->outdatedFor($employee)->all())->toBe([$document->id]);

    Livewire::actingAs($this->employee)->test('hr::policies.show', ['document' => $document->id])
        ->assertSeeHtml('data-test="policy-agreement"')
        ->call('agree');

    expect($acknowledgements->standing($employee, $document))->toBe('agreed');
});

test('renaming or deleting the file renames or deletes the policy', function () {
    $document = ($this->upload)(policyDocx());

    $page = Livewire::actingAs($this->hr)->test('hr::employees.archives', ['folder' => ($this->library)()])
        ->call('openRename', 'file', $document->media_id)
        ->set('editingName', 'سياسة الإجازات المعدّلة')
        ->call('saveRename')
        ->assertHasNoErrors();

    expect($document->fresh()->title)->toBe('سياسة الإجازات المعدّلة');

    $page->call('confirmDelete', 'file', $document->media_id)->call('deleteConfirmed');

    expect(PolicyDocument::query()->count())->toBe(0);
});

test('files in other folders are not policies', function () {
    $other = Folder::query()->forceCreate(['name' => 'Mine', 'user_id' => $this->hr->id]);

    Livewire::actingAs($this->hr)->test('hr::employees.archives', ['folder' => $other])
        ->set('uploads', [policyDocx('notes.docx')])
        ->assertHasNoErrors();

    expect(PolicyDocument::query()->count())->toBe(0);
});

test('a pdf that cannot be read tells hr why and shows to no one', function () {
    $document = ($this->upload)(UploadedFile::fake()->createWithContent('Travel policy.pdf', '%PDF-1.7')->mimeType('application/pdf'));

    expect($document)
        ->read_status->toBe(PolicyDocument::FAILED)
        ->read_error->toBe('unavailable');

    Livewire::actingAs($this->hr)->test('hr::policies.index')
        ->assertSeeHtml('data-test="policies-unfinished"')
        ->assertSee(__('hr_policies.error.unavailable'));
    Livewire::actingAs($this->employee)->test('hr::policies.index')->assertForbidden();
    $this->actingAs($this->employee)->get(route('hr.policies.index'))->assertForbidden();
    $this->actingAs($this->employee)->get(route('hr.policies.show', $document->id))->assertNotFound();
});

test('hr adds replaces and removes policies on the policies page', function () {
    $page = Livewire::actingAs($this->hr)->test('hr::policies.index')
        ->assertSeeHtml('data-test="policies-upload"')
        ->assertSeeHtml(route('hr.onboarding.required-policies'))
        ->set('newPolicy', policyDocx())
        ->assertHasNoErrors();

    $document = PolicyDocument::query()->firstOrFail();
    expect($document->title)->toBe('سياسة الإجازات')
        ->and($document->read_status)->toBe(PolicyDocument::READY)
        ->and((int) HrMedia::find($document->media_id)->model_id)->toBe(($this->library)()->id);

    $page->call('startReplace', $document->id)->set('replacement', policyDocx())->assertHasNoErrors();
    expect(PolicyDocument::query()->count())->toBe(1);

    $mediaId = $document->fresh()->media_id;
    $page->call('remove', $document->id);

    expect(PolicyDocument::query()->count())->toBe(0)
        ->and(HrMedia::find($mediaId))->toBeNull();
});

test('the policies page refuses other file types', function () {
    Livewire::actingAs($this->hr)->test('hr::policies.index')
        ->set('newPolicy', UploadedFile::fake()->create('pic.png', 5))
        ->assertHasErrors('newPolicy');

    expect(PolicyDocument::query()->count())->toBe(0);
});

test('a text-only policy reads with headings, and indented lines are not code', function () {
    $old = PolicyDocument::query()->create(['title' => 'Old policy', 'content' => "## Travel\nReceipts are required.", 'read_status' => PolicyDocument::READY]);

    Livewire::actingAs($this->employee)->test('hr::policies.show', ['document' => $old->id])
        ->assertSeeHtml('<h2>Travel</h2>')
        ->assertSeeHtml('dir="ltr"')
        ->assertDontSeeHtml('data-test="policy-download"');

    $indented = PolicyDocument::query()->create(['title' => 'X', 'read_status' => PolicyDocument::READY, 'content' => "جمع المعلومات:\n\tما يتم جمعه من المتطوع يكون متناسباً.\n    يتم توضيح الهدف من جمع المعلومات.\n\n1. بند\n   - بند فرعي\n\n```\nليس شيفرة\n```"]);

    Livewire::actingAs($this->employee)->test('hr::policies.show', ['document' => $indented->id])
        ->assertDontSeeHtml('<pre>')
        ->assertDontSeeHtml('<code>')
        ->assertSee('ما يتم جمعه من المتطوع يكون متناسباً.')
        ->assertSeeHtml('<ul>');
});

test('html in a policy is shown as text', function () {
    $document = PolicyDocument::query()->create(['title' => 'X', 'read_status' => PolicyDocument::READY, 'content' => "<script>alert(1)</script>\n[link](javascript:alert(1))"]);

    Livewire::actingAs($this->employee)->test('hr::policies.show', ['document' => $document->id])
        ->assertDontSeeHtml('<script>alert(1)</script>')
        ->assertDontSeeHtml('href="javascript:');
});
