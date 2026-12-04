<?php

use App\Enums\FileType;
use App\Enums\MediaCollection;
use App\Models\Activity;
use App\Models\Media;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Modules\Core\Models\Program;
use Modules\Core\Models\User;
use Modules\MediaRequests\Enums\MediaRequestStatus as S;
use Modules\MediaRequests\Http\Middleware\AllowPackUploadTypes;
use Modules\MediaRequests\Models\MediaPackFile;
use Modules\MediaRequests\Models\MediaRequest;
use Modules\MediaRequests\Support\HcPack;
use Modules\MediaRequests\Support\MediaRequestFiles;
use Modules\MediaRequests\Support\MediaTeam;

/*
| Request files and pack files on hub storage (M06): upload per group,
| listing, authorised and forbidden downloads, removal, the pack index.
*/

/**
 * A request in progress with its personas: the requester, the assignee
 * (`member`), another team member and an outsider.
 *
 * @param  array<string, mixed>  $attributes
 * @return array{request: MediaRequest, users: array<string, User>}
 */
function filesScenario(array $attributes = []): array
{
    Storage::fake('local');

    $users = [
        'requester' => userWithRole('Team Member', insertHrEmployee()),
        'member' => userWithRole('Media Team', insertHrEmployee()),
        'other' => userWithRole('Media Team', insertHrEmployee()),
        'outsider' => userWithRole('Team Member', insertHrEmployee()),
    ];

    $request = Activity::withoutRecording(fn (): MediaRequest => MediaRequest::factory()->create([
        'requester_id' => $users['requester']->employee_id,
        'program_id' => Program::factory()->create(['code' => '002', 'slug' => 'MP'])->id,
        'assignee_id' => $users['member']->employee_id,
        'status' => S::InProgress,
        ...$attributes,
    ]));

    app(MediaTeam::class)->flush();

    return ['request' => $request, 'users' => $users];
}

it('stores the requester brief encrypted on hub storage and lists it per group', function (): void {
    ['request' => $request, 'users' => $users] = filesScenario();

    $names = app(MediaRequestFiles::class)->attach($request, $users['requester'], 'brief', [validUpload('brief.pdf'), validUpload('logo.png')]);

    expect($names)->toBe(['brief.pdf', 'logo.png']);

    $files = $request->filesIn('brief')->get();
    expect($files)->toHaveCount(2)
        ->and($files->first()->collection)->toBe(MediaCollection::MediaRequestBrief)
        ->and($files->first()->encryption_key_id)->not->toBeNull()
        ->and($files->first()->uploaded_by)->toBe($users['requester']->id)
        ->and($files->first()->path)->toStartWith('media-requests/002_MP/000_NONE/'.$request->reference.'/');

    Storage::disk('local')->assertExists($files->first()->path);
    expect($request->filesIn('draft')->count())->toBe(0)
        ->and($request->filesIn('result')->count())->toBe(0);
});

it('lets the assignee store drafts and results in their own groups', function (): void {
    ['request' => $request, 'users' => $users] = filesScenario();
    $files = app(MediaRequestFiles::class);

    $files->attach($request, $users['member'], 'draft', [validUpload('draft.png')]);
    $files->attach($request, $users['member'], 'result', [validUpload('final.pdf'), validUpload('final.jpg')]);

    expect($request->filesIn('draft')->count())->toBe(1)
        ->and($request->filesIn('result')->count())->toBe(2)
        ->and($request->files()->count())->toBe(3);
});

it('refuses uploads from people who may not add to that group', function (string $group, string $persona): void {
    ['request' => $request, 'users' => $users] = filesScenario();

    expect(fn () => app(MediaRequestFiles::class)->attach($request, $users[$persona], $group, [validUpload('a.pdf')]))
        ->toThrow(AuthorizationException::class);

    expect(Media::query()->count())->toBe(0);
})->with([
    'outsider brief' => ['brief', 'outsider'],
    'requester draft' => ['draft', 'requester'],
    'other member result' => ['result', 'other'],
]);

it('refuses a file type the hub does not store', function (): void {
    ['request' => $request, 'users' => $users] = filesScenario();

    expect(fn () => app(MediaRequestFiles::class)->attach($request, $users['requester'], 'brief', [validUpload('design.pdf'), UploadedFile::fake()->createWithContent('logo.svg', '<svg/>')]))
        ->toThrow(ValidationException::class);

    expect(Media::query()->count())->toBe(0);
});

it('stores a design source the team attaches to a draft or result, and the requester downloads it as an attachment', function (string $group, string $name): void {
    ['request' => $request, 'users' => $users] = filesScenario();

    app(MediaRequestFiles::class)->attach($request, $users['member'], $group, [UploadedFile::fake()->createWithContent($name, '<script>alert(1)</script>')]);

    $media = $request->filesIn($group)->sole();
    $extension = pathinfo($name, PATHINFO_EXTENSION);

    expect($media->type)->toBe(FileType::from($extension))
        ->and($media->path)->toEndWith('.'.$extension)
        ->and($media->encryption_key_id)->not->toBeNull();
    Storage::disk('local')->assertExists($media->path);

    $response = $this->actingAs($users['requester'])->get(route('media-requests.files.download', [$request, $media]).'?view=1')->assertOk();

    expect($response->headers->get('Content-Type'))->toBe('application/octet-stream')
        ->and($response->headers->get('Content-Disposition'))->toBe('attachment; filename='.$name)
        ->and($response->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($response->streamedContent())->toBe('<script>alert(1)</script>');
})->with([
    'psd draft' => ['draft', 'cover.psd'],
    'ai result' => ['result', 'logo.ai'],
]);

it('keeps design sources out of the requester brief', function (): void {
    ['request' => $request, 'users' => $users] = filesScenario();

    expect(fn () => app(MediaRequestFiles::class)->attach($request, $users['requester'], 'brief', [UploadedFile::fake()->createWithContent('cover.psd', '8BPS')]))
        ->toThrow(ValidationException::class);

    expect(Media::query()->count())->toBe(0);
});

it('refuses programs and scripts in every group', function (string $group, string $persona, string $name): void {
    ['request' => $request, 'users' => $users] = filesScenario();

    expect(fn () => app(MediaRequestFiles::class)->attach($request, $users[$persona], $group, [UploadedFile::fake()->createWithContent($name, 'MZ')]))
        ->toThrow(ValidationException::class);

    expect(Media::query()->count())->toBe(0);
})->with([
    'brief exe' => ['brief', 'requester', 'run.exe'],
    'brief php' => ['brief', 'requester', 'shell.php'],
    'draft exe' => ['draft', 'member', 'run.exe'],
    'draft php' => ['draft', 'member', 'shell.php'],
    'result exe' => ['result', 'member', 'run.exe'],
    'result php' => ['result', 'member', 'shell.php'],
]);

it('lets a team member temporarily upload a design source while the hub check still refuses it', function (): void {
    ['users' => $users] = filesScenario();
    $handle = function (User $user): array {
        config(['livewire.temporary_file_upload.rules' => test()->hubRules]);
        app(AllowPackUploadTypes::class)->handle(Request::create('/livewire/upload-file', 'POST')->setUserResolver(fn () => $user), fn () => response('ok'));

        return config('livewire.temporary_file_upload.rules');
    };
    $this->hubRules = config('livewire.temporary_file_upload.rules');
    $passes = fn (array $rules, string $name): bool => Validator::make(['file' => UploadedFile::fake()->createWithContent($name, '8BPS')], ['file' => $rules])->passes();

    $memberRules = $handle($users['member']);
    $requesterRules = $handle($users['requester']);

    expect($memberRules)->toContain('max:'.config('media-requests.files.max_kb'))
        ->and($passes($memberRules, 'cover.psd'))->toBeTrue()
        ->and($passes($memberRules, 'run.exe'))->toBeFalse()
        ->and($requesterRules)->toBe($this->hubRules)
        ->and($passes($requesterRules, 'cover.psd'))->toBeFalse();
});

it('removes a file from the row and the disk, and only through its own request', function (): void {
    ['request' => $request, 'users' => $users] = filesScenario();
    app(MediaRequestFiles::class)->attach($request, $users['member'], 'result', [validUpload('final.pdf')]);
    $media = $request->filesIn('result')->first();

    $stranger = Activity::withoutRecording(fn () => MediaRequest::factory()->create(['requester_id' => $users['requester']->employee_id]));
    expect(fn () => app(MediaRequestFiles::class)->remove($stranger, $users['member'], $media->id))
        ->toThrow(ModelNotFoundException::class);

    expect(fn () => app(MediaRequestFiles::class)->remove($request, $users['requester'], $media->id))
        ->toThrow(AuthorizationException::class);

    app(MediaRequestFiles::class)->remove($request, $users['member'], $media->id);

    expect(Media::query()->count())->toBe(0);
    Storage::disk('local')->assertMissing($media->path);
});

it('downloads a request file for someone who can view the request', function (): void {
    ['request' => $request, 'users' => $users] = filesScenario();
    app(MediaRequestFiles::class)->attach($request, $users['requester'], 'brief', [validUpload('brief.pdf')]);
    $media = $request->filesIn('brief')->first();
    $url = route('media-requests.files.download', [$request, $media]);

    $response = $this->actingAs($users['member'])->get($url);
    $response->assertOk()->assertDownload('brief.pdf');

    $this->actingAs($users['requester'])->get($url.'?view=1')
        ->assertOk()
        ->assertHeader('Content-Disposition', 'inline; filename=brief.pdf');
});

it('forbids a download to someone who cannot view the request', function (): void {
    ['request' => $request, 'users' => $users] = filesScenario();
    app(MediaRequestFiles::class)->attach($request, $users['requester'], 'brief', [validUpload('brief.pdf')]);
    $media = $request->filesIn('brief')->first();

    $this->actingAs($users['outsider'])->get(route('media-requests.files.download', [$request, $media]))->assertForbidden();
});

it('does not serve a file under another request or another owner', function (): void {
    ['request' => $request, 'users' => $users] = filesScenario();
    app(MediaRequestFiles::class)->attach($request, $users['requester'], 'brief', [validUpload('brief.pdf')]);
    $media = $request->filesIn('brief')->first();
    $mine = Activity::withoutRecording(fn () => MediaRequest::factory()->create(['requester_id' => $users['requester']->employee_id]));
    $project = Media::factory()->create();

    $this->actingAs($users['requester'])->get(route('media-requests.files.download', [$mine, $media]))->assertNotFound();
    $this->actingAs($users['requester'])->get(route('media-requests.files.download', [$request, $project]))->assertNotFound();
});

it('shows a delivered result picture to anyone signed in, and nothing else', function (): void {
    ['request' => $request, 'users' => $users] = filesScenario(['status' => S::Delivered, 'delivered_at' => now()]);
    $files = app(MediaRequestFiles::class);
    Activity::withoutRecording(fn () => $request->update(['status' => S::InProgress]));
    $files->attach($request, $users['member'], 'result', [validUpload('design.png'), validUpload('design.pdf')]);
    $files->attach($request, $users['member'], 'draft', [validUpload('draft.png')]);
    Activity::withoutRecording(fn () => $request->update(['status' => S::Delivered]));

    $png = $request->filesIn('result')->where('type', 'png')->first();
    $pdf = $request->filesIn('result')->where('type', 'pdf')->first();
    $draft = $request->filesIn('draft')->first();

    $this->actingAs($users['outsider'])->get(route('media-requests.files.showcase', $png))->assertOk();
    $this->actingAs($users['outsider'])->get(route('media-requests.files.showcase', $pdf))->assertNotFound();
    $this->actingAs($users['outsider'])->get(route('media-requests.files.showcase', $draft))->assertNotFound();

    Activity::withoutRecording(fn () => $request->update(['status' => S::RequesterReview]));
    $this->actingAs($users['outsider'])->get(route('media-requests.files.showcase', $png))->assertNotFound();
});

/**
 * Points the pack index at a temporary file holding the given rows.
 *
 * @param  list<array{0: string, 1: int}>  $rows
 */
function packIndex(array $rows): HcPack
{
    $path = tempnam(sys_get_temp_dir(), 'pack');
    file_put_contents($path, json_encode($rows));
    config(['media-requests.pack_index' => $path]);

    return new HcPack;
}

it('builds the pack index from a folder', function (): void {
    $root = sys_get_temp_dir().'/hc-pack-'.uniqid();
    mkdir($root.'/001 Logos/001 Projects/001 HC', 0777, true);
    file_put_contents($root.'/001 Logos/001 Projects/001 HC/001_HC.svg', '<svg/>');
    file_put_contents($root.'/Thumbs.db', 'x');
    $target = $root.'-out/index.json';
    config(['media-requests.pack_index' => $target]);

    $this->artisan('media-requests:pack-index', ['path' => $root])->assertSuccessful();

    expect(json_decode((string) file_get_contents($target), true))->toBe([['001 Logos/001 Projects/001 HC/001_HC.svg', 6]]);

    $this->artisan('media-requests:pack-index', ['path' => $root.'-missing'])->assertFailed();
});

it('offers only the newest version of a pack file and applies changes made in the app', function (): void {
    $pack = packIndex([
        ['004 Template/009 Certificate/Cert.pdf', 10],
        ['004 Template/009 Certificate/Cert (2).pdf', 11],
        ['001 Logos/001 Projects/001 HC/001_HC.svg', 5],
        ['001 Logos/001 Projects/001 HC/001_HC.png', 6],
    ]);
    MediaPackFile::factory()->removed()->create(['path' => '001 Logos/001 Projects/001 HC/001_HC.png']);
    MediaPackFile::factory()->create(['path' => '004 Template/009 Certificate/New.pdf', 'stored' => 'hc-pack/x/New.pdf', 'size' => 9]);

    $paths = $pack->all()->pluck('path')->all();

    expect($paths)->toContain('004 Template/009 Certificate/Cert (2).pdf', '001 Logos/001 Projects/001 HC/001_HC.svg', '004 Template/009 Certificate/New.pdf')
        ->not->toContain('004 Template/009 Certificate/Cert.pdf', '001 Logos/001 Projects/001 HC/001_HC.png')
        ->and($pack->find(['001 Logos/001 Projects/001 HC/001_HC.png']))->toHaveCount(1)
        ->and($pack->groupCounts())->toBe(['cert' => 2, 'projects' => 1]);
});

it('searches the pack by group word and file name', function (): void {
    $pack = packIndex([
        ['004 Template/009 Certificate/Certificate A4.pdf', 10],
        ['004 Template/013 Flyers/Flyer.pdf', 10],
    ]);

    expect($pack->search('شهادة')->pluck('group')->all())->toBe(['cert'])
        ->and($pack->search('flyer.pdf')->pluck('name')->all())->toBe(['Flyer.pdf'])
        ->and($pack->suggest('hello there'))->toBeEmpty()
        ->and($pack->detectDonor('Caritas Polska'))->toBe('CP');
});
