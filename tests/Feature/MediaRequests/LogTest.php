<?php

use App\Models\Activity;
use Livewire\Livewire;
use Modules\Core\Models\Program;
use Modules\MediaRequests\Models\MediaRequest;
use Modules\MediaRequests\Support\MediaTeam;

/*
| The media requests log (M10): the hub activity log narrowed to this module,
| who may read it, and the CSV export.
*/

const LOG = 'media-requests::reports.log';

beforeEach(function () {
    $this->people = [
        'manager' => userWithRole('General Manager', insertHrEmployee()),
        'member' => userWithRole('Media Team', insertHrEmployee()),
        'requester' => userWithRole('Team Member', insertHrEmployee()),
    ];
    app(MediaTeam::class)->flush();

    $this->actingAs($this->people['manager']);
    $this->request = MediaRequest::factory()->create(['title' => 'Spring Poster', 'requester_id' => $this->people['requester']->employee_id]);
    $this->request->update(['title' => 'Spring Poster 2']);
    Program::factory()->create(['code' => '777']);
});

test('only whoever holds view-log opens the page', function (string $who, bool $allowed) {
    $response = $this->actingAs($this->people[$who])->get(route('media-requests.log'));

    $allowed ? $response->assertOk() : $response->assertForbidden();
})->with([
    'manager' => ['manager', true],
    'team member' => ['member', false],
    'requester' => ['requester', false],
]);

test('it lists the steps of media requests and nothing from other modules', function () {
    Activity::withoutRecording(fn () => Program::factory()->create(['code' => '888']));
    Activity::query()->create([
        'actor_id' => null, 'subject_type' => 'program', 'subject_id' => 1, 'module' => 'programs',
        'event' => 'program.created', 'changes' => [], 'properties' => ['label' => 'Zed Program'],
    ]);

    Livewire::actingAs($this->people['manager'])->test(LOG)
        ->assertSee($this->request->reference)
        ->assertSee('Spring Poster')
        ->assertDontSee('Zed Program');
});

test('the action filter keeps only that step', function () {
    Livewire::actingAs($this->people['manager'])->test(LOG)
        ->set('event', 'updated')
        ->assertSee('Spring Poster 2')
        ->set('event', 'deleted')
        ->assertDontSee($this->request->reference)
        ->assertSee(__('media_requests_reports.log.empty_filtered'));
});

test('the export holds the same rows as a spreadsheet file', function () {
    $component = Livewire::actingAs($this->people['manager'])->test(LOG)->call('export')->assertFileDownloaded();
    $csv = base64_decode($component->effects['download']['content']);

    expect($csv)->toStartWith("\xEF\xBB\xBF")
        ->toContain(__('media_requests_reports.log.col_when'), $this->request->reference, 'Spring Poster');
});

test('the export is refused to a reader without the export permission', function () {
    Livewire::actingAs($this->people['member'])->test(LOG)->call('export')->assertForbidden();
});
