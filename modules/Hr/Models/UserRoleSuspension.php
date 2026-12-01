<?php

declare(strict_types=1);

namespace Modules\Hr\Models;

use App\Models\Role;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Models\User;

/**
 * An HR raised role stood down while its holder has no running contract
 * (Modules\Hr\Support\Access\OrgRoleSync). Tracking roles are never suspended.
 *
 * @property int $id
 * @property int $user_id
 * @property int $role_id
 * @property string $reason
 * @property CarbonImmutable $suspended_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable(['user_id', 'role_id', 'reason', 'suspended_at'])]
class UserRoleSuspension extends Model
{
    public const REASON_NO_CONTRACT = 'no_running_contract';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['suspended_at' => 'datetime'];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Role, $this>
     */
    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }
}
