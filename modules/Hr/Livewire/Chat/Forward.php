<?php

namespace Modules\Hr\Livewire\Chat;

use Flux\Flux;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;
use Modules\Core\Models\User;
use Modules\Hr\Models\ChatConversation;
use Modules\Hr\Models\ChatMessage;
use Modules\Hr\Support\Chat\ChatDirectory;
use Modules\Hr\Support\Chat\ChatService;

/**
 * "Forward to…": one or more messages (in their original order) into one or
 * more chats, optionally without the original sender's name, with an
 * optional comment first.
 *
 * Mounted once in the app layout, beside the dock, so a chat in the dock and
 * the full chat page both open it with a `chat-forward` event. Every id that
 * comes from the browser is checked again: the messages must be ones the
 * viewer can see, the chats ones they can write in, and a colleague with no
 * chat yet gets their private chat opened on send (ChatService refuses a
 * deactivated one).
 */
class Forward extends Component
{
    /** Chats one forward may go to at once. */
    public const MAX_TARGETS = 20;

    /** Messages one forward may carry (chat.js stops selecting there too). */
    public const MAX_MESSAGES = 100;

    public bool $open = false;

    /** @var list<int> */
    #[Locked]
    public array $messageIds = [];

    public string $search = '';

    /** @var list<string> "c:<conversation id>", or "u:<user id>" for a colleague with no chat yet */
    public array $targets = [];

    public bool $hideSender = false;

    public string $comment = '';

    /** @param array<int, mixed> $messageIds */
    #[On('chat-forward')]
    public function start(array $messageIds = []): void
    {
        $ids = array_map(fn (mixed $id): int => is_numeric($id) ? (int) $id : 0, $messageIds);
        $visible = $this->messages(array_slice(array_values(array_unique($ids)), 0, self::MAX_MESSAGES));

        if ($visible->isEmpty()) {
            return;
        }

        $this->close();
        $this->messageIds = array_values($visible->map(fn (ChatMessage $m): int => $m->id)->all());
        $this->open = true;
    }

    public function close(): void
    {
        $this->reset();
        $this->resetErrorBag();
    }

    public function send(ChatService $chat): void
    {
        $this->resetErrorBag();

        try {
            // All or nothing: no empty private chat is left behind by a refusal.
            $conversations = DB::transaction(function () use ($chat): Collection {
                $conversations = $this->resolveTargets($chat);
                $chat->forward($this->viewer(), $this->messages($this->messageIds), $conversations, $this->hideSender, $this->comment);

                return $conversations;
            });
        } catch (ValidationException $e) {
            $this->addError('forward', collect($e->errors())->flatten()->first());

            return;
        }

        $this->close();

        foreach ($conversations as $conversation) {
            $this->dispatch('chat-updated', conversationId: $conversation->id, kind: 'message', by: $this->viewer()->id);
        }

        // One chat: open it, as Telegram does. Several: say so.
        if ($conversations->count() === 1) {
            $this->dispatch('chat-open', conversationId: $conversations->first()->id);
        } else {
            Flux::toast(variant: 'success', text: trans_choice('hr_chat.ui.forwarded_to', $conversations->count(), ['count' => $conversations->count()]));
        }
    }

    public function render(ChatDirectory $directory): View
    {
        $viewer = $this->viewer();
        $rows = collect();

        if ($this->open) {
            // Only chats one can write in (not a private chat with a deactivated colleague).
            $chats = $directory->conversations($viewer, $this->search)
                ->filter(fn (array $item): bool => $item['type'] !== ChatConversation::TYPE_PRIVATE || $item['other_active']);
            $rows = $chats->map(fn (array $item): array => ['key' => 'c:'.$item['id'], 'title' => $item['title'], 'item' => $item])->values();

            // Searching also finds colleagues there is no chat with yet.
            if (trim($this->search) !== '') {
                $known = array_values($chats->pluck('other_user_id')->filter()->map(fn (mixed $id): int => (int) $id)->all());
                $rows = $rows->concat($directory->people($viewer, $this->search, 8, $known)->map(fn (array $person): array => [
                    'key' => 'u:'.$person['id'],
                    'title' => $person['name'],
                    'item' => ['type' => ChatConversation::TYPE_PRIVATE, 'other_user_id' => $person['id'], 'avatar' => $person['avatar']],
                ]));
            }
        }

        return view('hr::chat.forward', ['rows' => $rows, 'count' => count($this->messageIds)]);
    }

    /**
     * The messages, in order, that the viewer can see and that are not
     * service lines; anything else is dropped.
     *
     * @param  list<int>  $ids
     * @return Collection<int, ChatMessage>
     */
    private function messages(array $ids): Collection
    {
        $viewer = $this->viewer();

        return ChatMessage::query()
            ->whereIn('id', $ids)
            ->where('type', '!=', ChatMessage::TYPE_SERVICE)
            ->visibleTo($viewer)
            ->with(['conversation', 'attachments'])
            ->orderBy('id')
            ->get()
            ->filter(fn (ChatMessage $m): bool => Gate::forUser($viewer)->allows('view', $m->conversation))
            ->values();
    }

    /** @return Collection<int, ChatConversation> */
    private function resolveTargets(ChatService $chat): Collection
    {
        $viewer = $this->viewer();
        $conversations = collect();

        if (count($this->targets) > self::MAX_TARGETS) {
            throw ValidationException::withMessages(['forward' => __('hr_chat.errors.too_many_targets', ['max' => self::MAX_TARGETS])]);
        }

        foreach ($this->targets as $key) {
            if (! preg_match('/^([cu]):(\d+)$/', (string) $key, $match)) {
                continue;
            }

            if ($match[1] === 'c') {
                $conversation = ChatConversation::query()->find((int) $match[2]);

                // Left it, or the colleague was deactivated, since it was ticked.
                if (! $conversation || ! Gate::forUser($viewer)->allows('send', $conversation)) {
                    throw ValidationException::withMessages(['forward' => __('hr_chat.errors.target_gone')]);
                }

                $conversations->push($conversation);
            } elseif ($other = User::query()->find((int) $match[2])) {
                $conversations->push($chat->openPrivate($viewer, $other));
            }
        }

        return $conversations->unique('id')->values();
    }

    private function viewer(): User
    {
        /** @var User */
        return Auth::user();
    }
}
