<?php

use App\Models\Activity;
use Illuminate\Support\Facades\Http;
use Laravel\Ai\Prompts\AgentPrompt;
use Livewire\Livewire;
use Modules\Core\Models\Program;
use Modules\MediaRequests\Enums\MediaRequestStatus as S;
use Modules\MediaRequests\Models\MediaRequest;
use Modules\MediaRequests\Support\Assistant\Proofreader;
use Modules\MediaRequests\Support\Assistant\ProofreaderAgent;
use Modules\MediaRequests\Support\MediaTeam;

/*
| The proofreader (M11), on the hub's AI gateway: hidden without a provider,
| a check never saves anything, failures and limits end in a message, only
| the typed text is sent, and the answer is shown escaped.
*/

const ASSISTANT_FORM = 'media-requests::requests.form';
const ASSISTANT_SHOW = 'media-requests::requests.show';

beforeEach(function () {
    Http::preventStrayRequests();
    config([
        'ai.default' => 'gemini',
        'ai.providers.gemini.key' => 'test-key-not-real',
        'ai.models.default' => 'gemini-test',
        'media-requests.assistant.daily_limit' => 40,
    ]);
    $this->requester = userWithRole('Team Member', insertHrEmployee(firstNameEn: 'Sami', lastNameEn: 'Haddad'));
    app(MediaTeam::class)->flush();
});

/**
 * A faked model answer in the JSON shape the prompt asks for.
 *
 * @param  array<string, mixed>  $overrides
 */
function proofreadAnswer(array $overrides = []): string
{
    return json_encode([
        'language' => 'en',
        'corrected' => 'We need a poster for the event.',
        'changes' => [['before' => 'poster for event', 'after' => 'poster for the event', 'note' => 'article']],
        'suggestions' => ['Say which event.'],
        'summary' => 'One fix.',
        ...$overrides,
    ]);
}

test('without a configured provider the check is hidden and refuses to run', function () {
    config(['ai.providers.gemini.key' => '']);
    ProofreaderAgent::fake()->preventStrayPrompts();

    Livewire::actingAs($this->requester)->test(ASSISTANT_FORM)
        ->set('description', 'We need poster for event')
        ->assertDontSee(__('media_requests_assistant.check'))
        ->call('proofread', 'description')
        ->assertSet('proofreadResult', []);

    expect(app(Proofreader::class)->check('text', $this->requester)['error'])->toBe('off');
    ProofreaderAgent::assertNeverPrompted();
});

test('the form proofreads the description, and accepting fills the field without saving', function () {
    ProofreaderAgent::fake([proofreadAnswer()]);
    $before = MediaRequest::count();

    Livewire::actingAs($this->requester)->test(ASSISTANT_FORM)
        ->set('step', 4)
        ->set('description', 'We need  poster for event ,thanks')
        ->assertSee(__('media_requests_assistant.check'))
        ->call('proofread', 'description')
        ->assertSet('proofreadResult.ai', true)
        ->assertSee('We need a poster for the event.')
        ->assertSee('Say which event.')
        ->assertSet('description', 'We need  poster for event ,thanks')
        ->call('acceptProofread')
        ->assertSet('description', 'We need a poster for the event.')
        ->assertSet('proofreadResult', []);

    expect(MediaRequest::count())->toBe($before);
});

test('only the typed text is sent: no names, e-mail or ids', function () {
    ProofreaderAgent::fake([proofreadAnswer()]);

    Livewire::actingAs($this->requester)->test(ASSISTANT_FORM)
        ->set('description', 'Poster for the youth day')
        ->call('proofread', 'description');

    ProofreaderAgent::assertPrompted(function (AgentPrompt $prompt): bool {
        $sent = $prompt->prompt.' '.(new ProofreaderAgent)->instructions();

        return $prompt->prompt === 'Poster for the youth day'
            && ! str_contains($sent, $this->requester->email)
            && ! str_contains($sent, 'Haddad')
            && ! str_contains($sent, 'Sami');
    });
});

test('the LinkedIn text check can proofread the post text for the manager only', function () {
    $program = Program::factory()->create();
    $request = Activity::withoutRecording(fn () => MediaRequest::factory()->create([
        'requester_id' => $this->requester->employee_id, 'program_id' => $program->id,
        'service' => '004', 'type' => 'post', 'status' => S::TextReview, 'media_approved_at' => now(),
        'answers' => ['postText' => 'Draft'],
    ]));
    $manager = userWithRole('General Manager', insertHrEmployee());
    ProofreaderAgent::fake([proofreadAnswer(['corrected' => 'Final words.'])]);

    Livewire::actingAs($this->requester)->test(ASSISTANT_SHOW, ['mediaRequest' => $request])
        ->set('postText', 'Draft')->call('proofread', 'postText')->assertSet('proofreadResult', []);

    Livewire::actingAs($manager)->test(ASSISTANT_SHOW, ['mediaRequest' => $request])
        ->call('act', 'approveText')
        ->call('proofread', 'postText')
        ->call('acceptProofread')
        ->assertSet('postText', 'Final words.');

    expect($request->fresh()->status)->toBe(S::TextReview);
});

test('a field that is not proofreadable is ignored', function () {
    ProofreaderAgent::fake()->preventStrayPrompts();

    Livewire::actingAs($this->requester)->test(ASSISTANT_FORM)
        ->call('proofread', 'requestName')
        ->assertSet('proofreadResult', []);

    ProofreaderAgent::assertNeverPrompted();
});

test('a provider failure or an unreadable answer ends in a message and keeps the local fixes', function (string $case) {
    ProofreaderAgent::fake($case === 'timeout'
        ? fn () => throw new RuntimeException('cURL error 28: timed out')
        : ['Sorry, I cannot do that.']);

    $result = app(Proofreader::class)->check('hello ,world', $this->requester);

    expect($result['error'])->toBe('down')
        ->and($result['ai'])->toBeFalse()
        ->and($result['corrected'])->toBe('hello, world');
})->with([
    'timeout' => ['timeout'],
    'not json' => ['not json'],
]);

test('the failure message reaches the page', function () {
    ProofreaderAgent::fake(fn () => throw new RuntimeException('boom'));

    Livewire::actingAs($this->requester)->test(ASSISTANT_FORM)
        ->set('step', 4)
        ->set('description', 'text')
        ->call('proofread', 'description')
        ->assertSee(__('media_requests_assistant.error.down'));
});

test('each person has a daily limit of AI checks', function () {
    config(['media-requests.assistant.daily_limit' => 2]);
    ProofreaderAgent::fake([proofreadAnswer(), proofreadAnswer(), proofreadAnswer()]);
    $proofreader = app(Proofreader::class);

    $proofreader->check('one', $this->requester);
    $proofreader->check('two', $this->requester);
    $third = $proofreader->check('three', $this->requester);
    $other = $proofreader->check('four', userWithRole('Team Member', insertHrEmployee()));

    expect($third['error'])->toBe('limit')->and($third['ai'])->toBeFalse()
        ->and($other['error'])->toBeNull()
        ->and($proofreader->remaining($this->requester))->toBe(0);
    ProofreaderAgent::assertPromptedTimes(3);
});

test('the suggestion is shown escaped and never run', function () {
    ProofreaderAgent::fake([proofreadAnswer([
        'corrected' => '<script>alert(1)</script> poster',
        'suggestions' => ['<img src=x onerror=alert(2)>'],
        'changes' => [['before' => '<b>a</b>', 'after' => '<i>b</i>', 'note' => '<u>n</u>']],
        'summary' => '<script>alert(3)</script>',
    ])]);

    $html = Livewire::actingAs($this->requester)->test(ASSISTANT_FORM)
        ->set('step', 4)
        ->set('description', 'poster')
        ->call('proofread', 'description')
        ->html();

    expect($html)->not->toContain('<script>alert(1)')
        ->and($html)->not->toContain('<img src=x')
        ->and($html)->not->toContain('<i>b</i>')
        ->and($html)->toContain('&lt;script&gt;alert(1)&lt;/script&gt; poster');
});

test('the answer is trimmed to plain strings and the field size', function () {
    ProofreaderAgent::fake([proofreadAnswer([
        'corrected' => str_repeat('a', 9000),
        'changes' => ['junk', ['before' => ['x'], 'after' => 5, 'note' => null]],
        'suggestions' => [['nested'], 'ok'],
        'language' => 'fr',
    ])]);

    $result = app(Proofreader::class)->check('aaa', $this->requester);

    expect(mb_strlen($result['corrected']))->toBe(Proofreader::MaxChars)
        ->and($result['changes'])->toBe([['before' => '', 'after' => '5', 'note' => '']])
        ->and($result['suggestions'])->toBe(['ok'])
        ->and($result['language'])->toBe('en');
});
