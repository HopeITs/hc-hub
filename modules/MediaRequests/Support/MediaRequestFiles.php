<?php

declare(strict_types=1);

namespace Modules\MediaRequests\Support;

use App\Enums\FileType;
use App\Enums\MediaCollection;
use App\Models\Media;
use App\Rules\SecureUpload;
use App\Support\StoredFiles;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Modules\Core\Models\User;
use Modules\MediaRequests\Models\MediaRequest;

/**
 * Putting files on a request and taking them off, on the hub's file storage.
 *
 * Three groups, each its own media collection: the requester's brief
 * (needs `attach`), the team's drafts and results (need `work`). Files are
 * encrypted and stored by StoredFiles under MediaFolders; the stored names
 * are what MediaRequestWorkflow::shareDraft / sendResult take as $fileNames.
 * The brief takes the hub upload types (FileType::values()); drafts and
 * results also take the design sources in media-requests.open_files, which
 * are only ever downloaded, never shown in the page.
 */
final class MediaRequestFiles
{
    /** The ability each group needs on the request. */
    private const ABILITIES = [
        'brief' => 'attach',
        'draft' => 'work',
        'result' => 'work',
    ];

    /**
     * Store uploads in one group.
     *
     * @param  'brief'|'draft'|'result'  $group
     * @param  list<UploadedFile>  $uploads
     * @return list<string> the display names of the stored files
     */
    public function attach(MediaRequest $request, User $actor, string $group, array $uploads): array
    {
        Gate::forUser($actor)->authorize(self::ABILITIES[$group], $request);

        $uploads = array_values(array_filter($uploads, fn (mixed $file): bool => $file instanceof UploadedFile));
        $hubTypes = FileType::values();
        $allowed = implode(',', self::extensionsFor($group));
        $rules = ['files' => ['array', 'max:'.(int) config('media-requests.files.max_per_upload', 10)]];

        // `mimes` reads the content's type, which a design source does not have
        // reliably, so it guards the hub types only; `extensions` bounds them all.
        foreach ($uploads as $index => $upload) {
            $rules['files.'.$index] = [
                'bail', 'file', 'max:'.(int) config('media-requests.files.max_kb', 51200),
                ...(in_array(Str::lower($upload->getClientOriginalExtension()), $hubTypes, true) ? ['mimes:'.implode(',', $hubTypes)] : []),
                'extensions:'.$allowed, new SecureUpload,
            ];
        }

        Validator::make(['files' => $uploads], $rules)->validate();

        $request->loadMissing(['program', 'city']);
        $directory = MediaFolders::directoryFor($request);
        $collection = self::collectionFor($group);

        return DB::transaction(function () use ($request, $actor, $uploads, $directory, $collection): array {
            $names = [];

            foreach ($uploads as $upload) {
                $media = new Media;

                StoredFiles::save($media, $upload, $directory, '', [
                    'mediable_type' => $request->getMorphClass(),
                    'mediable_id' => $request->id,
                    'collection' => $collection,
                    'uploaded_at' => now(),
                    'uploaded_by' => $actor->id,
                ], [], 'media request file');

                $names[] = $media->original_name;
            }

            return $names;
        });
    }

    /**
     * Remove one file; it must belong to the request (BOLA) and the actor
     * must be allowed to add to that group.
     */
    public function remove(MediaRequest $request, User $actor, int $mediaId): void
    {
        $media = $request->files()->whereKey($mediaId)->firstOrFail();
        $group = self::groupOf($media->collection);

        Gate::forUser($actor)->authorize(self::ABILITIES[$group], $request);

        DB::transaction(function () use ($media): void {
            [$disk, $path, $id] = [$media->disk, $media->path, $media->id];

            $media->delete();

            DB::afterCommit(fn () => StoredFiles::forget($disk, $path, 'media request file', ['media_id' => $id]));
        });
    }

    /**
     * The extensions a group accepts: the hub upload types, and for the
     * team's groups also the open (design source) files.
     *
     * @param  'brief'|'draft'|'result'  $group
     * @return list<string>
     */
    public static function extensionsFor(string $group): array
    {
        return self::ABILITIES[$group] === 'work'
            ? [...FileType::values(), ...self::openFiles()]
            : FileType::values();
    }

    /**
     * The configured open files, kept to those FileType can store.
     *
     * @return list<string>
     */
    public static function openFiles(): array
    {
        $sources = array_map(
            fn (FileType $type): string => $type->value,
            array_filter(FileType::cases(), fn (FileType $type): bool => $type->isDesignSource()),
        );

        return array_values(array_intersect((array) config('media-requests.open_files', []), $sources));
    }

    public static function collectionFor(string $group): MediaCollection
    {
        return match ($group) {
            'brief' => MediaCollection::MediaRequestBrief,
            'draft' => MediaCollection::MediaRequestDraft,
            'result' => MediaCollection::MediaRequestResult,
        };
    }

    /**
     * @return 'brief'|'draft'|'result'
     */
    public static function groupOf(MediaCollection $collection): string
    {
        return match ($collection) {
            MediaCollection::MediaRequestBrief => 'brief',
            MediaCollection::MediaRequestDraft => 'draft',
            MediaCollection::MediaRequestResult => 'result',
            default => throw new \InvalidArgumentException('Not a media request collection.'),
        };
    }
}
