<?php

declare(strict_types=1);

namespace Modules\Hr\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A member's place at one meeting: expected, present, online or absent (and
 * the request that made them absent).
 *
 * @property int $id
 * @property int $board_meeting_id
 * @property int $employee_id
 * @property string $status
 * @property string|null $absence_reason
 * @property string|null $absence_request
 * @property CarbonImmutable|null $absence_decided_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable(['board_meeting_id', 'employee_id', 'status', 'absence_reason', 'absence_request', 'absence_decided_at'])]
class BoardMeetingAttendee extends Model
{
    public const string EXPECTED = 'expected';

    public const string PRESENT = 'present';

    public const string ONLINE = 'online';

    public const string ABSENT = 'absent';

    public const array STATUSES = [self::EXPECTED, self::PRESENT, self::ONLINE, self::ABSENT];

    public const string REQUEST_PENDING = 'pending';

    public const string REQUEST_APPROVED = 'approved';

    public const string REQUEST_REJECTED = 'rejected';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['absence_decided_at' => 'datetime'];
    }

    /**
     * @return BelongsTo<BoardMeeting, $this>
     */
    public function meeting(): BelongsTo
    {
        return $this->belongsTo(BoardMeeting::class, 'board_meeting_id');
    }

    /**
     * @return BelongsTo<Employee, $this>
     */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }
}
