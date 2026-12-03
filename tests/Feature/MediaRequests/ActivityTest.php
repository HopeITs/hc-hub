<?php

use App\Jobs\FanOutActivity;
use App\Models\Activity;
use App\Notifications\ActivityPresenter;
use Illuminate\Support\Facades\Queue;
use Modules\Core\Models\Program;
use Modules\MediaRequests\Enums\MediaRequestStatus;
use Modules\MediaRequests\Models\MediaRequest;

/*
| Media requests in the hub's activity log (M05): the lifecycle events, the
| workflow's own named events, and a sentence for each in en and ar.
*/

dataset('workflow steps', [
    'submitted', 'pack_requested', 'edited', 'program_approved', 'media_approved', 'assigned', 'claimed',
    'started', 'draft_shared', 'result_sent', 'internal_approved', 'returned_to_designer', 'result_approved',
    'changes_requested', 'ready', 'delivered', 'text_approved', 'published', 'info_requested', 'replied',
    'rejected', 'held', 'resumed', 'cancelled', 'nudged', 'commented',
]);

test('creating a request writes media_request.created for the module, program and requester', function () {
    $program = Program::factory()->create();
    $request = MediaRequest::factory()->create(['program_id' => $program->id]);

    $activity = Activity::query()->where('event', 'media_request.created')->sole();

    expect($activity->subject_type)->toBe('media_request')
        ->and($activity->subject_id)->toBe($request->id)
        ->and($activity->module)->toBe('media-requests')
        ->and($activity->program_id)->toBe($program->id)
        ->and($activity->employee_id)->toBe($request->requester_id);
});

test('a status update outside the workflow writes status_changed without the timestamp', function () {
    $request = MediaRequest::factory()->create();

    $request->update(['status' => MediaRequestStatus::MediaApproval, 'status_changed_at' => now()]);

    $activity = Activity::query()->where('event', 'media_request.status_changed')->sole();

    expect($activity->changes)->toHaveKey('status')
        ->and($activity->changes)->not->toHaveKey('status_changed_at');
});

test('media request activity never fans out to notifications', function () {
    Queue::fake();

    $request = MediaRequest::factory()->create();
    $request->update(['status' => MediaRequestStatus::MediaApproval]);
    $request->delete();

    Queue::assertNotPushed(FanOutActivity::class);
});

test('deleting a request writes media_request.deleted', function () {
    $request = MediaRequest::factory()->create();

    $request->delete();

    expect(Activity::query()->where('event', 'media_request.deleted')->where('subject_id', $request->id)->exists())->toBeTrue();
});

test('every workflow step reads as a sentence in english and arabic', function (string $step) {
    $request = MediaRequest::factory()->create(['title' => 'Winter poster']);
    $activity = $request->recordActivity('media_request.'.$step, [], ['from' => 'pm_approval', 'to' => 'mm_approval']);
    $presenter = app(ActivityPresenter::class);

    foreach (['en', 'ar'] as $locale) {
        $sentence = $presenter->sentence($activity, $locale);

        expect($sentence)->not->toContain('notifications.events')
            ->and($sentence)->toContain('Winter poster');
    }

    expect($presenter->sentence($activity, 'en'))->not->toBe($presenter->sentence($activity, 'ar'));
})->with('workflow steps');

test('the lifecycle and status events have sentences too', function (string $event) {
    $activity = MediaRequest::factory()->create(['title' => 'Winter poster'])->recordActivity('media_request.'.$event);

    foreach (['en', 'ar'] as $locale) {
        expect(app(ActivityPresenter::class)->sentence($activity, $locale))->not->toContain('notifications.events');
    }
})->with(['created', 'updated', 'deleted', 'restored', 'status_changed']);

test('the module label translates in both locales', function () {
    expect(__('notifications.modules.media-requests', [], 'en'))->toBe('Media requests')
        ->and(__('notifications.modules.media-requests', [], 'ar'))->not->toBe('notifications.modules.media-requests')
        ->and(__('media_requests.errors.note_required', [], 'ar'))->not->toBe('media_requests.errors.note_required');
});
