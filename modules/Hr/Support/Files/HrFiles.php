<?php

declare(strict_types=1);

namespace Modules\Hr\Support\Files;

use App\Enums\FileType;
use App\Enums\MediaCollection;
use App\Exceptions\FileStorageNotConfigured;
use App\Exceptions\UnreadableStoredFile;
use App\Models\Media;
use App\Support\StoredFiles;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\Hr\Models\AttendanceMonth;
use Modules\Hr\Models\ContractAmendment;
use Modules\Hr\Models\Course;
use Modules\Hr\Models\Education;
use Modules\Hr\Models\Employee;
use Modules\Hr\Models\Experience;
use Modules\Hr\Models\Folder;
use Modules\Hr\Models\News;
use Modules\Hr\Models\RecruitmentInterview;
use Modules\Hr\Models\RecruitmentJobOffer;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * The bytes of HR's files (decision D8): the one place that reads, writes and
 * deletes them.
 *
 * An HR file is a row of `hr_media`, which stays the index every link and
 * list uses (its id, name, owner, collection and custom properties). Its bytes
 * live in one of two places:
 *
 * - the hub's encrypted file store: a `media` row pointing back at it
 *   (media.hr_media_id), AES-256-GCM on the `local` disk under the file key,
 *   so key rotation (security:reencrypt) covers HR's files too;
 * - the original, in the clear on the `hr` disk at <public|private>/<id>/<file>,
 *   where the old HR app put it (hub:copy-hr-files brings those over).
 *
 * With `filesystems.hr_files_encrypted` on (the default) new uploads are
 * stored encrypted only, and a read takes the encrypted copy first and the
 * original when there is no copy yet (hub:move-hr-media copies them). Off is
 * the way back: uploads go to the `hr` disk in the clear again, and a read
 * takes the original first, then the copy, so a file uploaded while it was on
 * stays readable. Originals are never deleted here except with their row.
 *
 * Only rows on the `hr` disk (disk `local` or `public`) are HR's files here; a
 * recruitment applicant's files sit on their own quarantine and clean disks
 * and keep their own pipeline.
 */
final class HrFiles
{
    /**
     * The old app's owner types (hr_media.model_type) and what they are in the
     * hub: the model, whose morph alias becomes media.mediable_type, and what
     * each of its collections becomes. Recruitment rows written by the hub
     * carry the hub's class name, imported ones the old app's.
     *
     * @var array<string, array{model: class-string<Model>, collections: array<string, MediaCollection>}>
     */
    public const array Owners = [
        'App\Models\Employee' => ['model' => Employee::class, 'collections' => ['avatar' => MediaCollection::Avatar, 'attachments' => MediaCollection::EmployeeAttachment]],
        'App\Models\Education' => ['model' => Education::class, 'collections' => ['file' => MediaCollection::Credential]],
        'App\Models\Experience' => ['model' => Experience::class, 'collections' => ['file' => MediaCollection::Credential]],
        'App\Models\Course' => ['model' => Course::class, 'collections' => ['file' => MediaCollection::Credential]],
        'App\Models\Folder' => ['model' => Folder::class, 'collections' => ['archived_files' => MediaCollection::ArchiveFile]],
        'App\Models\News' => ['model' => News::class, 'collections' => ['news-image' => MediaCollection::NewsImage]],
        'App\Models\ContractAmendment' => ['model' => ContractAmendment::class, 'collections' => ['signed' => MediaCollection::SignedAmendment]],
        'App\Models\AttendanceMonth' => ['model' => AttendanceMonth::class, 'collections' => ['signed' => MediaCollection::SignedTimesheet]],
        'App\Models\RecruitmentInterview' => ['model' => RecruitmentInterview::class, 'collections' => [RecruitmentInterview::ATTACHMENTS => MediaCollection::RecruitmentFile]],
        RecruitmentInterview::class => ['model' => RecruitmentInterview::class, 'collections' => [RecruitmentInterview::ATTACHMENTS => MediaCollection::RecruitmentFile]],
        'App\Models\RecruitmentJobOffer' => ['model' => RecruitmentJobOffer::class, 'collections' => [RecruitmentJobOffer::RESPONSE_EVIDENCE => MediaCollection::RecruitmentFile]],
        RecruitmentJobOffer::class => ['model' => RecruitmentJobOffer::class, 'collections' => [RecruitmentJobOffer::RESPONSE_EVIDENCE => MediaCollection::RecruitmentFile]],
    ];

    /**
     * The file extensions an HR file can have in `media` (media.type).
     *
     * @var array<string, FileType>
     */
    public const array FileTypes = [
        'pdf' => FileType::Pdf,
        'docx' => FileType::Docx,
        'xlsx' => FileType::Xlsx,
        'jpg' => FileType::Jpg,
        'jpeg' => FileType::Jpg,
        'png' => FileType::Png,
        'webp' => FileType::Webp,
        'gif' => FileType::Gif,
        'doc' => FileType::Doc,
        'pptx' => FileType::Pptx,
        'txt' => FileType::Txt,
        'eml' => FileType::Eml,
        'msg' => FileType::Msg,
    ];

    /** The disk the encrypted copies are written to. */
    public const string TargetDisk = 'local';

    /** Where the old media library put each of its disks under the `hr` disk's root. */
    private const array DiskFolders = ['public' => 'public', 'local' => 'private'];

    /** Whether new HR files are stored encrypted and reads prefer the copy. */
    public static function encrypts(): bool
    {
        return (bool) config('filesystems.hr_files_encrypted', true);
    }

    /**
     * Where the original sits on the `hr` disk, or null for a row whose disk
     * or file name cannot be one of HR's files.
     */
    public static function originalPath(object $row): ?string
    {
        $folder = self::DiskFolders[(string) $row->disk] ?? null;
        $fileName = (string) $row->file_name;

        if ($folder === null || $fileName === '' || basename($fileName) !== $fileName) {
            return null;
        }

        return $folder.'/'.$row->id.'/'.$fileName;
    }

    public static function extension(object $row): string
    {
        return strtolower(pathinfo((string) $row->file_name, PATHINFO_EXTENSION));
    }

    /**
     * What a row becomes in `media`, or why it cannot: its owner type,
     * collection and extension must all be in the tables above (never guessed).
     *
     * @return array{owner: string|null, model: class-string<Model>|null, collection: MediaCollection|null, type: FileType|null, problem: string|null}
     */
    public static function plan(object $row): array
    {
        $owner = self::Owners[(string) $row->model_type] ?? null;
        $alias = $owner === null ? null : Relation::getMorphAlias($owner['model']);
        $known = $owner !== null && is_string($alias) && $alias !== $owner['model'];
        $collection = $known ? ($owner['collections'][(string) $row->collection_name] ?? null) : null;
        $type = self::FileTypes[self::extension($row)] ?? null;

        return [
            'owner' => $known ? $alias : null,
            'model' => $known ? $owner['model'] : null,
            'collection' => $collection,
            'type' => $type,
            'problem' => match (true) {
                ! $known => 'unknown owner type',
                $collection === null => 'unknown collection',
                $type === null => 'file type not allowed in media',
                default => null,
            },
        ];
    }

    /**
     * Store the bytes of a new file whose hr_media row was just written.
     *
     * Encrypted when the switch is on and the row maps onto `media`; anything
     * else (switch off, a type the tables lack, no signed-in uploader) is
     * written to the `hr` disk as before, so a file is never lost.
     */
    public static function put(object $row, string $bytes, ?int $uploaderId = null): void
    {
        $uploaderId ??= auth()->id();

        if (self::encrypts() && $uploaderId !== null && self::plan($row)['problem'] === null) {
            try {
                self::encryptCopy($row, $bytes, (int) $uploaderId);

                return;
            } catch (FileStorageNotConfigured $exception) {
                report($exception);
            }
        }

        $path = self::originalPath($row) ?? throw new RuntimeException("hr_media #{$row->id} has no usable file name or disk.");

        if (Storage::disk('hr')->put($path, $bytes) !== true) {
            throw new RuntimeException('An HR file could not be written.');
        }
    }

    /**
     * Encrypt the bytes into the hub's store and write the `media` row that
     * points back at the hr_media row. The copy is read back and compared
     * before the row is written; a failed row write removes the file again.
     *
     * @throws FileStorageNotConfigured when the file key is missing
     * @throws RuntimeException when the row cannot be mapped or the copy does not read back
     */
    public static function encryptCopy(object $row, string $bytes, int $uploaderId): Media
    {
        $plan = self::plan($row);

        if ($plan['problem'] !== null || $plan['owner'] === null || $plan['collection'] === null || $plan['type'] === null) {
            throw new RuntimeException("hr_media #{$row->id}: {$plan['problem']}.");
        }

        $target = 'media/hr/'.$plan['owner'].'/'.Str::random(40).'.'.$plan['type']->value;
        $keyId = StoredFiles::putEncrypted(self::TargetDisk, $target, $bytes);

        try {
            if (! hash_equals(hash('sha256', $bytes), hash('sha256', StoredFiles::contents(self::TargetDisk, $target, $keyId)))) {
                throw new RuntimeException('The encrypted copy does not read back as the original.');
            }

            return Media::query()->create([
                'mediable_type' => $plan['owner'],
                'mediable_id' => (int) $row->model_id,
                'collection' => $plan['collection'],
                'disk' => self::TargetDisk,
                'path' => $target,
                'original_name' => StoredFiles::nameWithExtension((string) ($row->name ?: pathinfo((string) $row->file_name, PATHINFO_FILENAME)), $plan['type']),
                'mime_type' => $plan['type']->mimeType(),
                'size' => strlen($bytes),
                'encryption_key_id' => $keyId,
                'type' => $plan['type'],
                'uploaded_at' => $row->created_at ?? now(),
                'uploaded_by' => $uploaderId,
                'hr_media_id' => (int) $row->id,
            ]);
        } catch (Throwable $exception) {
            StoredFiles::forget(self::TargetDisk, $target, 'encrypted HR file', ['hr_media_id' => $row->id]);

            throw $exception;
        }
    }

    /**
     * The file's bytes, or null when neither the copy nor the original can be
     * read. Which one is tried first follows the switch.
     */
    public static function contents(object $row): ?string
    {
        $readers = [fn (): ?string => self::copyContents($row), fn (): ?string => self::originalContents($row)];

        foreach (self::encrypts() ? $readers : array_reverse($readers) as $read) {
            $bytes = $read();

            if ($bytes !== null) {
                return $bytes;
            }
        }

        return null;
    }

    public static function exists(object $row): bool
    {
        if (self::copyOf((int) $row->id) !== null) {
            return true;
        }

        $path = self::originalPath($row);

        return $path !== null && Storage::disk('hr')->exists($path);
    }

    /**
     * The file sent to the browser; 404 when it cannot be read.
     *
     * @param  array<string, string>  $headers
     */
    public static function response(object $row, ?string $downloadName, array $headers, string $disposition = 'attachment'): Response
    {
        $bytes = self::contents($row);

        abort_if($bytes === null, 404);

        return response()->streamDownload(
            function () use ($bytes): void {
                echo $bytes;
            },
            $downloadName ?? (string) $row->file_name,
            ['Content-Length' => (string) strlen($bytes), ...$headers],
            $disposition,
        );
    }

    /**
     * Run $use with a real path to the file (a reader that needs one: office
     * previews, policy text, CV analysis). An encrypted file is decrypted to a
     * private temporary file that is removed afterwards; null when the file
     * cannot be read.
     *
     * @template TResult
     *
     * @param  Closure(string): TResult  $use
     * @return TResult|null
     */
    public static function withLocalPath(object $row, Closure $use): mixed
    {
        $original = self::originalPath($row);

        if ($original !== null && (! self::encrypts() || self::copyOf((int) $row->id) === null) && Storage::disk('hr')->exists($original)) {
            return $use(Storage::disk('hr')->path($original));
        }

        $bytes = self::contents($row);

        if ($bytes === null) {
            return null;
        }

        $directory = storage_path('app/private/hr-file-reads');
        File::ensureDirectoryExists($directory, 0700);
        // A generated name: nothing an uploader typed reaches the reader.
        $path = $directory.DIRECTORY_SEPARATOR.Str::uuid().'.'.preg_replace('/[^a-z0-9]/', '', self::extension($row));

        try {
            File::put($path, $bytes);

            return $use($path);
        } finally {
            File::delete($path);
        }
    }

    /**
     * Remove the file's bytes, the encrypted copy with its `media` row and,
     * unless kept, the original. The hr_media row is the caller's.
     */
    public static function forget(object $row, bool $keepOriginal = false): void
    {
        $copy = self::copyOf((int) $row->id);

        if ($copy !== null) {
            StoredFiles::forget((string) $copy->disk, (string) $copy->path, 'encrypted HR file', ['hr_media_id' => $row->id]);
            Media::query()->whereKey($copy->id)->delete();
        }

        $folder = $keepOriginal ? null : (self::DiskFolders[(string) $row->disk] ?? null);

        if ($folder !== null) {
            try {
                Storage::disk('hr')->deleteDirectory($folder.'/'.$row->id);
            } catch (Throwable $exception) {
                Log::warning('Failed to delete an HR file from disk.', ['hr_media_id' => $row->id, 'error' => $exception->getMessage()]);
            }
        }
    }

    /**
     * @return object{id: int, disk: string, path: string, encryption_key_id: string|null}|null
     */
    private static function copyOf(int $hrMediaId): ?object
    {
        return Media::query()->toBase()->where('hr_media_id', $hrMediaId)->orderBy('id')->first(['id', 'disk', 'path', 'encryption_key_id']);
    }

    private static function copyContents(object $row): ?string
    {
        $copy = self::copyOf((int) $row->id);

        if ($copy === null) {
            return null;
        }

        try {
            return StoredFiles::contents((string) $copy->disk, (string) $copy->path, $copy->encryption_key_id);
        } catch (UnreadableStoredFile $exception) {
            report($exception);

            return null;
        }
    }

    private static function originalContents(object $row): ?string
    {
        $path = self::originalPath($row);
        $bytes = $path === null ? null : Storage::disk('hr')->get($path);

        return is_string($bytes) ? $bytes : null;
    }
}
