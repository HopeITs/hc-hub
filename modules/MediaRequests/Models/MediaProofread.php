<?php

declare(strict_types=1);

namespace Modules\MediaRequests\Models;

use Carbon\CarbonImmutable;
use Database\Factories\MediaProofreadFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\MediaRequests\Models\Concerns\BelongsToEmployees;

/**
 * One proofreading check, private to the employee who ran it.
 *
 * @property int $id
 * @property int $employee_id
 * @property string $source
 * @property string $original
 * @property string $corrected
 * @property array<string, mixed>|null $result
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable(['employee_id', 'source', 'original', 'corrected', 'result'])]
class MediaProofread extends Model
{
    /** How many checks each person keeps; older ones are dropped. */
    public const int KEEP = 50;

    use BelongsToEmployees;

    /** @use HasFactory<MediaProofreadFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['result' => 'array'];
    }

    /**
     * @return BelongsTo<Model, $this>
     */
    public function employee(): BelongsTo
    {
        return $this->belongsToEmployee('employee_id');
    }
}
