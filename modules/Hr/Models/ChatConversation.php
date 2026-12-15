<?php

namespace Modules\Hr\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Core\Models\User;

/**
 * A chat: private (exactly two people) or a group.
 *
 * Who may read it is decided by membership alone (ChatConversationPolicy):
 * no role, including super-admin and HR, can see a conversation they are not
 * a current member of.
 *
 * @property int $id
 * @property string $type
 * @property string|null $title
 * @property string|null $photo_path
 * @property int|null $owner_id
 * @property string|null $direct_key
 * @property int|null $last_message_id
 * @property CarbonImmutable|null $last_message_at
 * @property-read Collection<int, ChatParticipant> $participants
 */
class ChatConversation extends Model
{
    public const TYPE_PRIVATE = 'private';

    public const TYPE_GROUP = 'group';

    // "messenger_", not "chat_": an earlier, unrelated chat experiment left
    // chat_* tables in some databases.
    protected $table = 'messenger_conversations';

    protected $fillable = ['type', 'title', 'photo_path', 'owner_id', 'direct_key', 'last_message_id', 'last_message_at'];

    protected $casts = [
        'last_message_at' => 'datetime',
    ];

    /** The key that makes a private chat between two people unique. */
    public static function directKey(int $userA, int $userB): string
    {
        return min($userA, $userB).':'.max($userA, $userB);
    }

    public function isGroup(): bool
    {
        return $this->type === self::TYPE_GROUP;
    }

    public function isPrivate(): bool
    {
        return $this->type === self::TYPE_PRIVATE;
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    /**
     * Everyone who was ever a member, including those who left.
     *
     * @return HasMany<ChatParticipant, $this>
     */
    public function participants(): HasMany
    {
        return $this->hasMany(ChatParticipant::class, 'conversation_id');
    }

    /**
     * @return HasMany<ChatParticipant, $this>
     */
    public function activeParticipants(): HasMany
    {
        return $this->participants()->whereNull('left_at');
    }

    /**
     * @return HasMany<ChatMessage, $this>
     */
    public function messages(): HasMany
    {
        return $this->hasMany(ChatMessage::class, 'conversation_id');
    }

    /**
     * @return BelongsTo<ChatMessage, $this>
     */
    public function lastMessage(): BelongsTo
    {
        return $this->belongsTo(ChatMessage::class, 'last_message_id');
    }

    /** The current membership row of this user, or null. */
    public function participantFor(User|int $user): ?ChatParticipant
    {
        $userId = $user instanceof User ? $user->id : $user;

        if ($this->relationLoaded('participants')) {
            return $this->participants->first(fn (ChatParticipant $p) => $p->user_id === $userId && $p->left_at === null);
        }

        return $this->activeParticipants()->where('user_id', $userId)->first();
    }

    /** In a private chat: the other person. */
    public function otherParticipantFor(User|int $user): ?ChatParticipant
    {
        $userId = $user instanceof User ? $user->id : $user;

        return $this->participants()->where('user_id', '!=', $userId)->first();
    }

    /**
     * Conversations this user is currently a member of.
     *
     * @param  Builder<ChatConversation>  $query
     */
    public function scopeForUser(Builder $query, User|int $user): void
    {
        $userId = $user instanceof User ? $user->id : $user;

        $query->whereHas('participants', fn (Builder $p) => $p->where('user_id', $userId)->whereNull('left_at'));
    }
}
