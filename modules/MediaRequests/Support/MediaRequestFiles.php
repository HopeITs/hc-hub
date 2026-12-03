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
use Modules\Core\Models\User;
use Modules\MediaRequests\Models\MediaRequest;

/**
 * Putting files on a request and taking them off, on the hub's file storage.
 *
 * Three groups, each its own media collection: the requester's brief
 * (needs `attach`), the team's drafts and results (need `work`). Files are
 * encrypted and stored by StoredFiles under MediaFolders; the stored names
 * are what MediaRequestWorkflow::shareDraft / sendResult take as $fileNames.
 * Only the types the hub stores (FileType) can be uploaded.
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
        $types = implode(',', FileType::values());

        Validator::make(['files' => $uploads], [
            'files' => ['array', 'max:'.(int) config('media-requests.files.max_per_upload', 10)],
            'files.*' => ['bail', 'file', 'max:'.(int) config('media-requests.files.max_kb', 51200), 'mimes:'.$types, 'extensions:'.$types, new SecureUpload],
        ])->validate();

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
