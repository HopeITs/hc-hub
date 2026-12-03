<?php

declare(strict_types=1);

namespace Modules\MediaRequests\Models;

use App\Concerns\RecordsActivity;
use App\Models\Media;
use App\Notifications\TracksActivity;
use Carbon\CarbonImmutable;
use Database\Factories\MediaRequestFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Modules\Core\Models\City;
use Modules\Core\Models\Program;
use Modules\MediaRequests\Enums\MediaRequestStatus;
use Modules\MediaRequests\Models\Concerns\BelongsToEmployees;
use Modules\MediaRequests\Models\Concerns\FiltersRequestLists;
use Modules\MediaRequests\Support\MediaRequestFiles;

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
class MediaRequest extends Model implements TracksActivity
{
    use BelongsToEmployees;
    use FiltersRequestLists;

    /** @use HasFactory<MediaRequestFactory> */
    use HasFactory;

    use RecordsActivity;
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

    /**
     * Every stored file of the request, whatever its group.
     *
     * @return MorphMany<Media, $this>
     */
    public function files(): MorphMany
    {
        return $this->morphMany(Media::class, 'mediable')->oldest('id');
    }

    /**
     * Files of one group: 'brief' (the requester's), 'draft' or 'result' (the team's).
     *
     * @param  'brief'|'draft'|'result'  $group
     * @return MorphMany<Media, $this>
     */
    public function filesIn(string $group): MorphMany
    {
        return $this->files()->where('collection', MediaRequestFiles::collectionFor($group)->value);
    }

    /**
     * HC_PACK: a ready-made pack handed over by the team, no design work.
     */
    public function isPack(): bool
    {
        return $this->service === '000';
    }

    /**
     * A LinkedIn post: photos from the team, text cleared before publishing.
     */
    public function isLinkedIn(): bool
    {
        return $this->service === '004';
    }

    /**
     * A new design the requester also wants printed.
     */
    public function wantsPrint(): bool
    {
        return $this->service === '001' && $this->type === 'new' && $this->answer('alsoPrint') === 'yes';
    }

    /**
     * Whether an approved result still goes to production (printing) before delivery.
     */
    public function needsProduction(): bool
    {
        return ($this->service === '001' && in_array($this->type, ['print', 'production'], true)) || $this->wantsPrint();
    }

    /**
     * Photos and filming end at the team's own check: no requester review.
     */
    public function shortPath(): bool
    {
        return $this->service === '002' || ($this->service === '003' && $this->type === 'shoot');
    }

    public function isOpen(): bool
    {
        return $this->status->isOpen();
    }

    /**
     * Who holds the next move: requester, program_manager, media_manager,
     * team or assignee; null once closed.
     */
    public function owner(): ?string
    {
        if ($this->status === MediaRequestStatus::OnHold) {
            return $this->held_by;
        }

        if ($this->status === MediaRequestStatus::Delivery && $this->assignee_id === null) {
            return 'team';
        }

        return $this->status->owner();
    }

    /**
     * Whether someone already nudged within the configured window.
     */
    public function nudgedRecently(): bool
    {
        return $this->last_nudged_at !== null
            && $this->last_nudged_at->greaterThan(now()->subHours((int) config('media-requests.nudge_every_hours', 24)));
    }

    /**
     * One of the request form's answers, by dot key.
     */
    public function answer(string $key, mixed $default = null): mixed
    {
        return data_get($this->answers ?? [], $key, $default);
    }

    public function activityModule(): string
    {
        return 'media-requests';
    }

    public function activityProgramId(): ?int
    {
        return $this->program_id;
    }

    public function activityLabel(): string
    {
        return trim($this->reference.' '.$this->title);
    }

    /**
     * @return list<string>
     */
    public function activityEmployeeFields(): array
    {
        return ['requester_id', 'assignee_id', 'program_approver_id', 'media_approver_id', 'text_ok_by'];
    }

    /**
     * Workflow steps record their own named event (MediaRequestWorkflow);
     * this only names a status change made outside it.
     *
     * @return array<string, string>
     */
    public function activityEvents(): array
    {
        return ['status' => 'status_changed'];
    }

    /**
     * Notifications for media requests are sent by the module (M07), not by
     * the activity fan-out.
     */
    protected function activityNotifies(): bool
    {
        return false;
    }

    /**
     * Bookkeeping columns that change on their own and say nothing to a reader.
     *
     * @return list<string>
     */
    protected function activityExcludedFields(): array
    {
        return ['status_changed_at', 'last_reminded_on', 'review_alerted_at'];
    }

    /**
     * @return array<string, mixed>
     */
    protected function activityProperties(string $event): array
    {
        return ['employee_id' => $this->requester_id, 'reference' => $this->reference];
    }
}
