<?php

declare(strict_types=1);

namespace Modules\MediaRequests\Models;

use Carbon\CarbonImmutable;
use Database\Factories\MediaRequestFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Modules\Core\Models\City;
use Modules\Core\Models\Program;
use Modules\MediaRequests\Enums\MediaRequestStatus;
use Modules\MediaRequests\Models\Concerns\BelongsToEmployees;

/**
 * One request to the media team, tracked from approval to delivery.
 *
 * Services: 001 design, 002 photo, 003 video, 004 LinkedIn post, 000 HC_PACK.
 * People are hub employees; the requester can never be deleted while a
 * request exists, every other person column is nulled with its employee.
 * Lists must eager-load `requester`, `assignee`, `program` and `city` as the
 * page shows them; nothing is loaded by default.
 *
 * @property int $id
 * @property string $reference
 * @property int $requester_id
 * @property int|null $program_id
 * @property int|null $city_id
 * @property string $service
 * @property string $type
 * @property string $item_code
 * @property string $title
 * @property string|null $description
 * @property array<string, mixed>|null $answers
 * @property list<string>|null $pack_files
 * @property CarbonImmutable|null $needed_by
 * @property string|null $rush_reason
 * @property string|null $delivery_channel
 * @property string|null $delivery_contact
 * @property MediaRequestStatus $status
 * @property CarbonImmutable|null $status_changed_at
 * @property MediaRequestStatus|null $return_to
 * @property string|null $held_by
 * @property bool $needs_program_approval
 * @property int|null $program_approver_id
 * @property CarbonImmutable|null $program_approved_at
 * @property int|null $media_approver_id
 * @property CarbonImmutable|null $media_approved_at
 * @property int|null $assignee_id
 * @property string|null $priority
 * @property CarbonImmutable|null $planned_for
 * @property bool $internal_ok
 * @property int $revisions
 * @property string|null $draft_link
 * @property string|null $result_link
 * @property string|null $archive_link
 * @property string|null $archive_name
 * @property CarbonImmutable|null $last_nudged_at
 * @property CarbonImmutable|null $last_reminded_on
 * @property CarbonImmutable|null $review_alerted_at
 * @property CarbonImmutable|null $text_ok_at
 * @property int|null $text_ok_by
 * @property CarbonImmutable|null $delivered_at
 * @property string|null $imported_from
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property CarbonImmutable|null $deleted_at
 */
#[Fillable([
    'reference', 'requester_id', 'program_id', 'city_id', 'service', 'type', 'item_code',
    'title', 'description', 'answers', 'pack_files', 'needed_by', 'rush_reason',
    'delivery_channel', 'delivery_contact', 'status', 'status_changed_at', 'return_to', 'held_by',
    'needs_program_approval', 'program_approver_id', 'program_approved_at',
    'media_approver_id', 'media_approved_at', 'assignee_id', 'priority', 'planned_for',
    'internal_ok', 'revisions', 'draft_link', 'result_link', 'archive_link', 'archive_name',
    'last_nudged_at', 'last_reminded_on', 'review_alerted_at', 'text_ok_at', 'text_ok_by',
    'delivered_at', 'imported_from',
])]
class MediaRequest extends Model
{
    use BelongsToEmployees;

    /** @use HasFactory<MediaRequestFactory> */
    use HasFactory;

    use SoftDeletes;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'answers' => 'array',
            'pack_files' => 'array',
            'needed_by' => 'date',
            'planned_for' => 'date',
            'last_reminded_on' => 'date',
            'status' => MediaRequestStatus::class,
            'return_to' => MediaRequestStatus::class,
            'status_changed_at' => 'datetime',
            'program_approved_at' => 'datetime',
            'media_approved_at' => 'datetime',
            'last_nudged_at' => 'datetime',
            'review_alerted_at' => 'datetime',
            'text_ok_at' => 'datetime',
            'delivered_at' => 'datetime',
            'needs_program_approval' => 'boolean',
            'internal_ok' => 'boolean',
            'revisions' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Model, $this>
     */
    public function requester(): BelongsTo
    {
        return $this->belongsToEmployee('requester_id');
    }

    /**
     * @return BelongsTo<Model, $this>
     */
    public function assignee(): BelongsTo
    {
        return $this->belongsToEmployee('assignee_id');
    }

    /**
     * @return BelongsTo<Model, $this>
     */
    public function programApprover(): BelongsTo
    {
        return $this->belongsToEmployee('program_approver_id');
    }

    /**
     * @return BelongsTo<Model, $this>
     */
    public function mediaApprover(): BelongsTo
    {
        return $this->belongsToEmployee('media_approver_id');
    }

    /**
     * @return BelongsTo<Model, $this>
     */
    public function textApprover(): BelongsTo
    {
        return $this->belongsToEmployee('text_ok_by');
    }

    /**
     * @return BelongsTo<Program, $this>
     */
    public function program(): BelongsTo
    {
        return $this->belongsTo(Program::class);
    }

    /**
     * @return BelongsTo<City, $this>
     */
    public function city(): BelongsTo
    {
        return $this->belongsTo(City::class);
    }

    /**
     * Oldest first.
     *
     * @return HasMany<MediaRequestComment, $this>
     */
    public function comments(): HasMany
    {
        return $this->hasMany(MediaRequestComment::class)->oldest();
    }

    /**
     * @return HasMany<MediaAssistantLog, $this>
     */
    public function assistantLogs(): HasMany
    {
        return $this->hasMany(MediaAssistantLog::class);
    }
}
