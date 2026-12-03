<?php

declare(strict_types=1);

namespace Modules\MediaRequests\Http\Controllers;

use App\Enums\FileType;
use App\Exceptions\UnreadableStoredFile;
use App\Http\Controllers\Controller;
use App\Support\StoredFiles;
use App\Support\UploadName;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Modules\MediaRequests\Enums\MediaRequestStatus;
use Modules\MediaRequests\Models\MediaPackFile;
use Modules\MediaRequests\Models\MediaRequest;
use Modules\MediaRequests\Support\MediaTeam;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * A HC_PACK file kept in the app, decrypted for the team and the media
 * manager, or for the requester of a delivered pack request that names it
 * (`?r=` the request, which they must be allowed to view).
 */
final class PackFileDownloadController extends Controller
{
    public function __invoke(Request $http, MediaPackFile $file, MediaTeam $team): StreamedResponse
    {
        $path = $file->storedPath();

        abort_if($file->removed || $path === null || ! Storage::disk('local')->exists($path), 404);

        $user = $http->user();

        if (! $team->isMember($user) && ! $team->canManage($user)) {
            $request = MediaRequest::query()->find($http->integer('r'));

            abort_unless($request !== null
                && $request->isPack()
                && $request->status === MediaRequestStatus::Delivered
                && in_array($file->path, $request->pack_files ?? [], true), 403);

            Gate::authorize('view', $request);
        }

        try {
            return StoredFiles::stream(
                'local',
                $path,
                $file->storedKeyId(),
                UploadName::clean(basename($file->path)),
                FileType::tryFrom(strtolower(pathinfo($file->path, PATHINFO_EXTENSION))) ?? FileType::Pdf,
                ['X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store, max-age=0'],
            );
        } catch (UnreadableStoredFile $exception) {
            throw $exception->forRow('media_pack_files', $file->id);
        }
    }
}
