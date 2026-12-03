<?php

use App\Models\Activity;
use Livewire\Livewire;
use Modules\MediaRequests\Enums\MediaRequestStatus as S;
use Modules\MediaRequests\Models\MediaRequest;

/*
| The HC_PACK page (M10): who may open it, browsing and searching the pack
| index, and asking for files through the workflow.
*/

const PACK = 'media-requests::pack.index';

beforeEach(function () {
    $path = tempnam(sys_get_temp_dir(), 'pack');
    file_put_contents($path, json_encode([
        ['001 Logos/001 Projects/001 HC/001_HC.svg', 2048],
        ['004 Template/009 Certificate/Cert Template.pdf', 5000],
        ['004 Template/009 Certificate/Cert Other.pdf', 7000],
    ]));
    config(['media-requests.pack_index' => $path]);

    $this->requester = userWithRole('Team Member', insertHrEmployee());
});

test('anyone who can file a request opens the page, a person without an employee record does not', function () {
    $this->actingAs($this->requester)->get(route('media-requests.pack'))->assertOk();
    $withoutEmployee = userWithRole('Team Member');
    $withoutEmployee->forceFill(['employee_id' => null])->save();

    $this->actingAs($withoutEmployee->refresh())->get(route('media-requests.pack'))->assertRedirect();
});

test('it shows the groups first and the matching files once searching', function () {
    Livewire::actingAs($this->requester)->test(PACK)
        ->assertSee(__('media_requests_reports.pack.groups.cert'))
        ->assertDontSee('Cert Template.pdf')
        ->set('group', 'cert')
        ->assertSee('Cert Template.pdf')
        ->assertSee('Cert Other.pdf')
        ->assertDontSee('001_HC.svg')
        ->set('group', '')
        ->set('search', 'zzzzzz')
        ->assertSee(__('media_requests_reports.pack.none'));
});

test('asking for the ticked files files a pack request ready for delivery', function () {
    Livewire::actingAs($this->requester)->test(PACK)
        ->set('group', 'cert')
        ->set('selected', ['004 Template/009 Certificate/Cert Template.pdf', '004 Template/009 Certificate/Cert Other.pdf'])
        ->set('note', 'For the graduation')
        ->call('requestFiles')
        ->assertRedirect();

    $request = MediaRequest::query()->sole();

    expect($request->service)->toBe('000')
        ->and($request->status)->toBe(S::Delivery)
        ->and($request->requester_id)->toBe($this->requester->employee_id)
        ->and($request->title)->toBe('Cert Template.pdf +1')
        ->and($request->description)->toBe('For the graduation')
        ->and($request->pack_files)->toBe(['004 Template/009 Certificate/Cert Template.pdf', '004 Template/009 Certificate/Cert Other.pdf'])
        ->and(Activity::query()->where('event', 'media_request.pack_requested')->count())->toBe(1);
});

test('nothing ticked means no request', function () {
    Livewire::actingAs($this->requester)->test(PACK)
        ->call('requestFiles')
        ->assertHasErrors('selected');

    expect(MediaRequest::query()->count())->toBe(0);
});

test('a file that is no longer in the pack is not requested', function () {
    Livewire::actingAs($this->requester)->test(PACK)
        ->set('selected', ['004 Template/009 Certificate/Gone.pdf'])
        ->call('requestFiles')
        ->assertHasErrors('selected');

    expect(MediaRequest::query()->count())->toBe(0);
});
