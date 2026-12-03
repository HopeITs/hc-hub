<?php

declare(strict_types=1);

namespace Modules\MediaRequests\Models;

use Carbon\CarbonImmutable;
use Database\Factories\MediaAssistantLogFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Models\City;
use Modules\Core\Models\Program;
use Modules\MediaRequests\Models\Concerns\BelongsToEmployees;

/**
 * One sentence typed to the request assistant, what it understood and what the
 * person finally asked for.
 *
 * @property int $id
 * @property int|null $employee_id
 * @property string $text
 * @property bool $understood
 * @property string|null $service
 * @property string|null $type
 * @property array<string, mixed>|null $answers
 * @property int|null $program_id
 * @property int|null $city_id
 * @property CarbonImmutable|null $needed_by
 * @property list<string>|null $asked
 * @property int|null $media_request_id
 * @property string|null $final_service
 * @property string|null $final_type
 * @property bool $corrected
 * @property int|null $lesson_id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable([
    'employee_id', 'text', 'understood', 'service', 'type', 'answers', 'program_id', 'city_id',
    'needed_by', 'asked', 'media_request_id', 'final_service', 'final_type', 'corrected', 'lesson_id',
])]
class MediaAssistantLog extends Model
{
    use BelongsToEmployees;

    /** @use HasFactory<MediaAssistantLogFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'understood' => 'boolean',
            'corrected' => 'boolean',
            'answers' => 'array',
            'asked' => 'array',
            'needed_by' => 'date',
        ];
    }

    /**
     * @return BelongsTo<Model, $this>
     */
    public function employee(): BelongsTo
    {
        return $this->belongsToEmployee('employee_id');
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
     * @return BelongsTo<MediaAssistantLesson, $this>
     */
    public function lesson(): BelongsTo
    {
        return $this->belongsTo(MediaAssistantLesson::class);
    }

    /**
     * @return BelongsTo<MediaRequest, $this>
     */
    public function mediaRequest(): BelongsTo
    {
        return $this->belongsTo(MediaRequest::class);
    }
}
