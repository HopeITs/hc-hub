<?php

declare(strict_types=1);

namespace Modules\MediaRequests\Http\Controllers;

use App\Enums\FileType;
use App\Enums\MediaCollection;
use App\Exceptions\UnreadableStoredFile;
use App\Http\Controllers\Controller;
use App\Models\Media;
use App\Support\StoredFiles;
use App\Support\UploadName;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Modules\MediaRequests\Enums\MediaRequestStatus;
use Modules\MediaRequests\Models\MediaRequest;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * A request's files are read back only through here, decrypted after
 * MediaRequestPolicy::view on the request (the file must belong to it).
 * `?view=1` shows a picture or PDF in the page instead of downloading it.
 */
final class RequestFileDownloadController extends Controller
{
    /** Types the browser may show in the page. */
    private const VIEWABLE = [FileType::Jpg, FileType::Png, FileType::Pdf];

    public function download(Request $http, MediaRequest $mediaRequest, Media $media): StreamedResponse
    {
        Gate::authorize('view', $mediaRequest);

        abort_unless($media->mediable_type === $mediaRequest->getMorphClass()
            && $media->mediable_id === $mediaRequest->id
            && $media->collection->isMediaRequestOnly(), 404);

        return $this->stream($media, $http->boolean('view'));
    }

    /**
     * A delivered design picture for the "Latest designs" slideshow, shown to
     * anyone signed in: only a picture the team sent as the result of a
     * delivered request. Nothing else of the request is given out.
     */
    public function showcase(Media $media): StreamedResponse
    {
        $request = $media->mediable;

        abort_unless($request instanceof MediaRequest
            && $request->status === MediaRequestStatus::Delivered
            && $media->collection === MediaCollection::MediaRequestResult
            && in_array($media->type, [FileType::Jpg, FileType::Png], true), 404);

        return $this->stream($media, true)->setPrivate()->setMaxAge(3600);
    }

    private function stream(Media $media, bool $inline): StreamedResponse
    {
        abort_unless(Storage::disk($media->disk)->exists($media->path), 404);

        $inline = $inline && in_array($media->type, self::VIEWABLE, true);

        try {
            return StoredFiles::stream(
                $media->disk,
                $media->path,
                $media->encryption_key_id,
                UploadName::clean($media->original_name),
                $media->type,
                ['X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store, max-age=0'],
                $inline ? 'inline' : 'attachment',
            );
        } catch (UnreadableStoredFile $exception) {
            throw $exception->forRow('media', $media->id);
        }
    }
}
