<?php

namespace Modules\Hr\Livewire\Chat;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use Livewire\Component;
use Modules\Core\Models\User;
use Modules\Hr\Models\ChatConversation;
use Modules\Hr\Support\Chat\ChatDirectory;
use Modules\Hr\Support\Chat\ChatService;

/**
 * The full chat page: the chats list beside one open conversation. Reached
 * only from a tab's maximise button (there is no menu link), and left with
 * its minimise button, which puts the chat back on the dock as a tab.
 *
 * While it is open the dock steps aside (chat.js: [data-chat-page]).
 */
class Page extends Component
{
    /** In the browser's history, so a phone's own back button leaves the chat for the list. */
    #[Url(as: 'c', history: true)]
    public ?int $conversationId = null;

    public string $search = '';

    /** The new-group steps show in place of the list. */
    public bool $creatingGroup = false;

    public function mount(): void
    {
        abort_unless(config('chat.enabled'), 404);

        if ($this->conversationId !== null && ! $this->mayView($this->conversationId)) {
            $this->conversationId = null;
        }
    }

    /**
     * Also on `chat-open` (a forward to one chat, a new-message notice): the
     * dock is hidden on this page, so the page itself shows that chat.
     */
    #[On('chat-open')]
    public function select(int $conversationId): void
    {
        if ($this->mayView($conversationId)) {
            $this->conversationId = $conversationId;
        }
    }

    /** On a phone the chat fills the screen: back to the list. */
    public function showList(): void
    {
        $this->conversationId = null;
    }

    /** A message found by searching the list: its chat opens on it (chat.js). */
    public function openMessage(int $conversationId, int $messageId): void
    {
        $this->select($conversationId);
        $this->dispatch('chat-jump', conversationId: $conversationId, messageId: $messageId);
    }

    public function startWith(int $userId): void
    {
        $other = User::query()->find($userId);

        if (! $other) {
            return;
        }

        try {
            $conversation = app(ChatService::class)->openPrivate($this->viewer(), $other);
        } catch (ValidationException $e) {
            $this->addError('search', collect($e->errors())->flatten()->first());

            return;
        }

        $this->search = '';
        $this->conversationId = $conversation->id;
    }

    public function showNewGroup(): void
    {
        $this->creatingGroup = true;
    }

    public function closeNewGroup(): void
    {
        $this->creatingGroup = false;
    }

    #[On('chat-group-created')]
    public function groupCreated(int $conversationId): void
    {
        if ($this->creatingGroup) {
            $this->creatingGroup = false;
            $this->select($conversationId);
        }
    }

    #[On('chat-left')]
    #[On('chat-updated')]
    public function onUpdated(): void {}

    public function render(ChatDirectory $directory): View
    {
        $viewer = $this->viewer();

        // Left the open group, or was taken out of it.
        if ($this->conversationId !== null && ! $this->mayView($this->conversationId)) {
            $this->conversationId = null;
        }

        $chats = $directory->conversations($viewer, $this->search);

        return view('hr::chat.page', [
            'chats' => $chats,
            'colleagues' => trim($this->search) !== ''
                ? $directory->people($viewer, $this->search, 8, array_values($chats->map(fn (array $chat): ?int => $chat['other_user_id'])->filter()->all()))
                : collect(),
            'found' => $directory->foundMessages($viewer, $this->search),
        ])->title(__('hr_chat.ui.chats'));
    }

    private function mayView(int $conversationId): bool
    {
        $conversation = ChatConversation::query()->find($conversationId);

        return $conversation !== null && Gate::forUser($this->viewer())->allows('view', $conversation);
    }

    private function viewer(): User
    {
        /** @var User */
        return Auth::user();
    }
}
