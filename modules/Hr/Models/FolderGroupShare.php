<?php

declare(strict_types=1);

namespace Modules\Hr\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A folder shared with a group, kept as the group (FolderAccess): whoever is in
 * it now has access, so joining the group gives it and leaving takes it.
 *
 * @property int $id
 * @property int $folder_id
 * @property string $group_type
 * @property int $group_id
 * @property string $role
 * @property int|null $shared_by_user_id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable(['folder_id', 'group_type', 'group_id', 'role', 'shared_by_user_id'])]
class FolderGroupShare extends Model
{
    /**
     * @return BelongsTo<Folder, $this>
     */
    public function folder(): BelongsTo
    {
        return $this->belongsTo(Folder::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['group_id' => 'integer'];
    }
}
