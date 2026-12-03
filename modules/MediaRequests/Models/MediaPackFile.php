<?php

declare(strict_types=1);

namespace Modules\MediaRequests\Models;

use Carbon\CarbonImmutable;
use Database\Factories\MediaPackFileFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\MediaRequests\Models\Concerns\BelongsToEmployees;

/**
 * A change to HC_PACK made in the app: a file added or replaced, or one taken out.
 *
 * @property int $id
 * @property string $path
 * @property string|null $stored
 * @property int $size
 * @property bool $removed
 * @property int|null $employee_id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable(['path', 'stored', 'size', 'removed', 'employee_id'])]
class MediaPackFile extends Model
{
    use BelongsToEmployees;

    /** @use HasFactory<MediaPackFileFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['removed' => 'boolean', 'size' => 'integer'];
    }

    /**
     * Who made the change.
     *
     * @return BelongsTo<Model, $this>
     */
    public function employee(): BelongsTo
    {
        return $this->belongsToEmployee('employee_id');
    }

    /**
     * The disk path of the uploaded file. `stored` is "keyid|path" for a
     * file encrypted at rest, or the bare path of a legacy plaintext one.
     */
    public function storedPath(): ?string
    {
        return $this->stored === null ? null : (str_contains($this->stored, '|') ? explode('|', $this->stored, 2)[1] : $this->stored);
    }

    /**
     * The key the uploaded file was encrypted with; null for a plaintext file.
     */
    public function storedKeyId(): ?string
    {
        return $this->stored !== null && str_contains($this->stored, '|') ? explode('|', $this->stored, 2)[0] : null;
    }
}
