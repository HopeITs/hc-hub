<?php

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Modules\Core\Models\User;
use Modules\MediaRequests\Models\MediaProofread;
use Modules\MediaRequests\Support\Assistant\ProofreaderAgent;
use Modules\MediaRequests\Support\MediaTeam;

/*
| The proofreader page: paste or upload a .docx, check it, keep the check for
| its owner only, and nothing beyond the in-field proofreader's own limits.
*/

const PROOFREADER_PAGE = 'media-requests::proofreader.index';

beforeEach(function () {
    Http::preventStrayRequests();
    config([
        'ai.default' => 'gemini',
        'ai.providers.gemini.key' => 'test-key-not-real',
        'ai.models.default' => 'gemini-test',
        'media-requests.assistant.daily_limit' => 40,
    ]);
    $this->me = userWithRole('Team Member', insertHrEmployee(firstNameEn: 'Sami', lastNameEn: 'Haddad'));
    $this->other = userWithRole('Team Member', insertHrEmployee(firstNameEn: 'Lina', lastNameEn: 'Nasser'));
    app(MediaTeam::class)->flush();
});

/**
 * @param  array<string, mixed>  $overrides
 */
function pageAnswer(array $overrides = []): string
{
    return json_encode([
        'language' => 'en',
        'corrected' => 'We need a poster for the event.',
        'changes' => [['before' => 'poster for event', 'after' => 'poster for the event', 'note' => 'article']],
        'suggestions' => [],
        'summary' => 'One fix.',
        ...$overrides,
    ]);
}

function wordUpload(string $name, string $line): UploadedFile
{
    $path = tempnam(sys_get_temp_dir(), 'doc');
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::OVERWRITE);
    $zip->addFromString('[Content_Types].xml', '<Types/>');
    $zip->addFromString('word/document.xml', '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:r><w:t>'.$line.'</w:t></w:r></w:p></w:body></w:document>');
    $zip->close();
    $bytes = (string) file_get_contents($path);
    @unlink($path);

    return UploadedFile::fake()->createWithContent($name, $bytes);
}

function ownCheck(User $user, array $attributes = []): MediaProofread
{
    return MediaProofread::factory()->create(['employee_id' => $user->employee_id, ...$attributes]);
}

test('a check is shown and saved for the person who ran it', function () {
    ProofreaderAgent::fake([pageAnswer()]);

    Livewire::actingAs($this->me)->test(PROOFREADER_PAGE)
        ->set('text', 'We need poster for event')
        ->call('check')
        ->assertSee('We need a poster for the event.')
        ->assertSee('poster for event');

    $saved = MediaProofread::query()->sole();
    expect($saved->employee_id)->toBe($this->me->employee_id)
        ->and($saved->corrected)->toBe('We need a poster for the event.')
        ->and($saved->source)->toBe('text');
});

test('the history lists only my checks and a stranger sees none of them', function () {
    ownCheck($this->me, ['original' => 'Mine only']);
    ownCheck($this->other, ['original' => 'Theirs only']);

    Livewire::actingAs($this->me)->test(PROOFREADER_PAGE, ['tab' => 'history'])
        ->assertSee('Mine only')
        ->assertDontSee('Theirs only');
});

test('I cannot open or delete another person\'s check', function () {
    $theirs = ownCheck($this->other);

    Livewire::actingAs($this->me)->test(PROOFREADER_PAGE)->call('openSaved', $theirs->id)->assertNotFound();
    Livewire::actingAs($this->me)->test(PROOFREADER_PAGE)->call('deleteSaved', $theirs->id)->assertNotFound();

    expect(MediaProofread::query()->whereKey($theirs->id)->exists())->toBeTrue();
});

test('I can open and delete my own check', function () {
    $mine = ownCheck($this->me, ['original' => 'Old text', 'corrected' => 'Old corrected text']);

    Livewire::actingAs($this->me)->test(PROOFREADER_PAGE)
        ->call('openSaved', $mine->id)
        ->assertSet('tab', 'check')
        ->assertSet('text', 'Old text')
        ->assertSee('Old corrected text')
        ->call('deleteSaved', $mine->id);

    expect(MediaProofread::query()->count())->toBe(0);
});

test('only the newest checks are kept', function () {
    ProofreaderAgent::fake([pageAnswer()]);
    $first = ownCheck($this->me);
    ownCheck($this->me);
    MediaProofread::factory()->count(MediaProofread::KEEP - 2)->create(['employee_id' => $this->me->employee_id]);
    $theirs = ownCheck($this->other);

    Livewire::actingAs($this->me)->test(PROOFREADER_PAGE)->set('text', 'Some text')->call('check');

    expect(MediaProofread::query()->where('employee_id', $this->me->employee_id)->count())->toBe(MediaProofread::KEEP)
        ->and(MediaProofread::query()->whereKey($first->id)->exists())->toBeFalse()
        ->and(MediaProofread::query()->whereKey($theirs->id)->exists())->toBeTrue();
});

test('a Word file is read into the text box', function () {
    Livewire::actingAs($this->me)->test(PROOFREADER_PAGE)
        ->set('file', wordUpload('notes.docx', 'Hello from Word'))
        ->assertHasNoErrors()
        ->assertSet('text', 'Hello from Word')
        ->assertSet('source', 'notes.docx');
});

test('anything but a Word file is refused', function () {
    Livewire::actingAs($this->me)->test(PROOFREADER_PAGE)
        ->set('file', UploadedFile::fake()->createWithContent('notes.txt', 'plain'))
        ->assertHasErrors('file')
        ->assertSet('text', '');
});

test('I can download my corrected text as Word, and nobody else\'s', function () {
    ProofreaderAgent::fake([pageAnswer()]);

    Livewire::actingAs($this->me)->test(PROOFREADER_PAGE)
        ->set('text', 'We need poster for event')
        ->call('check')
        ->call('download')
        ->assertFileDownloaded('text_checked.docx');

    $theirs = ownCheck($this->other);
    $page = Livewire::actingAs($this->me)->test(PROOFREADER_PAGE);
    $page->call('openSaved', $theirs->id)->assertNotFound();
});

test('without the permission the page is refused', function () {
    $nobody = User::factory()->create();

    $this->actingAs($nobody)->get(route('media-requests.proofreader'))->assertForbidden();
    $this->actingAs($this->me)->get(route('media-requests.proofreader'))->assertOk();
});

test('without a configured provider nothing is checked or saved', function () {
    config(['ai.providers.gemini.key' => '']);
    ProofreaderAgent::fake()->preventStrayPrompts();

    Livewire::actingAs($this->me)->test(PROOFREADER_PAGE)
        ->assertSee(__('media_requests_proofreader.unavailable'))
        ->set('text', 'Some text')
        ->call('check')
        ->assertSet('result.error', 'off');

    expect(MediaProofread::query()->count())->toBe(0);
    ProofreaderAgent::assertNeverPrompted();
});

test('past the daily limit the check ends in the limit message and is not saved', function () {
    config(['media-requests.assistant.daily_limit' => 1]);
    ProofreaderAgent::fake([pageAnswer()]);

    $page = Livewire::actingAs($this->me)->test(PROOFREADER_PAGE)->set('text', 'First text')->call('check');
    $page->set('text', 'Second text')->call('check')->assertSet('result.error', 'limit');

    expect(MediaProofread::query()->count())->toBe(1);
});

test('with the Media switch on, the tabs and the buttons follow hc-hr and the check still runs', function () {
    config(['ui-switch.media' => false]);
    expect(Livewire::actingAs($this->me)->test(PROOFREADER_PAGE)->html())->not->toContain('hc-btn')->toContain('bg-primary text-white');

    config(['ui-switch.media' => true]);
    ProofreaderAgent::fake([pageAnswer()]);
    $page = Livewire::actingAs($this->me)->test(PROOFREADER_PAGE);
    expect($page->html())->toMatch('/<button[^>]*hc-btn--primary[^>]*data-test="proofreader-check"/')
        ->toContain('bg-card text-ink shadow-e1')
        ->not->toContain('bg-primary text-white');

    $page->set('text', 'We need poster for event')->call('check')
        ->assertSee('We need a poster for the event.');
    expect($page->html())->toMatch('/<button[^>]*hc-btn--outline[^>]*data-test="proofreader-download"/');
});
