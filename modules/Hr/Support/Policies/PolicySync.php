<?php

declare(strict_types=1);

namespace Modules\Hr\Support\Policies;

use Modules\Hr\Models\Folder;
use Modules\Hr\Models\PolicyDocument;
use Modules\Hr\Support\Employees\HrMedia;
use Modules\Hr\Support\Policies\Jobs\ReadPolicyFile;
use stdClass;

/**
 * Keeps the policies in step with the files of the policy library folder.
 * ManageArchive calls it on every upload, rename and deletion, so working in
 * the archives is all it takes.
 *
 *  - A PDF, Word or text file arriving is a new policy, read in the background
 *    (ReadPolicyFile). Until then it shows as "being read" to HR only.
 *  - Replacing a file keeps the policy, its settings and its agreements; the old
 *    text stays readable until the new one is in, then the version moves on and
 *    everyone who had agreed is asked again.
 *  - Renaming the file renames the policy; deleting it deletes the policy.
 */
final class PolicySync
{
    public const COLLECTION = 'archived_files';

    public function __construct(private readonly PolicyFolder $folder) {}

    public function isPolicyFile(stdClass $media): bool
    {
        if ($media->model_type !== HrMedia::FOLDER || $media->collection_name !== self::COLLECTION) {
            return false;
        }

        return PolicyFolder::isReadable(HrMedia::extension($media))
            && $this->folder->contains(Folder::query()->find((int) $media->model_id));
    }

    public function added(int $mediaId): void
    {
        $media = HrMedia::find($mediaId);

        if ($media === null || ! $this->isPolicyFile($media) || PolicyDocument::query()->where('media_id', $mediaId)->exists()) {
            return;
        }

        $document = PolicyDocument::query()->create([
            'media_id' => $mediaId,
            'title' => $this->title($media),
            'mime_type' => $media->mime_type,
            'read_status' => PolicyDocument::READING,
        ]);

        ReadPolicyFile::dispatch($document->id)->afterCommit();
    }

    /** The new file takes over the policy; the old file goes. */
    public function replace(PolicyDocument $document, int $newMediaId): void
    {
        $new = HrMedia::find($newMediaId);

        if ($new === null) {
            return;
        }

        $oldMediaId = $document->media_id;

        $document->forceFill([
            'media_id' => $newMediaId,
            'title' => $this->title($new),
            'mime_type' => $new->mime_type,
            'read_status' => PolicyDocument::READING,
            'read_error' => null,
        ])->save();

        if ($oldMediaId !== null && $oldMediaId !== $newMediaId) {
            HrMedia::delete($oldMediaId);
        }

        ReadPolicyFile::dispatch($document->id, newVersion: true)->afterCommit();
    }

    public function renamed(int $mediaId): void
    {
        $media = HrMedia::find($mediaId);

        if ($media !== null) {
            PolicyDocument::query()->where('media_id', $mediaId)->update(['title' => $this->title($media)]);
        }
    }

    /** Before the file goes: its policy goes with it. */
    public function deleted(int $mediaId): void
    {
        PolicyDocument::query()->where('media_id', $mediaId)->delete();
    }

    private function title(stdClass $media): string
    {
        $name = (string) $media->name;

        return trim(preg_replace('/\.[A-Za-z0-9]{1,5}$/', '', $name) ?: $name);
    }
}
