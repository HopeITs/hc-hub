<?php

use App\Models\Activity;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\PendingCommand;
use Modules\Core\Models\City;
use Modules\Core\Models\Program;
use Modules\MediaRequests\Enums\MediaRequestStatus as Status;
use Modules\MediaRequests\Events\MediaRequestStepTaken;
use Modules\MediaRequests\Models\MediaRequest;

/*
| media-requests:import-sheet (M13): the old Google sheet, exported as CSV,
| brought in as history, matched to existing hub people, programs and cities.
| The fixture (tests/Fixtures/MediaRequests/sheet.csv, UTF-8 with BOM) holds
| nine rows: five import, one publishing row, one old open request, one
| dropped name and one requester HR does not know.
*/

const SHEET = __DIR__.'/../../Fixtures/MediaRequests/sheet.csv';
const SHEET_MAP = __DIR__.'/../../Fixtures/MediaRequests/sheet-map.json';

beforeEach(function (): void {
    $this->travelTo('2026-03-01 12:00:00');

    Activity::withoutRecording(function (): void {
        $cities = collect(['SYR', 'ALP', 'HMS', 'DMS'])->mapWithKeys(fn (string $slug): array => [$slug => City::factory()->create(['slug' => $slug])->id]);
        $this->programs = collect(['SZ', 'ITP', 'HC'])->mapWithKeys(fn (string $slug): array => [$slug => Program::factory()->create(['slug' => $slug])->id]);
        $this->cities = $cities;

        $this->people = [
            'angela' => insertHrEmployee($cities['HMS'], 'Angela', 'Samin', 'أنجيلا', 'سامين'),
            'toni' => insertHrEmployee($cities['HMS'], 'Antoine', 'Azar', 'طوني', 'عازار'),
            'lana' => insertHrEmployee($cities['SYR'], 'Lana', 'Abdo', 'لانا', 'عبدو'),
            'sami' => insertHrEmployee($cities['DMS'], 'Sami', 'Haddad', 'سامي', 'حداد'),
            'hekmat' => insertHrEmployee($cities['ALP'], 'Hekmat', 'Jouby', 'حكمت', 'جوبي'),
            'mirvat' => insertHrEmployee($cities['HMS'], 'Mirvat', 'Dham', 'ميرفت', 'دهام'),
            'george' => insertHrEmployee($cities['DMS'], 'George', 'Alhorani', 'جورج', 'الحوراني'),
        ];
        insertHrUser($this->people['hekmat'], 'hekmat@hcsyria.org');
    });
});

afterEach(function (): void {
    @unlink(storage_path('app/private/sheet-publishing.csv'));
});

function importSheet(array $options = []): PendingCommand
{
    return test()->artisan('media-requests:import-sheet', ['file' => SHEET, '--map' => SHEET_MAP] + $options);
}

it('brings the sheet in as history matched to hub records', function (): void {
    importSheet()->assertSuccessful();

    expect(MediaRequest::query()->whereNotNull('imported_from')->count())->toBe(5);

    $courses = MediaRequest::query()->where('title', 'Courses')->sole();
    expect($courses)
        ->imported_from->toBe('sheet:2')
        ->reference->toBe('MR-001-26-0001')
        ->status->toBe(Status::Delivered)
        ->requester_id->toBe($this->people['angela'])
        ->assignee_id->toBe($this->people['hekmat'])
        ->program_id->toBe($this->programs['SZ'])
        ->city_id->toBe($this->cities['HMS'])
        ->priority->toBe('high')
        ->and($courses->created_at->setTimezone('Asia/Damascus')->format('Y-m-d H:i'))->toBe('2026-01-16 09:21')
        ->and($courses->needed_by->toDateString())->toBe('2026-01-19')
        ->and($courses->delivered_at)->not->toBeNull();

    $shoot = MediaRequest::query()->where('title', 'Opening')->sole();
    expect([$shoot->service, $shoot->type, $shoot->reference, $shoot->status, $shoot->requester_id])
        ->toBe(['002', 'shoot', 'MR-002-26-0001', Status::Delivered, $this->people['angela']]);

    expect(MediaRequest::query()->where('title', 'Flyer')->sole())
        ->status->toBe(Status::Rejected)
        ->requester_id->toBe($this->people['toni']);

    expect(MediaRequest::query()->where('title', 'New open')->sole())
        ->status->toBe(Status::InProgress)
        ->assignee_id->toBe($this->people['george'])
        ->delivered_at->toBeNull();

    expect(MediaRequest::query()->whereIn('title', ['Page', 'Old open', 'Junk', 'Stranger'])->exists())->toBeFalse();
    expect(storage_path('app/private/sheet-publishing.csv'))->toBeFile();
});

it('matches Arabic names written with marks and extra spaces, through the BOM', function (): void {
    importSheet()->assertSuccessful();

    expect(MediaRequest::query()->where('title', 'شعار المركز')->sole())
        ->requester_id->toBe($this->people['sami'])
        ->imported_from->toBe('sheet:10');
});

it('joins names written several ways only through the map', function (): void {
    $this->artisan('media-requests:import-sheet', ['file' => SHEET, '--map' => SHEET_MAP])->assertSuccessful();
    expect(MediaRequest::query()->where('requester_id', $this->people['angela'])->count())->toBe(2);

    MediaRequest::query()->forceDelete();
    $emptyMap = tempnam(sys_get_temp_dir(), 'map');
    file_put_contents($emptyMap, '{}');

    $this->artisan('media-requests:import-sheet', ['file' => SHEET, '--map' => $emptyMap])
        ->expectsOutputToContain('ANGELLA')
        ->expectsOutputToContain('Toni')
        ->assertSuccessful();

    expect(MediaRequest::query()->where('requester_id', $this->people['angela'])->pluck('title')->all())->toBe(['Courses'])
        ->and(MediaRequest::query()->where('title', 'Flyer')->exists())->toBeFalse();

    @unlink($emptyMap);
});

it('keeps recent open requests open and leaves older ones out', function (): void {
    importSheet(['--open-days' => 120])->assertSuccessful();

    expect(MediaRequest::query()->where('title', 'Old open')->sole()->status)->toBe(Status::InProgress)
        ->and(MediaRequest::query()->where('title', 'New open')->sole()->status)->toBe(Status::InProgress);
});

it('skips a row whose requester is not in HR and reports it', function (): void {
    importSheet()
        ->expectsOutputToContain('Requesters not found (rows skipped): 1')
        ->expectsOutputToContain('Nobody Known')
        ->assertSuccessful();

    expect(MediaRequest::query()->where('title', 'Stranger')->exists())->toBeFalse();
});

it('leaves an unknown officer, program or city empty and lists it', function (): void {
    importSheet()
        ->expectsOutputToContain('Ghost')
        ->expectsOutputToContain('Partner')
        ->expectsOutputToContain('003 XYZ')
        ->assertSuccessful();

    expect(MediaRequest::query()->where('title', 'Opening')->sole()->assignee_id)->toBe($this->people['mirvat'])
        ->and(MediaRequest::query()->where('title', 'Opening')->sole()->description)->not->toContain('Team:')
        ->and(MediaRequest::query()->where('title', 'Flyer')->sole()->program_id)->toBeNull()
        ->and(MediaRequest::query()->where('title', 'شعار المركز')->sole()->city_id)->toBeNull();
});

it('imports nothing twice when run again', function (): void {
    importSheet()->assertSuccessful();
    $before = MediaRequest::query()->orderBy('id')->get(['id', 'reference', 'imported_from', 'updated_at'])->toArray();

    importSheet()->expectsOutputToContain('Already imported')->assertSuccessful();

    expect(MediaRequest::query()->orderBy('id')->get(['id', 'reference', 'imported_from', 'updated_at'])->toArray())->toBe($before);
});

it('writes nothing on a dry run', function (): void {
    importSheet(['--dry-run' => true])
        ->expectsOutputToContain('Would import')
        ->expectsOutputToContain('Nobody Known')
        ->expectsOutputToContain('Dry run: nothing was saved.')
        ->assertSuccessful();

    expect(MediaRequest::query()->count())->toBe(0)
        ->and(storage_path('app/private/sheet-publishing.csv'))->not->toBeFile();
});

it('notifies nobody and writes no activity', function (): void {
    Notification::fake();
    Event::fake([MediaRequestStepTaken::class]);
    $activities = Activity::query()->count();

    importSheet()->assertSuccessful();

    Notification::assertNothingSent();
    Event::assertNotDispatched(MediaRequestStepTaken::class);
    expect(Activity::query()->count())->toBe($activities);
});

it('fails on an unreadable file or a sheet missing columns', function (): void {
    $this->artisan('media-requests:import-sheet', ['file' => __DIR__.'/missing.csv'])->assertFailed();
    $this->artisan('media-requests:import-sheet', ['file' => __DIR__.'/../../Fixtures/MediaRequests/sheet-missing-columns.csv', '--map' => SHEET_MAP])
        ->expectsOutputToContain('columns')
        ->assertFailed();

    expect(MediaRequest::query()->count())->toBe(0);
});
