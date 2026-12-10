<?php

use App\Models\Activity;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Modules\MediaRequests\Enums\MediaRequestStatus as S;
use Modules\MediaRequests\Http\Middleware\AllowPackUploadTypes;
use Modules\MediaRequests\Models\MediaPackFile;
use Modules\MediaRequests\Models\MediaRequest;
use Modules\MediaRequests\Support\HcPack;
use Modules\MediaRequests\Support\HcPackManager;
use Modules\MediaRequests\Support\MediaTeam;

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

    Storage::fake('local');
    $this->requester = userWithRole('Team Member', insertHrEmployee());
    $this->manager = userWithRole('General Manager', insertHrEmployee());
    $this->member = userWithRole('Media Team', insertHrEmployee());
    app(MediaTeam::class)->flush();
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

const CERT = '004 Template/009 Certificate/';

test('the media manager adds a file to a group, kept encrypted and offered in the pack', function () {
    $upload = validUpload('Badge.png');

    Livewire::actingAs($this->manager)->test(PACK)
        ->set('newGroup', 'cert')
        ->set('newFolder', '001 HC')
        ->set('newFile', $upload)
        ->call('addFile')
        ->assertHasNoErrors();

    $row = MediaPackFile::query()->where('path', CERT.'001 HC/Badge.png')->sole();

    expect($row->employee_id)->toBe($this->manager->employee_id)
        ->and($row->storedKeyId())->not->toBeNull()
        ->and($row->size)->toBeGreaterThan(0)
        ->and(Storage::disk('local')->get($row->storedPath()))->not->toBe(file_get_contents($upload->getRealPath()))
        ->and(app(HcPack::class)->all()->pluck('path')->all())->toContain(CERT.'001 HC/Badge.png');
});

test('adding is refused for a name already in that place and for anyone but the media manager', function () {
    Livewire::actingAs($this->manager)->test(PACK)
        ->set('newGroup', 'cert')
        ->set('newFile', validUpload('Cert Template.pdf'))
        ->call('addFile')
        ->assertHasErrors('newFile');

    Livewire::actingAs($this->member)->test(PACK)
        ->set('newGroup', 'cert')
        ->set('newFile', validUpload('Other.pdf'))
        ->call('addFile')
        ->assertForbidden();

    expect(MediaPackFile::query()->count())->toBe(0);
});

test('a replacement of the same kind keeps the place, another kind takes the name and retires the old file', function () {
    Livewire::actingAs($this->manager)->test(PACK)
        ->call('startReplace', CERT.'Cert Template.pdf')
        ->set('replacement', validUpload('new.pdf'))
        ->call('replaceFile')
        ->assertHasNoErrors()
        ->assertSet('replacing', '');

    $same = MediaPackFile::query()->where('path', CERT.'Cert Template.pdf')->sole();
    expect($same->removed)->toBeFalse()->and($same->stored)->not->toBeNull();

    Livewire::actingAs($this->manager)->test(PACK)
        ->call('startReplace', CERT.'Cert Other.pdf')
        ->set('replacement', validUpload('new.png'))
        ->call('replaceFile')
        ->assertHasNoErrors();

    expect(MediaPackFile::query()->where('path', CERT.'Cert Other.pdf')->sole()->removed)->toBeTrue()
        ->and(MediaPackFile::query()->where('path', CERT.'Cert Other.png')->sole()->removed)->toBeFalse();
});

test('removing takes a file out of the pack but a request that named it still finds it', function () {
    Livewire::actingAs($this->manager)->test(PACK)->call('removeFile', CERT.'Cert Template.pdf');

    $pack = app(HcPack::class);

    expect($pack->all()->pluck('path')->all())->not->toContain(CERT.'Cert Template.pdf')
        ->and($pack->find([CERT.'Cert Template.pdf']))->toHaveCount(1);

    Livewire::actingAs($this->member)->test(PACK)->call('removeFile', CERT.'Cert Other.pdf')->assertForbidden();
});

test('only the media manager sees the management tools', function () {
    Livewire::actingAs($this->manager)->test(PACK)->assertSeeHtml('data-test="pack-add"');
    Livewire::actingAs($this->member)->test(PACK)->assertDontSeeHtml('data-test="pack-add"');
});

/**
 * A stored pack file, decrypted by the download route.
 */
function storedPackFile(object $test): MediaPackFile
{
    return app(HcPackManager::class)->add($test->manager, validUpload('Badge.pdf'), 'cert');
}

test('the team and the media manager download a stored file, decrypted', function (string $who) {
    $row = storedPackFile($this);

    $response = $this->actingAs($this->{$who})->get(route('media-requests.pack.file', $row))->assertOk();

    expect($response->streamedContent())->toStartWith('%PDF-');
})->with(['manager', 'member']);

test('a requester downloads only through a delivered pack request that names the file', function () {
    $row = storedPackFile($this);
    $request = MediaRequest::factory()->create([
        'requester_id' => $this->requester->employee_id, 'service' => '000', 'type' => 'pack',
        'status' => S::Delivered, 'pack_files' => [$row->path],
    ]);

    $this->actingAs($this->requester)->get(route('media-requests.pack.file', $row))->assertForbidden();
    $this->actingAs($this->requester)->get(route('media-requests.pack.file', [$row, 'r' => $request->id]))->assertOk();

    $other = userWithRole('Team Member', insertHrEmployee());
    $this->actingAs($other)->get(route('media-requests.pack.file', [$row, 'r' => $request->id]))->assertForbidden();
});

test('a removed file cannot be downloaded', function () {
    $row = storedPackFile($this);
    app(HcPackManager::class)->remove($this->manager, $row->path);

    $this->actingAs($this->manager)->get(route('media-requests.pack.file', $row))->assertNotFound();
});

test('the media manager adds a design source such as .ai or .svg, and an extension outside the list is refused', function () {
    // A Livewire test skips the upload route, so apply what AllowPackUploadTypes sets there for the manager.
    config(['livewire.temporary_file_upload.rules' => AllowPackUploadTypes::rules()]);

    foreach (['Logo.ai', 'Mark.svg'] as $name) {
        Livewire::actingAs($this->manager)->test(PACK)
            ->set('newGroup', 'cert')
            ->set('newFile', UploadedFile::fake()->createWithContent($name, '<svg xmlns="http://www.w3.org/2000/svg"/>'))
            ->call('addFile')
            ->assertHasNoErrors();

        expect(MediaPackFile::query()->where('path', CERT.$name)->sole()->storedPath())->toEndWith('.'.pathinfo($name, PATHINFO_EXTENSION));
    }

    foreach (['run.exe', 'shell.php'] as $name) {
        Livewire::actingAs($this->manager)->test(PACK)
            ->set('newGroup', 'cert')
            ->set('newFile', UploadedFile::fake()->createWithContent($name, 'x'))
            ->call('addFile')
            ->assertHasErrors('newFile');

        expect(MediaPackFile::query()->where('path', CERT.$name)->exists())->toBeFalse();
    }
});

test('a pack file that is not a hub file type downloads as an octet-stream attachment', function () {
    $row = app(HcPackManager::class)->add($this->manager, UploadedFile::fake()->createWithContent('Mark.svg', '<svg onload="alert(1)"/>'), 'cert');

    $response = $this->actingAs($this->member)->get(route('media-requests.pack.file', $row))->assertOk();

    expect($response->headers->get('Content-Type'))->toBe('application/octet-stream')
        ->and($response->headers->get('Content-Disposition'))->toStartWith('attachment')
        ->and($response->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($response->streamedContent())->toBe('<svg onload="alert(1)"/>');
});

test('the upload check takes the pack list for the media manager, the team list for a member, and stays as it is for everyone else', function () {
    $hub = config('livewire.temporary_file_upload.rules');
    $handle = function ($user): array {
        config(['livewire.temporary_file_upload.rules' => test()->hubRules]);
        app(AllowPackUploadTypes::class)->handle(Request::create('/livewire/upload-file', 'POST')->setUserResolver(fn () => $user), fn () => response('ok'));

        return config('livewire.temporary_file_upload.rules');
    };
    $this->hubRules = $hub;

    expect($handle($this->member))->toBe(AllowPackUploadTypes::teamRules())
        ->and($handle($this->requester))->toBe($hub)
        ->and($handle(null))->toBe($hub)
        ->and($handle($this->manager))->toBe(AllowPackUploadTypes::rules())
        ->and(config('livewire.temporary_file_upload.middleware'))->toContain(AllowPackUploadTypes::class);
});

test('with the Media switch on, the add button, group cards and file types are hc-hr components', function () {
    config(['ui-switch.media' => false]);
    expect(Livewire::actingAs($this->manager)->test(PACK)->html())->not->toContain('hc-btn')->not->toContain('rounded-surface');

    config(['ui-switch.media' => true]);
    $page = Livewire::actingAs($this->manager)->test(PACK);
    expect($page->html())->toMatch('/<button[^>]*hc-btn--add[^>]*data-test="pack-add"/')->toContain('rounded-surface border border-line-soft bg-card');

    $page->set('group', 'cert')->assertSeeHtml('hc-tag hc-tag--soft')->assertSee('PDF');
});
