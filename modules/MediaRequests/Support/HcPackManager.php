<?php

declare(strict_types=1);

namespace Modules\MediaRequests\Support;

use App\Support\StoredFiles;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Modules\Core\Models\User;
use Modules\MediaRequests\Models\MediaPackFile;

/**
 * The media manager's changes to HC_PACK: add a file, replace one with a newer
 * version, or take one out. An uploaded file is encrypted at rest on the private
 * disk (StoredFiles) and only the extensions in media-requests.pack_extensions are accepted; the drive's
 * files are never touched. media_pack_files has no key column, so `stored`
 * holds "keyid|path" (MediaPackFile::storedPath / storedKeyId).
 */
final class HcPackManager
{
    public function __construct(private readonly HcPack $pack, private readonly MediaTeam $team) {}

    /**
     * Add a new file to a group's folder, and an optional sub-folder under it.
     */
    public function add(User $user, UploadedFile $file, string $group, string $folder = ''): MediaPackFile
    {
        $this->authorize($user);

        $base = collect(HcPack::GROUPS)->first(fn (array $entry): bool => $entry[0] === $group)[1] ?? throw ValidationException::withMessages(['newGroup' => __('media_requests_reports.pack.manage.need_group')]);
        $folder = trim(collect(preg_split('#[\\\\/]+#', $folder) ?: [])->map(fn (string $part): string => $this->clean($part))->filter()->implode('/'), '/');
        $path = $base.'/'.($folder !== '' ? $folder.'/' : '').$this->clean($file->getClientOriginalName());

        if ($this->pack->all()->contains('path', $path)) {
            throw ValidationException::withMessages(['newFile' => __('media_requests_reports.pack.manage.exists')]);
        }

        return $this->keep($user, $path, $file);
    }

    /**
     * Replace a file with a newer version. The same kind of file takes the same
     * place; another kind takes the old name with its own extension and the old
     * one is taken out.
     */
    public function replace(User $user, string $path, UploadedFile $file): MediaPackFile
    {
        $this->authorize($user);

        $old = $this->pack->all()->firstWhere('path', $path) ?? throw ValidationException::withMessages(['replacement' => __('media_requests_reports.pack.manage.gone')]);
        $extension = strtolower($file->getClientOriginalExtension());
        $newPath = $extension === $old['ext'] ? $path : (string) preg_replace('/\.[^.\/]+$/', '', $path).'.'.$extension;

        if ($newPath !== $path) {
            $this->remove($user, $path);
        }

        return $this->keep($user, $newPath, $file);
    }

    /**
     * Take a file out of the pack; requests made earlier still name it.
     */
    public function remove(User $user, string $path): void
    {
        $this->authorize($user);

        $row = MediaPackFile::query()->firstOrNew(['path' => $path]);
        $this->forgetStored($row);
        $row->fill(['stored' => null, 'removed' => true, 'employee_id' => $user->employee_id])->save();

        app()->forgetInstance(HcPack::class);
    }

    private function keep(User $user, string $path, UploadedFile $file): MediaPackFile
    {
        $extension = strtolower($file->getClientOriginalExtension());

        if (! in_array($extension, config('media-requests.pack_extensions'), true)) {
            throw ValidationException::withMessages(['newFile' => __('media_requests_reports.pack.manage.type')]);
        }

        $row = MediaPackFile::query()->firstOrNew(['path' => $path]);
        $this->forgetStored($row);

        $disk = 'hc-pack/'.Str::uuid().'/'.Str::random(40).'.'.$extension;
        $keyId = StoredFiles::putEncrypted('local', $disk, (string) $file->get());

        $row->fill(['stored' => $keyId.'|'.$disk, 'size' => (int) $file->getSize(), 'removed' => false, 'employee_id' => $user->employee_id]);
        $row->save();

        if ($file instanceof TemporaryUploadedFile) {
            rescue(fn () => $file->delete(), report: false);
        }

        app()->forgetInstance(HcPack::class);

        return $row;
    }

    private function forgetStored(MediaPackFile $row): void
    {
        $path = $row->storedPath();

        if ($path !== null) {
            StoredFiles::forget('local', $path, 'pack file', ['path' => $row->path]);
            Storage::disk('local')->deleteDirectory(dirname($path));
        }
    }

    /**
     * A file or folder name safe on every system: no path parts, none of the characters drives refuse.
     */
    private function clean(string $name): string
    {
        return trim((string) preg_replace(['#[\\\\/:*?"<>|\x00-\x1F]+#u', '/\s+/u'], ['_', ' '], basename($name)), ' ._');
    }

    private function authorize(User $user): void
    {
        abort_unless($this->team->canManage($user), 403);
    }
}
