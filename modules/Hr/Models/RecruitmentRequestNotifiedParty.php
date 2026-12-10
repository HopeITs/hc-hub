<?php

declare(strict_types=1);

namespace Modules\Hr\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Models\User;

/**
 * Somebody told of a submitted request version without being asked to decide
 * it (M3): an accountant of the request's city, or HR Syria. One row per
 * version, person and party; written by RecruitmentNotifiedParties.
 *
 * @property int $id
 * @property int $request_id
 * @property int|null $request_version_id
 * @property int $user_id
 * @property string $party
 * @property CarbonImmutable $notified_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable(['request_id', 'request_version_id', 'user_id', 'party', 'notified_at'])]
class RecruitmentRequestNotifiedParty extends Model
{
    public const ACCOUNTANT = 'accountant';

    public const HR_SYRIA = 'hr_syria';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['notified_at' => 'datetime'];
    }

    /**
     * @return BelongsTo<RecruitmentRequest, $this>
     */
    public function request(): BelongsTo
    {
        return $this->belongsTo(RecruitmentRequest::class, 'request_id');
    }

    /**
     * @return BelongsTo<RecruitmentRequestVersion, $this>
     */
    public function requestVersion(): BelongsTo
    {
        return $this->belongsTo(RecruitmentRequestVersion::class, 'request_version_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
