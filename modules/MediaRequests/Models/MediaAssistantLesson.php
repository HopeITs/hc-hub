<?php

declare(strict_types=1);

namespace Modules\MediaRequests\Models;

use Carbon\CarbonImmutable;
use Database\Factories\MediaAssistantLessonFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Models\City;
use Modules\Core\Models\Program;
use Modules\MediaRequests\Models\Concerns\BelongsToEmployees;

/**
 * Something the media manager taught the request assistant: a phrase and its
 * synonyms, and what they mean (request, generator, pack or reply).
 *
 * @property int $id
 * @property string $phrase
 * @property list<string>|null $keywords
 * @property string $meaning
 * @property string|null $service
 * @property string|null $type
 * @property string|null $format
 * @property string|null $tool
 * @property string|null $pack_query
 * @property string|null $reply
 * @property int|null $program_id
 * @property int|null $city_id
 * @property int|null $employee_id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable(['phrase', 'keywords', 'meaning', 'service', 'type', 'format', 'tool', 'pack_query', 'reply', 'program_id', 'city_id', 'employee_id'])]
class MediaAssistantLesson extends Model
{
    use BelongsToEmployees;

    /** @use HasFactory<MediaAssistantLessonFactory> */
    use HasFactory;

    /** What a lesson can lead to. */
    public const MEANINGS = ['request', 'generator', 'pack', 'reply'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['keywords' => 'array'];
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
     * Who taught it.
     *
     * @return BelongsTo<Model, $this>
     */
    public function teacher(): BelongsTo
    {
        return $this->belongsToEmployee('employee_id');
    }
}
