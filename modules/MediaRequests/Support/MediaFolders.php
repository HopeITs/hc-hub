<?php

declare(strict_types=1);

namespace Modules\MediaRequests\Support;

use Modules\MediaRequests\Models\MediaRequest;

/**
 * Where a request's files go on the private disk:
 *
 *   media-requests/001_HC/001_ALP/MR-001-26-0005/
 *
 * program code_slug / city code_slug / request reference, each safe for any
 * file system. StoredFiles adds the random file name. The root is read from
 * media-requests.files.root.
 */
final class MediaFolders
{
    /**
     * The directory for a request, root included.
     */
    public static function directoryFor(MediaRequest $request): string
    {
        return self::directory(
            $request->program?->code,
            $request->program?->slug,
            $request->city?->code,
            $request->city?->slug,
            $request->reference,
            $request->id,
        );
    }

    /**
     * Program / city / reference folders from plain values; an unknown program
     * or city is "000_NONE", an empty reference "request-<id>".
     */
    public static function directory(?string $programCode, ?string $programSlug, ?string $cityCode, ?string $citySlug, ?string $reference, int $requestId): string
    {
        $part = fn (?string $code, ?string $slug): string => self::safe(trim(($code ?? '').'_'.($slug ?? ''), '_')) ?: '000_NONE';
        $root = trim((string) config('media-requests.files.root', 'media-requests'), '/');

        return $root.'/'.$part($programCode, $programSlug).'/'.$part($cityCode, $citySlug).'/'.(self::safe((string) $reference) ?: 'request-'.$requestId);
    }

    private static function safe(string $name): string
    {
        return trim(preg_replace('/[^A-Za-z0-9._-]+/', '_', $name) ?? '', '._');
    }
}
