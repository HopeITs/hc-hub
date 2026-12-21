<?php

namespace Modules\Hr\Livewire\Chat;

use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;
use Modules\Core\Models\User;
use Modules\Hr\Models\ChatConversation;
use Modules\Hr\Support\Chat\ChatDirectory;
use Modules\Hr\Support\Chat\ChatService;
use Modules\Hr\Support\Chat\ChatSettings;

/**
 * The chat dock: docked tabs along the bottom edge (Facebook style), the
 * "Chats" launcher with the list of chats, and the new-chat picker.
 *
 * Mounted once in layouts/app inside @persist, so tabs survive wire:navigate.
 * Which tabs are there is also kept in the viewer's browser (chat.js), so a
 * refresh brings them back; every id coming back from the browser is checked
 * against the conversation policy again.
 *
 * Tabs stay, but a chat does not stay open across pages: going to another
 * page minimises every tab (chat.js calls minimizeAll), and a full load brings
 * them back minimised. The one exception is "back to the dock" from the full
 * chat page, which keeps that chat open.
 *
 * The "Chats" list opens over the first tab's window, so that chat is parked
 * (minimised) while the list is open and opens again when the list closes.
 *
 * A new message never opens a tab: it marks the tab (or the launcher) as
 * unread, and the person opens it.
 */
class Dock extends Component
{
    /** Chat windows open side by side; opening one more minimises the one furthest from the launcher. */
    public const MAX_OPEN = 3;

    /**
     * All tabs, most recent first.
     *
     * @var list<array{id: int, open: bool}>
     */
    public array $tabs = [];

    public bool $launcherOpen = false;

    /** The chat minimised while the list is open over it, to open again after. */
    #[Locked]
    public ?int $parkedForLauncher = null;

    /** 'chats' (the list), 'people' (start a new chat), 'group' (a new group) or 'settings'. */
    public string $launcherMode = 'chats';

    public string $search = '';

    public string $peopleSearch = '';

    /**
     * The browser hands back the tabs it remembered.
     *
     * @param  array<int|string, mixed>  $saved
     */
    public function restore(array $saved): void
    {
        $tabs = [];

        foreach (array_slice($saved, 0, 20) as $tab) {
            $id = (int) ($tab['id'] ?? 0);

            if ($id > 0 && ! collect($tabs)->contains('id', $id) && $this->mayView($id)) {
                $tabs[] = ['id' => $id, 'open' => false];
            }
        }

        $this->tabs = $tabs;
    }

    #[On('chat-open')]
    public function openConversation(int $conversationId): void
    {
        if (! $this->mayView($conversationId)) {
            return;
        }

        $this->tabs = $this->withinOpenLimit([
            ['id' => $conversationId, 'open' => true],
            ...array_values(array_filter($this->tabs, fn ($t) => $t['id'] !== $conversationId)),
        ], $conversationId);
        $this->launcherOpen = false;
        $this->unpark($conversationId);
        $this->saved();
    }

    /** "New chat" → a colleague: their private chat, opened. */
    public function startWith(int $userId): void
    {
        $other = User::query()->find($userId);

        if (! $other) {
            return;
        }

        try {
            $conversation = app(ChatService::class)->openPrivate($this->viewer(), $other);
        } catch (ValidationException $e) {
            $this->addError('people', collect($e->errors())->flatten()->first());

            return;
        }

        $this->launcherMode = 'chats';
        $this->peopleSearch = '';
        $this->openConversation($conversation->id);
    }

    /**
     * "Message" beside a person anywhere in the hub (x-hr::chat.message-button):
     * their private chat opens as a tab. The same rules as the new-chat picker
     * are checked again here; someone who can't be written to gets a toast,
     * since the launcher may be closed.
     */
    #[On('chat-start')]
    public function startWithEmployee(int $employeeId): void
    {
        $userId = ChatDirectory::messageableEmployees()[$employeeId] ?? null;
        $other = $userId === null ? null : User::query()->find($userId);

        if ($other === null || (int) $other->id === (int) $this->viewer()->id) {
            Flux::toast(variant: 'danger', text: __('hr_chat.errors.inactive_user'));

            return;
        }

        try {
            $conversation = app(ChatService::class)->openPrivate($this->viewer(), $other);
        } catch (ValidationException $e) {
            Flux::toast(variant: 'danger', text: (string) collect($e->errors())->flatten()->first());

            return;
        }

        $this->launcherOpen = false;
        $this->openConversation($conversation->id);
    }

    public function toggle(int $conversationId): void
    {
        $this->tabs = $this->withinOpenLimit(
            array_map(fn ($t) => $t['id'] === $conversationId ? [...$t, 'open' => ! $t['open']] : $t, $this->tabs),
            $conversationId,
        );
        $this->saved();
    }

    public function minimize(int $conversationId): void
    {
        $this->tabs = array_map(fn ($t) => $t['id'] === $conversationId ? [...$t, 'open' => false] : $t, $this->tabs);
        $this->saved();
    }

    /** Another page: every tab minimised, except the one asked to stay open. */
    public function minimizeAll(int $except = 0): void
    {
        $this->parkedForLauncher = null;

        if (! collect($this->tabs)->contains(fn ($t) => $t['open'] && $t['id'] !== $except)) {
            return;
        }

        $this->tabs = array_map(fn ($t) => [...$t, 'open' => $t['id'] === $except && $t['open']], $this->tabs);
        $this->saved();
    }

    /** Off the bar; the chat itself stays. */
    public function close(int $conversationId): void
    {
        $this->tabs = array_values(array_filter($this->tabs, fn ($t) => $t['id'] !== $conversationId));
        $this->saved();
    }

    /** A message found by searching the list: its chat opens on it (chat.js). */
    public function openMessage(int $conversationId, int $messageId): void
    {
        $this->openConversation($conversationId);
        $this->dispatch('chat-jump', conversationId: $conversationId, messageId: $messageId);
    }

    /** From a chat's options menu, here or on the full chat page. */
    public function pin(int $conversationId, bool $on, ChatService $chat): void
    {
        $chat->pin($this->viewer(), ChatConversation::query()->findOrFail($conversationId), $on);
        $this->settingsChanged($conversationId);
    }

    /** @param string $for '1h', '8h', 'always' (until turned back on) or 'off' */
    public function mute(int $conversationId, string $for, ChatService $chat): void
    {
        $hours = ['1h' => 1, '8h' => 8, 'always' => null, 'off' => 0];

        if (! array_key_exists($for, $hours)) {
            return;
        }

        $chat->mute($this->viewer(), ChatConversation::query()->findOrFail($conversationId), $hours[$for]);
        $this->settingsChanged($conversationId);
    }

    #[On('chat-left')]
    public function left(int $conversationId): void
    {
        $this->close($conversationId);
    }

    #[On('chat-launcher-toggle')]
    public function toggleLauncher(): void
    {
        $this->launcherOpen = ! $this->launcherOpen;
        $this->launcherMode = 'chats';

        if (! $this->launcherOpen) {
            $this->unpark();
            $this->saved();

            return;
        }

        if (($this->tabs[0]['open'] ?? false) === true) {
            $this->parkedForLauncher = $this->tabs[0]['id'];
            $this->tabs[0]['open'] = false;
            $this->saved();
        }
    }

    public function showPeople(): void
    {
        $this->launcherMode = 'people';
        $this->resetErrorBag('people');
    }

    public function showChats(): void
    {
        $this->launcherMode = 'chats';
    }

    public function showNewGroup(): void
    {
        $this->launcherMode = 'group';
    }

    /** Back to the settings, where it was opened from. */
    public function closeNewGroup(): void
    {
        $this->showSettings();
    }

    /** A group made in this panel (not on the full chat page) opens as a tab. */
    #[On('chat-group-created')]
    public function groupCreated(int $conversationId): void
    {
        if ($this->launcherOpen && $this->launcherMode === 'group') {
            $this->launcherMode = 'chats';
            $this->openConversation($conversationId);
        }
    }

    public function showSettings(): void
    {
        $this->launcherMode = 'settings';
    }

    public function toggleSound(ChatSettings $settings): void
    {
        $settings->setSound($this->viewer(), ! $settings->sound($this->viewer()));
    }

    /**
     * Something changed in one of the viewer's chats: badges and the list
     * re-render. A new message from someone else, in a chat that isn't muted,
     * also asks the browser for "New message from <name>" (never the text)
     * and, if the person keeps it on, the sound. chat.js skips both while
     * that chat is open on screen.
     */
    #[On('chat-updated')]
    public function onUpdated(int $conversationId = 0, string $kind = '', int $by = 0): void
    {
        $viewer = $this->viewer();

        if ($kind !== 'message' || $by === 0 || $by === $viewer->id) {
            return;
        }

        $conversation = ChatConversation::query()->find($conversationId);

        if (! $conversation || ! Gate::forUser($viewer)->allows('view', $conversation)) {
            return;
        }

        if ($conversation->participantFor($viewer)?->isMuted()) {
            return;
        }

        $directory = app(ChatDirectory::class);
        $sender = User::query()->with('employee')->find($by);

        $this->dispatch('chat-notify',
            conversationId: $conversationId,
            title: __('hr_chat.ui.new_message_from', ['name' => $directory->nameOf($sender)]),
            sound: app(ChatSettings::class)->sound($viewer),
        );
    }

    public function render(ChatDirectory $directory): View
    {
        $viewer = $this->viewer();
        $summaries = collect($this->tabs)->mapWithKeys(fn ($t) => [$t['id'] => $directory->conversation($viewer, $t['id'])]);
        $chats = $this->launcherOpen && $this->launcherMode === 'chats' ? $directory->conversations($viewer, $this->search) : collect();

        return view('hr::chat.dock', [
            'visible' => collect($this->tabs)->filter(fn ($t) => $summaries[$t['id']] !== null)->values(),
            // On a phone one chat at a time fills the screen: the latest opened.
            'mobileActiveId' => collect($this->tabs)->firstWhere('open', true)['id'] ?? null,
            'chats' => $chats,
            // Searching the list also finds colleagues there is no chat with yet (Telegram's global search).
            'colleagues' => $this->launcherOpen && $this->launcherMode === 'chats' && trim($this->search) !== ''
                ? $directory->people($viewer, $this->search, 8, array_values($chats->map(fn (array $chat): ?int => $chat['other_user_id'])->filter()->all()))
                : collect(),
            'found' => $this->launcherOpen && $this->launcherMode === 'chats' ? $directory->foundMessages($viewer, $this->search) : collect(),
            'people' => $this->launcherOpen && $this->launcherMode === 'people' ? $directory->people($viewer, $this->peopleSearch) : collect(),
            'unreadChats' => $directory->unreadChats($viewer),
            'sound' => $this->launcherMode === 'settings' ? app(ChatSettings::class)->sound($viewer) : null,
        ]);
    }

    /**
     * The list closed: the chat it was covering opens again, if still on the
     * bar, within the open limit (which keeps the one just opened).
     */
    private function unpark(?int $keep = null): void
    {
        $id = $this->parkedForLauncher;
        $this->parkedForLauncher = null;

        if ($id !== null) {
            $this->tabs = $this->withinOpenLimit(
                array_map(fn ($t) => $t['id'] === $id ? [...$t, 'open' => true] : $t, $this->tabs),
                $keep ?? $id,
            );
        }
    }

    /**
     * At most MAX_OPEN windows stay open, keeping the one just opened; the
     * others become tabs again, the furthest from the launcher first.
     *
     * @param  list<array{id: int, open: bool}>  $tabs
     * @return list<array{id: int, open: bool}>
     */
    private function withinOpenLimit(array $tabs, ?int $keep = null): array
    {
        $open = count(array_filter($tabs, fn (array $tab): bool => $tab['open']));

        for ($i = count($tabs) - 1; $i >= 0 && $open > self::MAX_OPEN; $i--) {
            if ($tabs[$i]['open'] && $tabs[$i]['id'] !== $keep) {
                $tabs[$i]['open'] = false;
                $open--;
            }
        }

        return $tabs;
    }

    /** The list, the header's count and the chat itself show the change. */
    private function settingsChanged(int $conversationId): void
    {
        $this->dispatch('chat-updated', conversationId: $conversationId, kind: 'settings', by: $this->viewer()->id);
    }

    /** The tabs, for the browser to remember (chat.js). */
    private function saved(): void
    {
        $this->dispatch('chat-tabs-changed', tabs: $this->tabs);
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
