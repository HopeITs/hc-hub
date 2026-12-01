<?php

use App\Models\Permission;
use Carbon\CarbonImmutable;
use Illuminate\Http\Testing\File;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Modules\Core\Models\User;
use Modules\Hr\Models\BoardMeeting;
use Modules\Hr\Models\Employee;
use Modules\Hr\Support\Board\BoardAccess;
use Modules\Hr\Support\Board\BoardArchiveImporter;
use Modules\Hr\Support\Board\BoardArchiveReader;
use Modules\Hr\Support\Board\BoardMeetingService;
use Modules\Hr\Support\Calendar\BoardCalendarLayer;

/*
| Minutes of meetings held before the system: uploaded, read for their number
| and date, kept as their original file, shown as held, and the system's own
| meetings numbered on after the last of them.
*/

/** The header of minutes no. 046 as pdftotext gives it back (right-to-left, digits split, marks around words). */
const BOARD_HEADER_046 = "\u{202B}ملخص حضور اجتماع\u{202C}\n"
    ."   \u{202B}التاري خ\u{202A}2026 /11/16:\u{202C}\u{202C}        \u{202B}رقم الاجتماع\u{202A}04 6:\u{202C}\u{202C}\n"
    ."   \u{202B}المكان\u{202A} :\u{202C} المكتب الرئيسي\u{202C}\n"
    ."   \u{202B}المسؤول عن الاجتماع\u{202A} :\u{202C} راما دعبول\u{202C}\n"
    ."   \u{202B}حتى الساعة\u{202A}12.30 :\u{202C}\u{202C}        \u{202B}الهدف من الاجتماع:\u{202C}\n"
    ."   \u{202B}التوقيت\u{202A} :\u{202C} من الساعة\u{202A}11.00 :\u{202C}\u{202C}\n"
    ."   \u{202B}أولاً: عرض الأعمال وإعلان الاستقالة\u{202C}\n"
    ."   حساب Google for Nonprofits لم يُفعّل منذ ثلاثة أشهر.\n";

/** A real Word file holding the text, so it is read the way an uploaded one is. */
function boardDocx(string $name, string $text): File
{
    $path = tempnam(sys_get_temp_dir(), 'docx');
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::OVERWRITE);
    $paragraphs = collect(preg_split('/\R/u', $text))
        ->map(fn ($line) => '<w:p><w:r><w:t xml:space="preserve">'.htmlspecialchars($line, ENT_XML1).'</w:t></w:r></w:p>')->implode('');
    $zip->addFromString('[Content_Types].xml', '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"/>');
    $zip->addFromString('word/document.xml', '<?xml version="1.0"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>'.$paragraphs.'</w:body></w:document>');
    $zip->close();

    $bytes = (string) file_get_contents($path);
    @unlink($path);

    return UploadedFile::fake()->createWithContent($name, $bytes);
}

/** Brings one old meeting in through the importer, as the secretary. */
function boardImport(User $by, int $number, string $date, string $extension = 'docx'): BoardMeeting
{
    $file = $extension === 'pdf'
        ? UploadedFile::fake()->createWithContent("m-$number.pdf", "%PDF-1.4\n%fake\n")
        : boardDocx("m-$number.docx", BOARD_HEADER_046);

    return app(BoardArchiveImporter::class)->import($file, [
        'number' => $number, 'date' => $date, 'from' => '11:00', 'to' => '12:30', 'text' => BOARD_HEADER_046,
    ], $by);
}

beforeEach(function () {
    Storage::fake(BoardArchiveImporter::DISK);
    $this->travelTo(CarbonImmutable::parse('2026-11-26 10:00'));

    $secretary = User::factory()->create(['employee_id' => Employee::factory()->boardMember()]);
    $secretary->givePermissionTo(Permission::findOrCreate(BoardAccess::WRITE, 'web'));

    $this->secretary = $secretary->fresh();
    $this->member = User::factory()->create(['employee_id' => Employee::factory()->boardMember()]);
    $this->outsider = User::factory()->create();
});

test('the reader finds number date times and who led it', function () {
    $found = app(BoardArchiveReader::class)->parse(BOARD_HEADER_046);

    expect($found['number'])->toBe(46)
        ->and($found['date'])->toBe('2026-11-16')
        ->and($found['from'])->toBe('11:00')
        ->and($found['to'])->toBe('12:30')
        ->and($found['led_by'])->toBe('راما دعبول')
        ->and($found['location'])->toBe('المكتب الرئيسي');
});

test('the reader stops each field at the next label on a one paragraph header', function () {
    $found = app(BoardArchiveReader::class)->parse(
        'رقم الاجتماع: 047 التاريخ: 23/11/2026 المسؤول عن الاجتماع: فريدي يوسف التوقيت: من الساعة 11.00 حتى الساعة 12.30 المكان: المكتب الرئيسي الهدف من الاجتماع: مراجعة الخطة',
    );

    expect($found['number'])->toBe(47)
        ->and($found['date'])->toBe('2026-11-23')
        ->and($found['from'])->toBe('11:00')
        ->and($found['to'])->toBe('12:30')
        ->and($found['led_by'])->toBe('فريدي يوسف')
        ->and($found['location'])->toBe('المكتب الرئيسي');
});

test('the reader falls back on the file name and takes day first dates', function () {
    $reader = app(BoardArchiveReader::class);

    expect($reader->parse('نص بلا رقم', 'محضر اجتماع مجلس إدارة -045.pdf')['number'])->toBe(45)
        ->and($reader->parse('التاريخ: 9/11/2026')['date'])->toBe('2026-11-09')
        ->and($reader->parse('التاريخ: 45/13/2026')['date'])->toBeNull();
});

test('the secretary uploads old minutes which become a held meeting with its file and nobody is told', function () {
    Notification::fake();

    $page = Livewire::actingAs($this->secretary)->test('hr::board.archive-import')
        ->set('open', true)
        ->set('files', [boardDocx('محضر اجتماع مجلس إدارة -046.docx', BOARD_HEADER_046)])
        ->assertSet('rows.0.number', '46')
        ->assertSet('rows.0.date', '2026-11-16')
        ->assertSet('rows.0.from', '11:00')
        ->assertSet('rows.0.to', '12:30')
        ->set('rows.0.location', 'المكتب الرئيسي')
        ->call('saveRow', 0)
        ->assertHasNoErrors();

    $meeting = BoardMeeting::query()->firstOrFail();

    expect($meeting->number)->toBe(46)
        ->and($meeting->isArchive())->toBeTrue()
        ->and($meeting->starts_at->format('Y-m-d H:i'))->toBe('2026-11-16 11:00')
        ->and($meeting->ends_at->format('H:i'))->toBe('12:30')
        ->and($meeting->published_at)->not->toBeNull()
        ->and((string) $meeting->archive_text)->toContain('Google for Nonprofits')
        ->and($meeting->attendees()->count())->toBe(0);
    Storage::disk(BoardArchiveImporter::DISK)->assertExists($meeting->archive_path);
    Notification::assertNothingSent();
    $page->assertSet('rows', []);
});

test('the system numbers its meetings on after the last held one', function () {
    boardImport($this->secretary, 46, '2026-11-16');
    boardImport($this->secretary, 45, '2026-11-09');

    $service = app(BoardMeetingService::class);

    expect($service->schedule(['starts_at' => CarbonImmutable::parse('2026-12-03 12:00')], notify: false)->number)->toBe(47)
        ->and($service->schedule(['starts_at' => CarbonImmutable::parse('2026-12-10 12:00')], notify: false)->number)->toBe(48);
});

test('an archive upload already in review is refused after the first system meeting is scheduled', function () {
    $page = Livewire::actingAs($this->secretary)->test('hr::board.archive-import')
        ->set('open', true)
        ->set('files', [boardDocx('minutes-046.docx', BOARD_HEADER_046)]);
    $meeting = app(BoardMeetingService::class)->schedule([
        'starts_at' => CarbonImmutable::parse('2026-12-03 12:00'),
    ], notify: false);

    $page->call('saveAll')
        ->assertHasErrors('archive')
        ->assertSee(__('hr_board.archive.closed'))
        ->assertDontSee(__('hr_board.archive.open'));

    expect($meeting->fresh()->number)->toBe(1)
        ->and(Storage::disk(BoardArchiveImporter::DISK)->allFiles(BoardArchiveImporter::DIR))->toBe([]);
    $this->assertDatabaseCount('board_meetings', 1);
});

test('a number already in the archive or a future date is refused', function () {
    boardImport($this->secretary, 46, '2026-11-16');

    Livewire::actingAs($this->secretary)->test('hr::board.archive-import')
        ->set('files', [boardDocx('a.docx', 'رقم الاجتماع: 46 التاريخ: 16/11/2026')])
        ->call('saveRow', 0)->assertHasErrors('rows.0.number');

    Livewire::actingAs($this->secretary)->test('hr::board.archive-import')
        ->set('files', [boardDocx('b.docx', 'رقم الاجتماع: 47 التاريخ: 16/12/2026')])
        ->call('saveRow', 0)->assertHasErrors('rows.0.date');

    expect(BoardMeeting::query()->count())->toBe(1);
});

test('only the secretary uploads', function () {
    Livewire::actingAs($this->member)->test('hr::board.archive-import')->assertForbidden();

    Livewire::actingAs($this->secretary)->test('hr::board.index')->assertSeeLivewire('hr::board.archive-import');
    Livewire::actingAs($this->member)->test('hr::board.index')->assertDontSeeLivewire('hr::board.archive-import');
});

test('the board reads the original file and nobody else does', function () {
    $meeting = boardImport($this->secretary, 46, '2026-11-16', 'pdf');

    Livewire::actingAs($this->member)->test('hr::board.show', ['meeting' => $meeting])
        ->assertSee('data-testid="board-archive"', false)
        ->assertSee(route('hr.board.meetings.archive', $meeting), false)
        ->assertDontSee('data-testid="board-reopen"', false);

    $this->actingAs($this->member)->get(route('hr.board.meetings.archive', $meeting))
        ->assertOk()->assertHeader('content-type', 'application/pdf');
    $this->actingAs($this->member)->get(route('hr.board.meetings.print', $meeting))
        ->assertRedirect(route('hr.board.meetings.archive', ['meeting' => $meeting->id]));
    $this->actingAs($this->outsider)->get(route('hr.board.meetings.archive', $meeting))->assertForbidden();
});

test('it shows as held on the calendar in the list and in the search', function () {
    $meeting = boardImport($this->secretary, 46, '2026-11-16');

    $titles = collect(app(BoardCalendarLayer::class)->between(
        $this->member, CarbonImmutable::parse('2026-11-01'), CarbonImmutable::parse('2026-11-30 23:59'),
    ))->flatten(1)->pluck('title')->all();

    expect($titles)->toBe([__('hr_board.meeting-number', ['number' => 46]).' · '.__('hr_board.status.held')]);

    $list = Livewire::actingAs($this->member)->test('hr::board.index')->assertSee(__('hr_board.archive.badge'));

    expect($list->set('search', 'Nonprofits')->viewData('found')->pluck('id')->all())->toBe([$meeting->id]);
});

test('a wrong upload is removed with its file by the secretary only', function () {
    $meeting = boardImport($this->secretary, 46, '2026-11-16');
    $path = $meeting->archive_path;
    $systemMeeting = app(BoardMeetingService::class)->schedule([
        'starts_at' => CarbonImmutable::parse('2026-12-03 12:00'),
    ], notify: false);

    Livewire::actingAs($this->member)->test('hr::board.show', ['meeting' => $meeting])->call('removeArchive')->assertForbidden();

    Livewire::actingAs($this->secretary)->test('hr::board.show', ['meeting' => $meeting])->call('removeArchive')
        ->assertRedirect(route('hr.board.meetings.index'));

    expect(BoardMeeting::query()->find($meeting->id))->toBeNull()
        ->and($systemMeeting->fresh()->number)->toBe(47);
    Storage::disk(BoardArchiveImporter::DISK)->assertMissing($path);
});
