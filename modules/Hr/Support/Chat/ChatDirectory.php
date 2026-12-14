<?php

namespace Modules\Hr\Support\Chat;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Modules\Core\Models\User;
use Modules\Hr\Models\ChatConversation;
use Modules\Hr\Models\ChatMessage;
use Modules\Hr\Models\ChatParticipant;
use Modules\Hr\Models\Employee;
use Modules\Hr\Support\ChatTime;

/**
 * What the chat screens show about conversations and people: names, photos,
 * the last message, unread counts. Read-only, and always for one viewer, so
 * it only ever looks at that viewer's own conversations.
 *
 * @phpstan-type ChatSummary array{id: int, type: string, title: string, avatar: string|null, other_user_id: int|null, other_active: bool, other_last_seen: string|null, members: int, last_preview: string, last_mine: bool, last_at: CarbonImmutable|null, unread: int, pinned: bool, muted: bool, search_text: string}
 */
class ChatDirectory
{
    private const PREVIEW_LENGTH = 80;

    /**
     * The viewer's chats for the list: pinned first, then newest activity.
     *
     * @return Collection<int, ChatSummary>
     */
    public function conversations(User $viewer, string $search = '', int $limit = 50): Collection
    {
        $query = $this->baseQuery($viewer)->limit($limit);
        $items = $query->get()->map(fn (ChatConversation $c): array => $this->present($viewer, $c));

        $search = trim(mb_strtolower($search));

        if ($search !== '') {
            // A person's name in either language, whatever the page is in.
            $matches = fn (string $text): bool => str_contains($text, $search);
            $items = $items->filter(fn (array $item): bool => $matches($item['search_text']))->values();
        }

        return $items;
    }

    /**
     * One chat, as the list and the tab show it, or null if not the viewer's.
     *
     * @return ChatSummary|null
     */
    public function conversation(User $viewer, int $conversationId): ?array
    {
        $conversation = $this->baseQuery($viewer)->whereKey($conversationId)->first();

        return $conversation ? $this->present($viewer, $conversation) : null;
    }

    /** How many chats have something unread (muted ones not counted). */
    public function unreadChats(User $viewer): int
    {
        return $this->baseQuery($viewer)
            ->get()
            ->filter(fn (ChatConversation $c) => $c->getAttribute('unread_count') > 0
                && ($c->getAttribute('viewer_muted_until') === null || now()->gte($c->getAttribute('viewer_muted_until'))))
            ->count();
    }

    /**
     * Active colleagues to start a chat with, by name in either language.
     *
     * @param  list<int>  $exceptUserIds
     * @return Collection<int, array{id: int, name: string, avatar: string}>
     */
    public function people(User $viewer, string $search = '', int $limit = 30, array $exceptUserIds = []): Collection
    {
        $search = trim($search);

        return User::query()
            ->whereKeyNot($viewer->id)
            ->when($exceptUserIds !== [], fn (Builder $q) => $q->whereNotIn('id', $exceptUserIds))
            ->whereHas('employee', function (Builder $employee) use ($search) {
                $employee->where('is_active', true);

                if ($search !== '') {
                    $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $search).'%';
                    $employee->where(fn (Builder $q) => $q
                        ->where('first_name_en', 'like', $like)
                        ->orWhere('last_name_en', 'like', $like)
                        ->orWhere('first_name_ar', 'like', $like)
                        ->orWhere('last_name_ar', 'like', $like));
                }
            })
            ->with('employee')
            ->limit($limit)
            ->get()
            ->map(fn (User $u) => ['id' => $u->id, 'name' => $this->nameOf($u), 'avatar' => $this->avatarOf($u)])
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
            ->values();
    }

    /**
     * Who a "Message" button is offered for (x-hr::chat.message-button): an
     * active employee with an account, the same people the new-chat picker
     * lists. Keyed by employee id; one query per request however many people
     * a page shows.
     *
     * @return array<int, int> employee id => user id
     */
    public static function messageableEmployees(): array
    {
        return once(fn (): array => User::query()
            ->whereNotNull('employee_id')
            ->whereHas('employee', fn (Builder $employee) => $employee->where('is_active', true))
            ->orderBy('id')
            ->pluck('id', 'employee_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all());
    }

    /**
     * Whether a "Message" button for this employee is offered to the viewer.
     */
    public static function canMessage(?User $viewer, int $employeeId): bool
    {
        return (bool) config('chat.enabled')
            && $viewer !== null
            && $employeeId > 0
            && (int) $viewer->employee_id !== $employeeId
            && isset(self::messageableEmployees()[$employeeId]);
    }

    public function nameOf(?User $user): string
    {
        $name = trim((string) $user?->employee?->name);

        return $name !== '' ? $name : __('hr_chat.ui.unknown_person');
    }

    public function avatarOf(?User $user): string
    {
        $employee = $user?->employee;

        return $employee instanceof Employee && $employee->is_active
            ? Employee::avatarUrl($employee->id)
            : asset('images/default-avatar.png');
    }

    /** The one-line preview of a message, as the list shows it. */
    public function preview(?ChatMessage $message): string
    {
        if (! $message) {
            return '';
        }

        if ($message->isService()) {
            return $this->serviceText($message);
        }

        $text = trim(preg_replace('/\s+/u', ' ', (string) $message->body) ?? '');

        if ($text === '' && $message->type === ChatMessage::TYPE_FILE) {
            $first = $message->attachments->first();
            $text = $first?->isImage() ? __('hr_chat.ui.photo') : __('hr_chat.ui.file');
        }

        return Str::limit($text, self::PREVIEW_LENGTH);
    }

    /** "Rana created the group", from the ids a service message records. */
    public function serviceText(ChatMessage $message): string
    {
        $meta = (array) $message->meta;
        $actor = isset($meta['actor']) ? $this->nameOf(User::query()->with('employee')->find((int) $meta['actor'])) : '';
        $userIds = is_array($meta['users'] ?? null) ? $meta['users'] : [];
        $users = collect($userIds)
            ->map(fn (mixed $id) => $this->nameOf(User::query()->with('employee')->find((int) $id)))
            ->implode(__('hr_chat.ui.list_separator'));

        return __('hr_chat.service.'.($meta['event'] ?? 'unknown'), ['actor' => $actor, 'users' => $users]);
    }

    /**
     * The viewer's memberships, with what the list needs, in list order.
     *
     * @return Builder<ChatConversation>
     */
    private function baseQuery(User $viewer): Builder
    {
        return ChatConversation::query()
            ->forUser($viewer)
            ->with(['lastMessage.attachments', 'participants.user.employee'])
            ->addSelect([
                'unread_count' => ChatMessage::query()
                    ->selectRaw('count(*)')
                    ->whereColumn('messenger_messages.conversation_id', 'messenger_conversations.id')
                    // Unread: the viewer has no read marker on this chat at or past the message.
                    ->whereNotExists(fn ($read) => $read->from('messenger_participants')
                        ->whereColumn('messenger_participants.conversation_id', 'messenger_conversations.id')
                        ->where('messenger_participants.user_id', $viewer->id)
                        ->whereColumn('messenger_participants.last_read_message_id', '>=', 'messenger_messages.id'))
                    ->where(fn ($q) => $q->whereNull('sender_id')->orWhere('sender_id', '!=', $viewer->id))
                    ->visibleTo($viewer),
                'viewer_pinned_at' => ChatParticipant::query()
                    ->select('pinned_at')
                    ->whereColumn('conversation_id', 'messenger_conversations.id')
                    ->where('user_id', $viewer->id)
                    ->limit(1),
                'viewer_muted_until' => ChatParticipant::query()
                    ->select('muted_until')
                    ->whereColumn('conversation_id', 'messenger_conversations.id')
                    ->where('user_id', $viewer->id)
                    ->limit(1),
            ])
            ->orderByRaw('case when viewer_pinned_at is null then 1 else 0 end')
            ->orderByDesc('viewer_pinned_at')
            ->orderByDesc('last_message_at')
            ->orderByDesc('messenger_conversations.id');
    }

    /** @return ChatSummary */
    private function present(User $viewer, ChatConversation $conversation): array
    {
        $other = $conversation->isPrivate()
            ? $conversation->participants->first(fn (ChatParticipant $p) => $p->user_id !== $viewer->id)?->user
            : null;

        $last = $conversation->lastMessage;
        $muted = $conversation->getAttribute('viewer_muted_until') !== null && now()->lt($conversation->getAttribute('viewer_muted_until'));
        $conversation->setAttribute('viewer_muted', $muted);

        return [
            'id' => $conversation->id,
            'type' => $conversation->type,
            'title' => $conversation->isGroup() ? (string) $conversation->title : $this->nameOf($other),
            'avatar' => $conversation->isGroup() ? null : $this->avatarOf($other),
            'other_user_id' => $other?->id,
            'other_active' => $other ? (bool) $other->employee?->is_active : true,
            // Shown when the person is not online now (chat.js knows who is).
            'other_last_seen' => $other ? ChatTime::lastSeen($other->last_seen_at) : null,
            'members' => $conversation->participants->whereNull('left_at')->count(),
            'last_preview' => $this->preview($last),
            'last_mine' => $last && $last->sender_id === $viewer->id,
            'last_at' => $conversation->last_message_at,
            'unread' => (int) $conversation->getAttribute('unread_count'),
            'pinned' => $conversation->getAttribute('viewer_pinned_at') !== null,
            'muted' => $muted,
            'search_text' => mb_strtolower($conversation->isGroup() ? (string) $conversation->title : $this->bothNames($other)),
        ];
    }

    /** "Lana Abdo لانا عبدو": what a search over a person matches, in both languages. */
    private function bothNames(?User $user): string
    {
        $e = $user?->employee;

        return $e ? trim(implode(' ', array_filter([
            $e->first_name_en, $e->last_name_en, $e->first_name_ar, $e->last_name_ar,
        ]))) : '';
    }
}
