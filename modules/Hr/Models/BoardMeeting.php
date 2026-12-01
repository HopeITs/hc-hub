<?php

declare(strict_types=1);

namespace Modules\Hr\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Core\Models\User;

/**
 * One meeting of the board. Its minutes (sections and follow-ups) are written
 * by the secretary and become readable by the members once published; until
 * then they are a draft only the writers see.
 *
 * @property int $id
 * @property int $number
 * @property CarbonImmutable $starts_at
 * @property CarbonImmutable|null $ends_at
 * @property string|null $location
 * @property string|null $room
 * @property string|null $purpose
 * @property string|null $led_by
 * @property string $status
 * @property string $source
 * @property string|null $archive_path
 * @property string|null $archive_name
 * @property string|null $archive_mime
 * @property string|null $archive_text
 * @property string|null $cancel_reason
 * @property CarbonImmutable|null $reminded_at
 * @property CarbonImmutable|null $published_at
 * @property CarbonImmutable|null $reopened_at
 * @property int|null $reopened_by
 * @property string|null $reopen_reason
 * @property string|null $prepared_by
 * @property int|null $created_by
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable([
    'number', 'starts_at', 'ends_at', 'location', 'room', 'purpose', 'led_by', 'status',
    'cancel_reason', 'reminded_at', 'published_at', 'prepared_by', 'created_by',
    'reopened_at', 'reopened_by', 'reopen_reason',
    'source', 'archive_path', 'archive_name', 'archive_mime', 'archive_text',
])]
class BoardMeeting extends Model
{
    public const string SCHEDULED = 'scheduled';

    public const string CANCELLED = 'cancelled';

    public const string NUMBER_LOCK = 'board-meetings:number';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'number' => 'integer',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'reminded_at' => 'datetime',
            'published_at' => 'datetime',
            'reopened_at' => 'datetime',
        ];
    }

    /**
     * @return HasMany<BoardMeetingAttendee, $this>
     */
    public function attendees(): HasMany
    {
        return $this->hasMany(BoardMeetingAttendee::class);
    }

    /**
     * @return HasMany<BoardMeetingSection, $this>
     */
    public function sections(): HasMany
    {
        return $this->hasMany(BoardMeetingSection::class)->orderBy('sort')->orderBy('id');
    }

    /**
     * @return HasMany<BoardMeetingFollowUp, $this>
     */
    public function followUps(): HasMany
    {
        return $this->hasMany(BoardMeetingFollowUp::class)->orderBy('sort')->orderBy('id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function isCancelled(): bool
    {
        return $this->status === self::CANCELLED;
    }

    public function isPublished(): bool
    {
        return $this->published_at !== null;
    }

    /**
     * Minutes of a meeting held before the system, kept as the original file.
     */
    public function isArchive(): bool
    {
        return $this->source === 'archive';
    }

    /**
     * Its time has come: the date can no longer move, and attendance can be taken.
     */
    public function hasStarted(): bool
    {
        return $this->starts_at->lessThanOrEqualTo(now());
    }

    /**
     * Still ahead of us and still on.
     */
    public function isUpcoming(): bool
    {
        return ! $this->isCancelled() && $this->starts_at->isFuture();
    }

    /**
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function upcoming(Builder $query): void
    {
        $query->where('status', self::SCHEDULED)->where('starts_at', '>=', now());
    }

    public static function nextNumber(): int
    {
        return ((int) static::query()->max('number')) + 1;
    }
}
