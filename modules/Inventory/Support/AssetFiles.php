<?php

declare(strict_types=1);

namespace Modules\Inventory\Support;

use App\Enums\MediaCollection;
use App\Models\Media;
use App\Support\StoredFiles;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;
use Modules\Core\Models\User;
use Modules\Inventory\Models\Asset;

/**
 * Putting a file on an asset and taking it off, on the hub's encrypted file
 * storage. Two collections: photos (`Photo`) and documents such as the
 * invoice (`Other`). Both need `update` on the asset; the caller validates
 * the upload (type, size, SecureUpload) first.
 */
final class AssetFiles
{
    /**
     * Store one upload on the asset in $collection (`Photo` or `Other`).
     */
    public function attach(Asset $asset, User $actor, MediaCollection $collection, UploadedFile $upload): Media
    {
        Gate::forUser($actor)->authorize('update', $asset);

        if (! in_array($collection, [MediaCollection::Photo, MediaCollection::Other], true)) {
            throw new InvalidArgumentException('An asset holds photos and documents only.');
        }

        return DB::transaction(function () use ($asset, $actor, $collection, $upload): Media {
            $media = new Media;

            StoredFiles::save($media, $upload, 'media/inventory/assets/'.$asset->id, '', [
                'mediable_type' => $asset->getMorphClass(),
                'mediable_id' => $asset->id,
                'collection' => $collection,
                'uploaded_at' => now(),
                'uploaded_by' => $actor->id,
            ], [], 'asset file');

            return $media;
        });
    }

    /**
     * Remove one file. It must belong to the asset (a media id of another
     * record is a 404) and the actor must be allowed to update the asset.
     */
    public function remove(Asset $asset, User $actor, int $mediaId): void
    {
        Gate::forUser($actor)->authorize('update', $asset);

        $media = $asset->files()->whereKey($mediaId)->firstOrFail();

        DB::transaction(function () use ($media): void {
            [$disk, $path, $id] = [$media->disk, $media->path, $media->id];

            $media->delete();

            DB::afterCommit(fn () => StoredFiles::forget($disk, $path, 'asset file', ['media_id' => $id]));
        });
    }
}
