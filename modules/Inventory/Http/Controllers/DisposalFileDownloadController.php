<?php

declare(strict_types=1);

namespace Modules\Inventory\Http\Controllers;

use App\Enums\FileType;
use App\Enums\MediaCollection;
use App\Exceptions\UnreadableStoredFile;
use App\Http\Controllers\Controller;
use App\Models\Media;
use App\Support\StoredFiles;
use App\Support\UploadName;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Modules\Inventory\Models\Disposal;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * A disposal's documents (sale receipt, committee minutes) are read back only
 * through here, decrypted after the disposal's own checks: it must be in the
 * user's scope (404 otherwise), viewable and, as sale papers carry the price,
 * open to the viewers of the price or the requester (403), and the file must belong to
 * it (404). `?view=1` shows a picture or PDF in the page instead of
 * downloading it.
 */
final class DisposalFileDownloadController extends Controller
{
    /** Types the browser may show in the page. */
    private const VIEWABLE = [FileType::Jpg, FileType::Png, FileType::Pdf];

    public function __invoke(Request $http, int $disposal, int $media): StreamedResponse
    {
        $record = Disposal::query()->visibleTo(Auth::user())->findOrFail($disposal);

        Gate::authorize('view', $record);
        Gate::authorize('viewFiles', $record);

        $file = $record->files()->where('collection', MediaCollection::Other->value)->whereKey($media)->firstOrFail();

        return $this->stream($file, $http->boolean('view'));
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
