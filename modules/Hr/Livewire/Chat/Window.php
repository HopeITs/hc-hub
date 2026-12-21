<?php

namespace Modules\Hr\Livewire\Chat;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Reactive;
use Livewire\Component;
use Modules\Core\Models\User;
use Modules\Hr\Models\ChatConversation;
use Modules\Hr\Models\ChatMessage;
use Modules\Hr\Support\Chat\ChatDirectory;
use Modules\Hr\Support\Chat\ChatService;

/**
 * One chat in the dock: a small tab when minimised, the conversation and its
 * composer when open. Membership is checked when it mounts and on every
 * action, so a tab for a chat one has left shows nothing.
 *
 * Each message has a menu (reply, edit, copy, delete); replying and editing
 * show a bar above the composer until the message is sent or Escape cancels.
 * Every id that comes back from the browser is looked up again among the
 * messages this person can see in this chat.
 */
class Window extends Component
{
    private const PAGE = 30;

    #[Locked]
    public int $conversationId;

    #[Reactive]
    public bool $open = false;

    /** On a phone, the one chat that fills the screen. */
    #[Reactive]
    public bool $mobileActive = false;

    /** 'dock' (a tab) or 'page' (the full chat page, after maximise). */
    #[Locked]
    public string $mode = 'dock';

    /** How many of the latest messages are shown; "older" adds a page. */
    public int $limit = self::PAGE;

    public string $draft = '';

    /** The message being replied to, or null. */
    #[Locked]
    public ?int $replyToId = null;

    /** The own message being edited (its text is in the draft), or null. */
    #[Locked]
    public ?int $editingId = null;

    /** A group's info shows over the chat. */
    public bool $infoOpen = false;

    /** Searching this chat's messages shows over it. */
    public bool $searching = false;

    public string $find = '';

    public function mount(int $conversationId, string $mode = 'dock'): void
    {
        $this->conversationId = $conversationId;
        $this->mode = $mode === 'page' ? 'page' : 'dock';
        Gate::forUser($this->viewer())->authorize('view', $this->conversation());
    }

    public function send(ChatService $chat): void
    {
        $this->resetErrorBag('draft');

        try {
            if ($this->editingId !== null) {
                $chat->edit($this->viewer(), $this->message($this->editingId), $this->draft);
            } else {
                $chat->send($this->viewer(), $this->conversation(), $this->draft, [], $this->replyToId);
            }
        } catch (ValidationException $e) {
            $this->addError('draft', collect($e->errors())->flatten()->first());

            return;
        }

        $edited = $this->editingId !== null;
        $this->draft = '';
        $this->replyToId = null;
        $this->editingId = null;

        if (! $edited) {
            $this->dispatch('chat-sent', conversationId: $this->conversationId);
        }
    }

    public function showInfo(): void
    {
        $this->infoOpen = $this->conversation()->isGroup();
    }

    public function hideInfo(): void
    {
        $this->infoOpen = false;
    }

    public function openSearch(): void
    {
        $this->infoOpen = false;
        $this->find = '';
        $this->searching = true;
    }

    public function closeSearch(): void
    {
        $this->searching = false;
        $this->find = '';
    }

    public function replyTo(int $messageId): void
    {
        $message = $this->message($messageId);

        if ($message->isService()) {
            return;
        }

        if ($this->editingId !== null) {
            $this->draft = '';
            $this->editingId = null;
        }

        $this->replyToId = $message->id;
        $this->resetErrorBag('draft');
        $this->dispatch('chat-composer-focus', conversationId: $this->conversationId);
    }

    public function cancelReply(): void
    {
        $this->replyToId = null;
    }

    /** The message's text goes into the composer; sending saves it. */
    public function startEdit(int $messageId): void
    {
        $message = $this->message($messageId);

        if (! $this->editable($message)) {
            return;
        }

        $this->replyToId = null;
        $this->editingId = $message->id;
        $this->draft = (string) $message->body;
        $this->resetErrorBag('draft');
        $this->dispatch('chat-composer-focus', conversationId: $this->conversationId);
    }

    /** Up arrow in an empty composer (desktop): edit one's latest message. */
    public function editLast(): void
    {
        $latest = $this->conversation()->messages()
            ->visibleTo($this->viewer())
            ->where('sender_id', $this->viewer()->id)
            ->whereNull('forwarded_from_user_id')
            ->where('type', '!=', ChatMessage::TYPE_SERVICE)
            ->latest('id')
            ->first();

        if ($latest) {
            $this->startEdit($latest->id);
        }
    }

    public function cancelEdit(): void
    {
        $this->editingId = null;
        $this->draft = '';
        $this->resetErrorBag('draft');
    }

    public function deleteForMe(int $messageId, ChatService $chat): void
    {
        $message = $this->message($messageId);
        $chat->deleteForMe($this->viewer(), $message);
        $this->forget($message->id);
    }

    public function deleteForEveryone(int $messageId, ChatService $chat): void
    {
        $message = $this->message($messageId);

        try {
            $chat->deleteForEveryone($this->viewer(), $message);
        } catch (ValidationException $e) {
            $this->addError('draft', collect($e->errors())->flatten()->first());

            return;
        }

        $this->forget($messageId);
    }

    /**
     * Jumping to a replied-to message that is further back than what is
     * shown: show enough of the history to include it.
     */
    public function showMessage(int $messageId): void
    {
        $message = $this->message($messageId);

        $newer = $this->conversation()->messages()
            ->visibleTo($this->viewer())
            ->where('id', '>=', $message->id)
            ->count();

        $this->limit = max($this->limit, $newer + 5);
    }

    public function loadOlder(): void
    {
        $this->limit += self::PAGE;
    }

    /**
     * The person has this chat open in front of them (chat.js calls this when
     * the tab is open and the browser tab is visible), so it counts as read.
     */
    public function seen(ChatService $chat): void
    {
        $this->skipRender();

        if (! $this->open) {
            return;
        }

        $viewer = $this->viewer();
        $conversation = $this->conversation();

        if (! Gate::forUser($viewer)->allows('view', $conversation)) {
            return;
        }

        $last = (int) $conversation->messages()->visibleTo($viewer)->max('id');

        // Badges here (dock, header) catch up at once; other members hear it
        // through the realtime signal markRead sends.
        if ($last > 0 && $chat->markRead($viewer, $conversation, $last)) {
            $this->dispatch('chat-updated', conversationId: $this->conversationId, kind: 'read', by: $viewer->id);
        }
    }

    /** Another member changed this chat (chat.js relays the realtime signal). */
    #[On('chat-updated')]
    public function onUpdated(int $conversationId = 0): void
    {
        if ($conversationId !== $this->conversationId) {
            $this->skipRender();
        }
    }

    public function render(ChatDirectory $directory, ChatService $chat): View
    {
        $viewer = $this->viewer();
        $conversation = $this->conversation();

        // Left the group, or taken out of it: nothing, until the dock drops the tab.
        if (! Gate::forUser($viewer)->allows('view', $conversation)) {
            $this->infoOpen = false;

            return view('hr::chat.window', ['summary' => null]);
        }

        $messages = collect();
        $hasOlder = false;

        if ($this->open) {
            $query = $conversation->messages()
                ->visibleTo($viewer)
                ->with(['sender.employee', 'forwardedFrom.employee', 'attachments', 'replyTo.sender.employee', 'replyTo.attachments'])
                ->latest('id');

            $messages = (clone $query)->limit($this->limit + 1)->get();
            $hasOlder = $messages->count() > $this->limit;
            $messages = $messages->take($this->limit)->reverse()->values();
            // Reading is marked by seen(), only while the chat is actually on screen.
        }

        // The message replied to or being edited may have been deleted meanwhile.
        $replyingTo = $this->open && $this->replyToId ? $this->visibleMessage($this->replyToId) : null;
        $editing = $this->open && $this->editingId ? $this->visibleMessage($this->editingId) : null;

        if ($this->open && $this->replyToId && ! $replyingTo) {
            $this->replyToId = null;
        }

        if ($this->open && $this->editingId && ! $editing) {
            $this->editingId = null;
        }

        return view('hr::chat.window', [
            'summary' => $directory->conversation($viewer, $this->conversationId),
            'messages' => $messages,
            // ✓✓ up to here: the furthest any other member has read.
            'readUpTo' => $this->open ? $chat->readByOthersUpTo($conversation, $viewer) : 0,
            'hasOlder' => $hasOlder,
            'canSend' => Gate::forUser($viewer)->allows('send', $conversation),
            'viewerId' => $viewer->id,
            'directory' => $directory,
            'isGroup' => $conversation->isGroup(),
            'canDeleteOthers' => Gate::forUser($viewer)->allows('deleteOthersMessages', $conversation),
            // The bar above the composer: the message replied to or being edited.
            'replyingTo' => $replyingTo,
            'editing' => $editing,
            'found' => $this->open && $this->searching ? $directory->foundMessages($viewer, $this->find, $conversation, 50) : collect(),
        ]);
    }

    /** Own text messages, not forwarded copies and not service lines. */
    public static function editable(ChatMessage $message): bool
    {
        return $message->sender_id === Auth::id() && ! $message->isService() && ! $message->isForwarded();
    }

    /** For the view: whether to start a new date group before this message. */
    public static function startsNewDay(?ChatMessage $previous, ChatMessage $message): bool
    {
        return $previous === null || ! $previous->created_at->isSameDay($message->created_at);
    }

    /** A message of this chat the viewer can see, or a 404. */
    private function message(int $messageId): ChatMessage
    {
        Gate::forUser($this->viewer())->authorize('view', $this->conversation());

        return $this->visibleMessage($messageId) ?? abort(404);
    }

    private function visibleMessage(int $messageId): ?ChatMessage
    {
        return ChatMessage::query()
            ->where('conversation_id', $this->conversationId)
            ->visibleTo($this->viewer())
            ->with(['sender.employee', 'attachments'])
            ->find($messageId);
    }

    /** A message gone from view: drop any bar that pointed at it. */
    private function forget(int $messageId): void
    {
        if ($this->replyToId === $messageId) {
            $this->replyToId = null;
        }

        if ($this->editingId === $messageId) {
            $this->cancelEdit();
        }
    }

    private function conversation(): ChatConversation
    {
        return ChatConversation::query()->findOrFail($this->conversationId);
    }

    private function viewer(): User
    {
        /** @var User */
        return Auth::user();
    }
}
