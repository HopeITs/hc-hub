<?php

declare(strict_types=1);

namespace Modules\Inventory\Support;

use App\Enums\MediaCollection;
use App\Models\Media;
use App\Support\StoredFiles;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Modules\Core\Models\User;
use Modules\Inventory\Exceptions\InvalidAssetState;
use Modules\Inventory\Models\Disposal;

/**
 * Putting a supporting document (sale receipt, committee minutes) on a
 * disposal request and taking it off, on the hub's encrypted file storage
 * (collection `Other`). Only while the request is pending, by a user who may
 * request the disposal of that asset (DisposalPolicy::attachFile); a decided
 * request keeps its files for good. The caller validates the upload (type,
 * size, SecureUpload) first.
 */
final class DisposalFiles
{
    /**
     * @throws InvalidAssetState when the request was already decided
     */
    public function attach(Disposal $disposal, User $actor, UploadedFile $upload): Media
    {
        Gate::forUser($actor)->authorize('attachFile', $disposal);

        return DB::transaction(function () use ($disposal, $actor, $upload): Media {
            $locked = $this->lockPending($disposal);
            $media = new Media;

            StoredFiles::save($media, $upload, 'media/inventory/disposals/'.$locked->id, '', [
                'mediable_type' => $locked->getMorphClass(),
                'mediable_id' => $locked->id,
                'collection' => MediaCollection::Other,
                'uploaded_at' => now(),
                'uploaded_by' => $actor->id,
            ], [], 'disposal file');

            return $media;
        });
    }

    /**
     * Remove one file. It must belong to the disposal (a media id of another
     * record is a 404).
     *
     * @throws InvalidAssetState when the request was already decided
     */
    public function remove(Disposal $disposal, User $actor, int $mediaId): void
    {
        Gate::forUser($actor)->authorize('attachFile', $disposal);

        DB::transaction(function () use ($disposal, $mediaId): void {
            $locked = $this->lockPending($disposal);
            $media = $locked->files()->whereKey($mediaId)->firstOrFail();
            [$disk, $path, $id] = [$media->disk, $media->path, $media->id];

            $media->delete();

            DB::afterCommit(fn () => StoredFiles::forget($disk, $path, 'disposal file', ['media_id' => $id]));
        });
    }

    /**
     * The disposal row, locked, which must still be pending.
     */
    private function lockPending(Disposal $disposal): Disposal
    {
        $locked = Disposal::query()->lockForUpdate()->findOrFail($disposal->id);

        if (! $locked->isPending()) {
            throw InvalidAssetState::disposalDecided();
        }

        return $locked;
    }
}
