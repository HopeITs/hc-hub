<?php

use App\Enums\MediaCollection;
use App\Models\Activity;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Modules\Core\Models\Program;
use Modules\Core\Models\User;
use Modules\MediaRequests\Enums\MediaRequestStatus as S;
use Modules\MediaRequests\Models\MediaRequest;
use Modules\MediaRequests\Support\MediaLeadTime;
use Modules\MediaRequests\Support\MediaTeam;

/*
| The request form (M08): who may open it, the four steps, validation equal
| to the old wizard, saving only through the workflow, brief files, and edit.
*/

const FORM = 'media-requests::requests.form';

beforeEach(function () {
    Storage::fake('local');
    $this->requester = userWithRole('Team Member', insertHrEmployee());
    $this->program = Program::factory()->create();
    $this->cityId = insertHrCity();
    app(MediaTeam::class)->flush();
});

/**
 * A working day the team can deliver on, so the form needs no rush reason.
 */
function formDate(string $service, string $type, array $answers = []): string
{
    return app(MediaLeadTime::class)->earliest($service, $type, $answers)->addWeekdays(3)->toDateString();
}

/**
 * Walk steps 1 to 3 with valid input and stop on the last step.
 */
function formAtLastStep($component, $test, string $service, string $type, array $answers)
{
    return $component
        ->call('pick', $service, $type)
        ->set('answers', $answers)
        ->call('next')
        ->set('programId', (string) $test->program->id)
        ->set('cityId', (string) $test->cityId)
        ->set('requestName', 'Spring Event')
        ->set('neededBy', formDate($service, $type, $answers))
        ->call('next')
        ->assertSet('step', 4);
}

test('a requester opens the form and an outsider is refused', function () {
    $this->actingAs($this->requester)->get(route('media-requests.create'))->assertOk()
        ->assertSee(__('media_requests.form.create_title'));

    $this->actingAs(User::factory()->create())->get(route('media-requests.create'))->assertForbidden();
    auth()->logout();
    $this->get(route('media-requests.create'))->assertRedirect(route('login'));
});

test('the form reads in Arabic', function () {
    app()->setLocale('ar');

    $this->actingAs($this->requester)->get(route('media-requests.create'))->assertOk()->assertSee('طلب ميديا جديد');
});

test('a design request is filed through the workflow with its item code and answers', function () {
    $answers = ['format' => 'social', 'socialKind' => ['post'], 'langs' => ['ar']];

    $component = Livewire::actingAs($this->requester)->test(FORM);
    formAtLastStep($component, $this, '001', 'new', $answers)
        ->set('description', 'Spring greetings')
        ->call('save')
        ->assertHasNoErrors();

    $request = MediaRequest::query()->sole();

    expect($request->service)->toBe('001')
        ->and($request->type)->toBe('new')
        ->and($request->item_code)->toBe('SocialMedia')
        ->and($request->title)->toBe('Spring Event')
        ->and($request->requester_id)->toBe($this->requester->employee_id)
        ->and($request->status)->toBe(S::MediaApproval)
        ->and($request->answers['format'])->toBe('social')
        ->and($request->description)->toBe('Spring greetings')
        ->and(Activity::query()->where('subject_id', $request->id)->where('event', 'media_request.submitted')->count())->toBe(1);

    $component->assertRedirect(route('media-requests.show', $request));
});

test('a photo request is filed with its own item code and a brief file', function () {
    $answers = ['coverage' => 'event', 'eventDate' => formDate('002', 'shoot'), 'place' => 'Hall', 'children' => 'no'];

    $component = Livewire::actingAs($this->requester)->test(FORM);
    formAtLastStep($component, $this, '002', 'shoot', $answers)
        ->set('uploads', [validUpload('brief.pdf')])
        ->call('save')
        ->assertHasNoErrors();

    $request = MediaRequest::query()->sole();

    expect($request->item_code)->toBe('Photos')
        ->and($request->filesIn('brief')->count())->toBe(1)
        ->and($request->files->first()->collection)->toBe(MediaCollection::MediaRequestBrief);
});

test('step one needs a service and type, step two its required answers', function () {
    Livewire::actingAs($this->requester)->test(FORM)
        ->call('next')
        ->assertHasErrors(['service'])
        ->call('pick', '001', 'new')
        ->call('next')
        ->assertHasErrors(['answers.format'])
        ->assertSet('step', 2);
});

test('an unknown type is not accepted', function () {
    Livewire::actingAs($this->requester)->test(FORM)
        ->call('pick', '001', 'post')
        ->assertSet('step', 1)
        ->assertSet('service', null);
});

test('step three checks the name, the working day and the program', function () {
    $component = Livewire::actingAs($this->requester)->test(FORM)
        ->call('pick', '001', 'edit')
        ->set('answers', ['editWhat' => ['text']])
        ->call('next')
        ->set('requestName', 'شهادة')
        ->set('neededBy', '2030-01-05') // a Saturday
        ->call('next')
        ->assertHasErrors(['programId', 'cityId', 'requestName', 'neededBy'])
        ->assertSet('step', 3);

    expect($component->errors()->get('neededBy'))->toContain(__('media_requests.errors.weekend'));
});

test('a rush date needs a reason', function () {
    Livewire::actingAs($this->requester)->test(FORM)
        ->call('pick', '001', 'new')
        ->set('answers', ['format' => 'social', 'socialKind' => ['post'], 'langs' => ['ar']])
        ->call('next')
        ->set('programId', (string) $this->program->id)
        ->set('cityId', (string) $this->cityId)
        ->set('requestName', 'Urgent')
        ->set('neededBy', app(MediaLeadTime::class)->firstDay()->toDateString())
        ->call('next')
        ->assertHasErrors(['rushReason'])
        ->set('rushReason', 'Event tomorrow')
        ->call('next')
        ->assertHasNoErrors()
        ->assertSet('step', 4);
});

test('a forged answer to a hidden question is dropped on save', function () {
    $answers = ['format' => 'social', 'socialKind' => ['post'], 'langs' => ['ar'], 'posterSize' => 'A1'];

    $component = Livewire::actingAs($this->requester)->test(FORM);
    formAtLastStep($component, $this, '001', 'new', $answers)->call('save');

    expect(MediaRequest::query()->sole()->answers)->not->toHaveKey('posterSize');
});

test('the requester edits a request while it waits for approval', function () {
    $request = Activity::withoutRecording(fn () => MediaRequest::factory()->awaitingApproval()->create([
        'requester_id' => $this->requester->employee_id,
        'program_id' => $this->program->id,
        'city_id' => $this->cityId,
        'title' => 'Old Name',
        'answers' => ['format' => 'social', 'socialKind' => ['post'], 'langs' => ['ar']],
        'needed_by' => formDate('001', 'new'),
    ]));

    $this->actingAs($this->requester)->get(route('media-requests.edit', $request))->assertOk();

    Livewire::actingAs($this->requester)->test(FORM, ['mediaRequest' => $request])
        ->assertSet('step', 2)
        ->assertSet('requestName', 'Old Name')
        ->call('next')
        ->set('requestName', 'New Name')
        ->call('next')
        ->call('save')
        ->assertHasNoErrors()
        ->assertRedirect(route('media-requests.show', $request));

    expect($request->fresh()->title)->toBe('New Name')
        ->and($request->fresh()->status)->toBe(S::MediaApproval);
});

test('a request that is being worked on cannot be edited, nor by someone else', function () {
    $request = Activity::withoutRecording(fn () => MediaRequest::factory()->inProgress()->create(['requester_id' => $this->requester->employee_id]));
    $other = Activity::withoutRecording(fn () => MediaRequest::factory()->awaitingApproval()->create());

    $this->actingAs($this->requester)->get(route('media-requests.edit', $request))->assertForbidden();
    $this->actingAs($this->requester)->get(route('media-requests.edit', $other))->assertForbidden();
});

test('with the Media switch on, the save bar uses hc-hr buttons and still sends the request', function () {
    config(['ui-switch.media' => false]);
    expect(formAtLastStep(Livewire::actingAs($this->requester)->test(FORM), $this, '001', 'new', ['format' => 'social', 'socialKind' => ['post'], 'langs' => ['ar']])->html())
        ->not->toContain('hc-btn');

    config(['ui-switch.media' => true]);
    $form = formAtLastStep(Livewire::actingAs($this->requester)->test(FORM), $this, '001', 'new', ['format' => 'social', 'socialKind' => ['post'], 'langs' => ['ar']]);
    expect($form->html())->toMatch('/<button[^>]*hc-btn--primary[^>]*data-test="form-save"/')
        ->toMatch('/<button[^>]*hc-btn--outline[^>]*data-test="form-back"/');

    $form->call('save')->assertHasNoErrors();
    expect(MediaRequest::query()->count())->toBe(1);
});
