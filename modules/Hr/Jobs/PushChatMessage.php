<?php

namespace Modules\Hr\Jobs;

use App\Notifications\Delivery\NotificationPreferenceGate;
use App\Notifications\Delivery\WebPushSender;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Traits\Localizable;
use Modules\Core\Models\User;
use Modules\Hr\Models\ChatConversation;
use Modules\Hr\Models\ChatMessage;
use Modules\Hr\Support\Chat\ChatDirectory;

/**
 * Tells one person's devices (Web Push) about a new chat message, also when
 * the site is closed. It says who wrote, never what: the text is encrypted
 * and stays on the site.
 *
 * Sent a few seconds after the message, and only if it is still unread then,
 * so someone reading the chat is not also notified. Several messages in that
 * time are one notification, and a newer one replaces it on the device (tag).
 *
 * In a person's quiet hours or days off it waits for their end, and again
 * goes out only if the chat is still unread.
 */
class PushChatMessage implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Localizable, Queueable;

    /** The notification-preferences module; it also marks the push for the service worker. */
    public const MODULE = 'chat';

    private const WAIT_SECONDS = 5;

    /** Not retried: the push service queues it, and a retry could repeat it on some devices. */
    public int $tries = 1;

    /** How long one waiting job stands for the messages after it, should it never run. */
    public int $uniqueFor = 300;

    public function __construct(
        public readonly int $conversationId,
        public readonly int $messageId,
        public readonly int $userId,
        public readonly bool $afterQuietHours = false,
    ) {
        $this->delay(self::WAIT_SECONDS);
    }

    public function uniqueId(): string
    {
        return implode('-', [$this->conversationId, $this->userId, $this->afterQuietHours ? 'later' : 'now']);
    }

    public function handle(WebPushSender $push, NotificationPreferenceGate $preferences, ChatDirectory $directory): void
    {
        $user = User::query()->find($this->userId);
        $conversation = ChatConversation::query()->find($this->conversationId);

        if (! config('chat.enabled') || ! $user || ! $conversation || ! Gate::forUser($user)->allows('view', $conversation)) {
            return;
        }

        $participant = $conversation->participantFor($user);

        if (! $participant || $participant->isMuted()) {
            return;
        }

        $message = ChatMessage::query()
            ->where('conversation_id', $conversation->id)
            ->where('id', '>', (int) $participant->last_read_message_id)
            // Nothing this new is left once the message was deleted.
            ->where('id', '>=', $this->messageId)
            ->where('type', '!=', ChatMessage::TYPE_SERVICE)
            ->where('sender_id', '!=', $user->id)
            ->visibleTo($user)
            ->with('sender.employee')
            ->latest('id')
            ->first();

        if (! $message) {
            return;
        }

        $opensAt = $preferences->windowOpensAt($user, urgent: false);

        if ($opensAt->isFuture()) {
            $later = new self($this->conversationId, $this->messageId, $this->userId, afterQuietHours: true);
            $later->uniqueFor += (int) now()->diffInSeconds($opensAt);
            dispatch($later->delay($opensAt));

            return;
        }

        $payload = $this->withLocale(WebPushSender::localeFor($user), fn (): array => [
            'title' => (string) __('hr_chat.ui.new_message_from', ['name' => $directory->nameOf($message->sender)]),
            'body' => (string) __('hr_chat.ui.push_body'),
            'url' => route('hr.chat', ['c' => $conversation->id]),
            'tag' => 'chat-'.$conversation->id,
        ]);

        $push->sendToUserForModules($user, $payload, [self::MODULE], urgent: false);
    }
}
