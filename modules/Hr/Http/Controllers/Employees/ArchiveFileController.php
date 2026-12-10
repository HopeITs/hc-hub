<?php

declare(strict_types=1);

namespace Modules\Hr\Http\Controllers\Employees;

use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Modules\Hr\Models\Folder;
use Modules\Hr\Support\Employees\HrMedia;
use Modules\Hr\Support\Employees\OfficePreview;
use stdClass;
use Symfony\Component\HttpFoundation\Response;

/**
 * Preview or download a file kept in an archive folder. The file follows its
 * folder: FolderPolicy::view decides. A Word or Excel file previews as a
 * page of its text (OfficePreview); the others open as they are.
 */
class ArchiveFileController extends Controller
{
    /** What an archive folder may hold. */
    public const ALLOWED_EXTENSIONS = ['pdf', 'jpg', 'jpeg', 'png', 'docx', 'xlsx', 'pptx', 'txt'];

    private const PREVIEWABLE = ['jpg', 'jpeg', 'png', 'pdf'];

    public function preview(int $media, OfficePreview $office): Response
    {
        $file = $this->authorizedFile($media);
        $extension = HrMedia::extension($file);

        if (in_array($extension, OfficePreview::EXTENSIONS, true)) {
            $path = HrMedia::path($file);
            $disk = Storage::disk('hr');
            $path = $path !== null && $disk->exists($path) ? $disk->path($path) : null;

            return response()->view('hr::print.archives.office-preview', [
                'name' => (string) $file->name,
                'preview' => $path === null ? ['available' => false] : $office->read($path, $extension),
                'downloadUrl' => Gate::allows('archives.download') ? route('hr.archives.files.download', $file->id) : null,
            ])->withHeaders([
                'X-Content-Type-Options' => 'nosniff',
                'Cache-Control' => 'private, no-store, max-age=0',
                'X-Frame-Options' => 'SAMEORIGIN',
            ]);
        }

        abort_unless(in_array($extension, self::PREVIEWABLE, true), 404);

        return HrMedia::response($file, inline: true);
    }

    public function download(int $media): Response
    {
        $file = $this->authorizedFile($media);

        abort_unless(in_array(HrMedia::extension($file), self::ALLOWED_EXTENSIONS, true), 404);

        return HrMedia::response($file);
    }

    private function authorizedFile(int $media): stdClass
    {
        $file = HrMedia::find($media);

        abort_if($file === null || $file->model_type !== HrMedia::FOLDER, 404);

        Gate::authorize('view', Folder::query()->findOrFail((int) $file->model_id));

        return $file;
    }
}
