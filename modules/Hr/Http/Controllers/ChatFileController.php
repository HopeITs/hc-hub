<?php

namespace Modules\Hr\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Modules\Hr\Models\ChatAttachment;
use Modules\Hr\Models\ChatConversation;
use Modules\Hr\Support\Chat\ChatFileVault;
use Modules\Hr\Support\Chat\ChatGroupService;
use Modules\Hr\Support\Chat\ChatService;
use Modules\Hr\Support\Chat\ChatThumbnails;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Chat files in and out.
 *
 * In: a message with files is posted here (not through Livewire's temporary
 * uploads, which would leave an unencrypted copy on disk for up to a day and
 * whose size limit is shared by the whole site). Each file is encrypted
 * straight away by ChatService.
 *
 * Out: a file is decrypted piece by piece into the response, for current
 * members of its conversation only (ChatConversationPolicy, no role
 * exception). Only plain photo types are shown inline; everything else,
 * SVG included, downloads, and nothing served here may run script.
 */
class ChatFileController extends Controller
{
    public function store(Request $request, ChatConversation $conversation, ChatService $chat): JsonResponse
    {
        abort_unless(config('chat.enabled'), 404);

        $request->validate([
            'body' => ['nullable', 'string'],
            'files' => ['array'],
            'files.*' => ['file'],
            'reply_to' => ['nullable', 'integer'],
        ]);

        // ChatService checks membership, the deactivated rule, size and type.
        $message = $chat->send(
            $request->user(),
            $conversation,
            $request->input('body'),
            array_values($request->file('files', [])),
            $request->integer('reply_to') ?: null,
        );

        return response()->json(['id' => $message->id]);
    }

    public function show(Request $request, ChatAttachment $attachment, ChatFileVault $vault): StreamedResponse
    {
        abort_unless(config('chat.enabled'), 404);

        Gate::authorize('view', $attachment->message->conversation);

        $thumbnail = $request->boolean('thumb') && $attachment->thumbnail_path !== null;
        $inline = $thumbnail || in_array($attachment->mime, ChatThumbnails::INLINE_MIMES, true);
        $name = (string) $attachment->original_name;
        $fallback = preg_replace('/[^\x20-\x7E]/', '_', $name) ?: 'file';

        $headers = [
            'Content-Type' => $thumbnail ? 'image/jpeg' : ($inline ? $attachment->mime : 'application/octet-stream'),
            'Content-Disposition' => HeaderUtils::makeDisposition(
                $inline ? HeaderUtils::DISPOSITION_INLINE : HeaderUtils::DISPOSITION_ATTACHMENT,
                $thumbnail ? 'preview.jpg' : $name,
                $thumbnail ? 'preview.jpg' : str_replace(['/', '\\', '%'], '_', $fallback),
            ),
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox",
            'Cache-Control' => 'private, no-store',
        ];

        if (! $thumbnail) {
            $headers['Content-Length'] = (string) $attachment->size;
        }

        $path = $thumbnail ? $attachment->thumbnail_path : $attachment->path;

        return response()->stream(function () use ($vault, $path) {
            $vault->stream($path, function (string $piece): void {
                echo $piece;
                flush();
            });
        }, 200, $headers);
    }

    /** A group's photo, set by whoever may change the group's info (checked by the service). */
    public function storePhoto(Request $request, ChatConversation $conversation, ChatGroupService $groups): JsonResponse
    {
        abort_unless(config('chat.enabled'), 404);

        $request->validate(['photo' => ['required', 'file', 'max:'.(int) config('chat.max_file_kb')]]);

        $groups->setPhoto($request->user(), $conversation, $request->file('photo'));

        return response()->json(['id' => $conversation->id]);
    }

    public function showPhoto(ChatConversation $conversation, ChatFileVault $vault): Response
    {
        abort_unless(config('chat.enabled'), 404);

        Gate::authorize('view', $conversation);
        abort_if($conversation->photo_path === null, 404);

        return response($vault->read($conversation->photo_path), 200, [
            'Content-Type' => 'image/jpeg',
            'X-Content-Type-Options' => 'nosniff',
            // Its address changes with the photo, so this browser may keep it a while.
            'Cache-Control' => 'private, max-age=3600',
        ]);
    }
}
