<?php

use App\Enums\MediaCollection;
use App\Models\Activity;
use App\Models\Media;
use Livewire\Livewire;
use Modules\Core\Models\City;
use Modules\Core\Models\Program;
use Modules\Core\Models\User;
use Modules\MediaRequests\Models\MediaRequest;
use Modules\MediaRequests\Support\MediaTeam;

/*
| The Drive page (M14-5): request files as folders, program then governorate
| then request, inside what the policy lets each person open.
*/

const DRIVE = 'media-requests::drive.index';

beforeEach(function () {
    $this->requester = userWithRole('Team Member', insertHrEmployee());
    $this->other = userWithRole('Team Member', insertHrEmployee());
    $this->member = userWithRole('Media Team', insertHrEmployee());
    $this->program = Program::factory()->create(['name' => 'Education Program']);
    $this->aleppo = City::factory()->create(['slug' => 'ALP', 'name_en' => 'Aleppo']);
    $this->homs = City::factory()->create(['slug' => 'HMS', 'name_en' => 'Homs']);
    app(MediaTeam::class)->flush();
});

/**
 * @param  array<string, mixed>  $attributes
 */
function driveRequest(User $owner, City $city, string $title, int $files = 0, array $attributes = []): MediaRequest
{
    $request = Activity::withoutRecording(fn (): MediaRequest => MediaRequest::factory()->create([
        'requester_id' => $owner->employee_id,
        'program_id' => test()->program->id,
        'city_id' => $city->id,
        'title' => $title,
        ...$attributes,
    ]));

    Media::factory()->count($files)->inCollection(MediaCollection::MediaRequestBrief)->create(['mediable_type' => 'media_request', 'mediable_id' => $request->id]);

    return $request;
}

test('a person without the permission is refused', function () {
    $this->actingAs(User::factory()->create())->get(route('media-requests.drive'))->assertForbidden();
    $this->actingAs($this->requester)->get(route('media-requests.drive'))->assertOk();
});

test('the folders show how many requests and files are inside at every level', function () {
    driveRequest($this->requester, $this->aleppo, 'Poster A', 2);
    driveRequest($this->requester, $this->aleppo, 'Poster B', 1, ['draft_link' => 'https://example.com/draft']);
    driveRequest($this->requester, $this->homs, 'Banner C', 0);

    Livewire::actingAs($this->requester)->test(DRIVE)
        ->assertSee('Education Program')
        ->assertSee(trans_choice('media_requests_drive.requests_count', 3, ['n' => 3]))
        ->assertSee(trans_choice('media_requests_drive.files_count', 3, ['n' => 3]))
        ->call('open', 'program', $this->program->id)
        ->assertSee('Aleppo')
        ->assertSee('Homs')
        ->assertSee(trans_choice('media_requests_drive.requests_count', 2, ['n' => 2]))
        ->assertSee(trans_choice('media_requests_drive.requests_count', 1, ['n' => 1]))
        ->call('open', 'city', $this->aleppo->id)
        ->assertSee('Poster A')
        ->assertSee('Poster B')
        ->assertDontSee('Banner C')
        ->assertSee(trans_choice('media_requests_drive.files_count', 2, ['n' => 2]))
        // Poster B: one file and the draft link.
        ->assertSee(trans_choice('media_requests_drive.files_count', 2, ['n' => 2]));
});

test('a request shows its files with the download links', function () {
    $request = driveRequest($this->requester, $this->aleppo, 'Poster A', 1, ['result_link' => 'https://example.com/result']);
    $file = $request->files()->first();

    Livewire::actingAs($this->requester)->withQueryParams(['p' => $this->program->id, 'c' => $this->aleppo->id, 'r' => $request->id])->test(DRIVE)
        ->assertSee($file->original_name)
        ->assertSee('https://example.com/result')
        ->assertSeeHtml(route('media-requests.files.download', [$request, $file]));
});

test('a person sees only the requests they may open, and never another person\'s files', function () {
    driveRequest($this->requester, $this->aleppo, 'Mine', 1);
    $theirs = driveRequest($this->other, $this->aleppo, 'Not for you', 3);

    Livewire::actingAs($this->requester)->test(DRIVE)
        ->assertSee(trans_choice('media_requests_drive.requests_count', 1, ['n' => 1]))
        ->call('open', 'program', $this->program->id)
        ->call('open', 'city', $this->aleppo->id)
        ->assertSee('Mine')
        ->assertDontSee('Not for you')
        ->call('open', 'request', $theirs->id)
        ->assertDontSee('Not for you')
        ->assertDontSee(route('media-requests.files.download', [$theirs, $theirs->files()->first()]));

    Livewire::actingAs($this->requester)->test(DRIVE)->set('search', 'Not for you')
        ->assertSee(__('media_requests_drive.none'));

    Livewire::actingAs($this->member)->test(DRIVE)
        ->assertSee(trans_choice('media_requests_drive.requests_count', 2, ['n' => 2]));
});

test('search finds a request by reference or title across every folder and opens it', function () {
    $poster = driveRequest($this->requester, $this->aleppo, 'Exhibition poster', 1);
    driveRequest($this->requester, $this->homs, 'Banner', 0);

    Livewire::actingAs($this->requester)->test(DRIVE)
        ->set('search', 'exhibition')
        ->assertSee('Exhibition poster')
        ->assertDontSee('Banner')
        ->set('search', $poster->reference)
        ->assertSee($poster->reference)
        ->call('openFound', $poster->id)
        ->assertSet('search', '')
        ->assertSet('request', $poster->id)
        ->assertSet('city', $this->aleppo->id)
        ->assertSee('Exhibition poster');
});

test('the search lists at most forty requests', function () {
    MediaRequest::factory()->count(42)->create([
        'requester_id' => $this->requester->employee_id, 'program_id' => $this->program->id, 'city_id' => $this->aleppo->id, 'title' => 'Bulk item',
    ]);

    $page = Livewire::actingAs($this->requester)->test(DRIVE)->set('search', 'Bulk item');

    expect($page->instance()->found)->toHaveCount(40);
});

test('the archive link shows to the media team and never to the requester', function () {
    $request = driveRequest($this->requester, $this->aleppo, 'Poster A', 0, ['archive_link' => 'https://example.com/archive']);
    $query = ['p' => $this->program->id, 'c' => $this->aleppo->id, 'r' => $request->id];

    Livewire::actingAs($this->requester)->withQueryParams($query)->test(DRIVE)->assertDontSee('https://example.com/archive');
    Livewire::actingAs($this->member)->withQueryParams($query)->test(DRIVE)->assertSee('https://example.com/archive');
});
