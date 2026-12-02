<?php

declare(strict_types=1);

namespace Modules\Hr\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Core\Models\User;

/**
 * @property int $id
 * @property string $name
 * @property int|null $parent_id
 * @property int|null $user_id
 * @property bool $is_shared
 * @property bool|null $inherits_access
 * @property bool $is_policy_library
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable(['name', 'parent_id', 'user_id', 'is_shared', 'inherits_access'])]
class Folder extends Model
{
    /**
     * @return BelongsTo<Folder, $this>
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(Folder::class, 'parent_id');
    }

    /**
     * @return HasMany<Folder, $this>
     */
    public function children(): HasMany
    {
        return $this->hasMany(Folder::class, 'parent_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * People it is shared with one by one, each with a role (viewer / editor).
     *
     * @return BelongsToMany<User, $this>
     */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class)->withPivot('role');
    }

    /**
     * Groups it is shared with, each with a role (FolderAccess).
     *
     * @return HasMany<FolderGroupShare, $this>
     */
    public function groupShares(): HasMany
    {
        return $this->hasMany(FolderGroupShare::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['is_shared' => 'boolean', 'inherits_access' => 'boolean', 'is_policy_library' => 'boolean'];
    }
}
