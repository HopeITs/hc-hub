<?php

declare(strict_types=1);

namespace Modules\Hr\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A row of the follow-up table: the subject, what is required, and who or
 * which body it waits on. It lives on after the minutes: open until marked
 * done, or carried into a later meeting (the copy keeps carried_from_id).
 *
 * @property int $id
 * @property int $board_meeting_id
 * @property string $topic
 * @property string|null $required
 * @property string|null $party
 * @property int|null $employee_id
 * @property string $status
 * @property CarbonImmutable|null $done_at
 * @property int|null $done_by
 * @property int|null $carried_from_id
 * @property CarbonImmutable|null $notified_at
 * @property int $sort
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable([
    'board_meeting_id', 'topic', 'required', 'party', 'employee_id', 'status', 'sort',
    'done_at', 'done_by', 'carried_from_id', 'notified_at',
])]
class BoardMeetingFollowUp extends Model
{
    public const string OPEN = 'open';

    public const string DONE = 'done';

    public const string CARRIED = 'carried';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['done_at' => 'datetime', 'notified_at' => 'datetime'];
    }

    /**
     * @return BelongsTo<BoardMeeting, $this>
     */
    public function meeting(): BelongsTo
    {
        return $this->belongsTo(BoardMeeting::class, 'board_meeting_id');
    }

    /**
     * @return BelongsTo<self, $this>
     */
    public function carriedFrom(): BelongsTo
    {
        return $this->belongsTo(self::class, 'carried_from_id');
    }

    public function isOpen(): bool
    {
        return $this->status === self::OPEN;
    }

    /**
     * @return BelongsTo<Employee, $this>
     */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }
}
