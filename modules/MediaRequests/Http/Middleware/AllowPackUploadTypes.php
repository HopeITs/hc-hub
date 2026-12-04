<?php

declare(strict_types=1);

namespace Modules\MediaRequests\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Modules\MediaRequests\Support\MediaTeam;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets the media manager's temporary uploads carry the HC_PACK file types.
 *
 * Livewire checks every upload against one hub-wide list before the file
 * reaches a page. HC_PACK keeps design sources, fonts and video that list
 * refuses, so for the people who manage the pack, and only for them, the
 * check takes the pack's own list and size. Everyone else keeps the hub's.
 */
final class AllowPackUploadTypes
{
    public function __construct(private readonly MediaTeam $team) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if ($this->team->canManage($request->user())) {
            config(['livewire.temporary_file_upload.rules' => self::rules()]);
        }

        return $next($request);
    }

    /**
     * @return list<string>
     */
    public static function rules(): array
    {
        return [
            'required', 'file',
            'max:'.(int) config('media-requests.files.max_kb', 51200),
            'extensions:'.implode(',', (array) config('media-requests.pack_extensions', [])),
        ];
    }
}
