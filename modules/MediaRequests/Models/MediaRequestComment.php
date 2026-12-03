<?php

declare(strict_types=1);

namespace Modules\MediaRequests\Models;

use Carbon\CarbonImmutable;
use Database\Factories\MediaRequestCommentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\MediaRequests\Models\Concerns\BelongsToEmployees;

/**
 * One message in the conversation on a request. The author is nulled when
 * their employee record goes. Lists must eager-load `author`.
 *
 * @property int $id
 * @property int $media_request_id
 * @property int|null $employee_id
 * @property string $body
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable(['media_request_id', 'employee_id', 'body'])]
class MediaRequestComment extends Model
{
    use BelongsToEmployees;

    /** @use HasFactory<MediaRequestCommentFactory> */
    use HasFactory;

    /**
     * @return BelongsTo<MediaRequest, $this>
     */
    public function mediaRequest(): BelongsTo
    {
        return $this->belongsTo(MediaRequest::class);
    }

    /**
     * @return BelongsTo<Model, $this>
     */
    public function author(): BelongsTo
    {
        return $this->belongsToEmployee('employee_id');
    }
}
