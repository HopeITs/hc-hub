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

    /** Shorter than this, a search looks at names only. */
    private const MIN_MESSAGE_SEARCH = 2;

    public function __construct(private readonly ChatSearchIndex $index) {}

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

    /**
     * Messages that contain the search, newest first: in all the viewer's
     * chats (each shown as its chat), or in one (each shown as its sender).
     *
     * @return Collection<int, array{id: int, conversation_id: int, title: string, item: array{type: string, other_user_id: int|null, avatar: string|null}, prefix: string, text: string, at: CarbonImmutable}>
     */
    public function foundMessages(User $viewer, string $search, ?ChatConversation $in = null, int $limit = 20): Collection
    {
        $search = trim($search);

        if (mb_strlen($search) < self::MIN_MESSAGE_SEARCH) {
            return collect();
        }

        $messages = $this->index->search($viewer, $search, $in, $limit)->values();
        $senders = User::query()->whereIn('id', $messages->pluck('sender_id')->filter()->unique())->with('employee')->get()->keyBy('id');
        $chats = ChatConversation::query()
            ->whereIn('id', $messages->pluck('conversation_id')->unique())
            ->with('participants.user.employee')
            ->get()
            ->keyBy('id');

        return $messages->map(function (ChatMessage $message) use ($viewer, $search, $in, $senders, $chats): array {
            /** @var ChatConversation $chat */
            $chat = $chats->get($message->conversation_id);
            $sender = $senders->get($message->sender_id);
            $senderName = $this->senderName($viewer, $message->sender_id, $sender);
            $person = $in ? $sender : $this->otherPerson($viewer, $chat);
            $asGroup = ! $in && $chat->isGroup();

            return [
                'id' => $message->id,
                'conversation_id' => $message->conversation_id,
                'title' => $in ? $senderName : ($asGroup ? (string) $chat->title : $this->nameOf($person)),
                'item' => [
                    'type' => $asGroup ? ChatConversation::TYPE_GROUP : ChatConversation::TYPE_PRIVATE,
                    'other_user_id' => $asGroup ? null : $person?->id,
                    'avatar' => $asGroup ? $this->groupPhoto($chat) : $this->avatarOf($person),
                ],
                'prefix' => ! $in && ($asGroup || $message->sender_id === $viewer->id) ? $senderName.':' : '',
                'text' => $this->excerpt($message, $search),
                'at' => $message->created_at,
            ];
        });
    }

    /** How many chats have something unread (muted ones not counted). */
    public function unreadChats(User $viewer): int
    {
        // Every page asks for this number: the chats' people, messages and files are not loaded for it.
        return $this->baseQuery($viewer)
            ->setEagerLoads([])
            ->reorder()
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
     * The people picked for a group, in the order they were picked.
     *
     * @param  list<int>  $userIds
     * @return Collection<int, array{id: int, name: string, avatar: string}>
     */
    public function picked(array $userIds): Collection
    {
        $order = array_flip($userIds);

        return User::query()
            ->whereIn('id', $userIds)
            ->with('employee')
            ->get()
            ->sortBy(fn (User $u): int => $order[$u->id])
            ->map(fn (User $u) => ['id' => $u->id, 'name' => $this->nameOf($u), 'avatar' => $this->avatarOf($u)])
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

    /** A group's photo, its address changing with the photo; null shows the group mark. */
    public function groupPhoto(ChatConversation $group): ?string
    {
        return $group->photo_path === null ? null : route('hr.chat.photo.show', [
            'conversation' => $group->id,
            'v' => substr(sha1($group->photo_path), 0, 8),
        ]);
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
        $other = $this->otherPerson($viewer, $conversation);
        $last = $conversation->lastMessage;
        $muted = $conversation->getAttribute('viewer_muted_until') !== null && now()->lt($conversation->getAttribute('viewer_muted_until'));
        $conversation->setAttribute('viewer_muted', $muted);

        return [
            'id' => $conversation->id,
            'type' => $conversation->type,
            'title' => $conversation->isGroup() ? (string) $conversation->title : $this->nameOf($other),
            'avatar' => $conversation->isGroup() ? $this->groupPhoto($conversation) : $this->avatarOf($other),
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

    private function senderName(User $viewer, ?int $senderId, ?User $sender): string
    {
        return $senderId === $viewer->id ? __('hr_chat.ui.you') : $this->nameOf($sender);
    }

    /** The other person in a private chat; null in a group. */
    private function otherPerson(User $viewer, ChatConversation $conversation): ?User
    {
        return $conversation->isPrivate()
            ? $conversation->participants->first(fn (ChatParticipant $p) => $p->user_id !== $viewer->id)?->user
            : null;
    }

    /** The part of a message (or the name of its file) around what was searched for. */
    private function excerpt(ChatMessage $message, string $search): string
    {
        $texts = collect([(string) $message->body, ...$message->attachments->map(fn ($file): string => (string) $file->original_name)])
            ->map(fn (string $text): string => trim(preg_replace('/\s+/u', ' ', $text) ?? ''))
            ->filter();

        foreach ($texts as $text) {
            if ($excerpt = Str::excerpt($text, $search, ['radius' => 40])) {
                return $excerpt;
            }
        }

        // Found by another form of its letters (أ for ا): from its start.
        return Str::limit((string) $texts->first(), self::PREVIEW_LENGTH);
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
