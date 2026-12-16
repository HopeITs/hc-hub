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
use Modules\Inventory\Models\Asset;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * An asset's files are read back only through here, decrypted after the
 * asset's own checks: the asset must be in the user's scope (404 otherwise)
 * and viewable (403), the file must belong to it (404), and a document
 * (it may be the invoice, which shows the price) also needs `update` (403).
 * `?view=1` shows a picture or PDF in the page instead of downloading it.
 */
final class AssetFileDownloadController extends Controller
{
    /** Types the browser may show in the page. */
    private const VIEWABLE = [FileType::Jpg, FileType::Png, FileType::Pdf];

    public function __invoke(Request $http, int $asset, int $media): StreamedResponse
    {
        $record = Asset::query()->visibleTo(Auth::user())->findOrFail($asset);

        Gate::authorize('view', $record);

        $file = $record->files()
            ->whereIn('collection', [MediaCollection::Photo->value, MediaCollection::Other->value])
            ->whereKey($media)
            ->firstOrFail();

        if ($file->collection === MediaCollection::Other) {
            Gate::authorize('update', $record);
        }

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
