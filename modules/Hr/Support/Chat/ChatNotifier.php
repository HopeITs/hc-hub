<?php

namespace Modules\Hr\Support\Chat;

use App\Models\PushSubscription;
use App\Notifications\Delivery\WebPushSender;
use Illuminate\Support\Facades\DB;
use Modules\Hr\Events\ChatConversationUpdated;
use Modules\Hr\Jobs\PushChatMessage;
use Modules\Hr\Models\ChatConversation;
use Throwable;

/**
 * Tells a conversation's members, in realtime, that it changed; and, for a
 * new message, their devices (PushChatMessage), also with the site closed.
 *
 * Sent only once the change is committed, so nobody is told about a message
 * that then rolls back. If the realtime server is down the change is still
 * saved: the failure is reported, and open chats fall back to asking the
 * site every few seconds until the connection is back.
 */
class ChatNotifier
{
    /** @param list<int> $alsoUserIds people to tell who are no longer members (just removed, or left) */
    public function changed(ChatConversation $conversation, ?int $messageId, string $kind, ?int $byUserId = null, array $alsoUserIds = []): void
    {
        DB::afterCommit(function () use ($conversation, $messageId, $kind, $byUserId, $alsoUserIds) {
            $userIds = array_values($conversation->activeParticipants()->pluck('user_id')->map(fn ($id) => (int) $id)->merge($alsoUserIds)->unique()->all());

            if ($userIds === []) {
                return;
            }

            try {
                event(new ChatConversationUpdated($userIds, $conversation->id, $messageId, $kind, $byUserId));
            } catch (Throwable $e) {
                report($e);
            }

            if ($kind === ChatConversationUpdated::KIND_MESSAGE && $messageId !== null) {
                try {
                    $this->push($conversation, $messageId, array_diff($userIds, [$byUserId]));
                } catch (Throwable $e) {
                    report($e);
                }
            }
        });
    }

    /**
     * One job for each person who has a device to tell.
     *
     * @param  array<int, int>  $userIds
     */
    private function push(ChatConversation $conversation, int $messageId, array $userIds): void
    {
        if (! WebPushSender::configured()) {
            return;
        }

        PushSubscription::query()
            ->deliverable()
            ->whereIn('user_id', $userIds)
            ->distinct()
            ->pluck('user_id')
            ->each(fn (int $userId) => PushChatMessage::dispatch($conversation->id, $messageId, $userId));
    }
}
