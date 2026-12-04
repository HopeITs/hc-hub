<?php

declare(strict_types=1);

namespace Modules\MediaRequests\Http\Middleware;

use App\Enums\FileType;
use Closure;
use Illuminate\Http\Request;
use Modules\MediaRequests\Support\MediaRequestFiles;
use Modules\MediaRequests\Support\MediaTeam;
use Symfony\Component\HttpFoundation\Response;

/**
 * Widens the temporary-upload check for the media people, and only for them.
 *
 * Livewire checks every upload against one hub-wide list before the file
 * reaches a page. The media manager keeps HC_PACK (design sources, fonts,
 * video), so the check takes the pack's list; a team member attaches design
 * sources to drafts and results, so it takes the hub list plus the open
 * files. Both use the request file size. Everyone else keeps the hub's.
 * Each page still validates its own list when it saves.
 */
final class AllowPackUploadTypes
{
    public function __construct(private readonly MediaTeam $team) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($this->team->canManage($user)) {
            config(['livewire.temporary_file_upload.rules' => self::rules()]);
        } elseif ($this->team->isMember($user)) {
            config(['livewire.temporary_file_upload.rules' => self::teamRules()]);
        }

        return $next($request);
    }

    /**
     * The media manager's check: the HC_PACK list, plus the open files a
     * manager may attach when working a request.
     *
     * @return list<string>
     */
    public static function rules(): array
    {
        return self::rulesFor([...(array) config('media-requests.pack_extensions', []), ...MediaRequestFiles::openFiles()]);
    }

    /**
     * A team member's check: the hub upload types plus the open files.
     *
     * @return list<string>
     */
    public static function teamRules(): array
    {
        return self::rulesFor([...FileType::values(), ...MediaRequestFiles::openFiles()]);
    }

    /**
     * @param  array<int, string>  $extensions
     * @return list<string>
     */
    private static function rulesFor(array $extensions): array
    {
        return [
            'required', 'file',
            'max:'.(int) config('media-requests.files.max_kb', 51200),
            'extensions:'.implode(',', array_values(array_unique($extensions))),
        ];
    }
}
