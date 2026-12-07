<?php

declare(strict_types=1);

namespace Modules\Hr\Models;

use Carbon\CarbonImmutable;
use Database\Factories\RecruitmentEvaluationIndicatorFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Models\Program;

/**
 * One indicator a reviewer marks green, red or not observed on a candidate
 * (M6). The catalogue is edited by HR with recruitment-indicators.manage;
 * which indicators apply to a candidate depends on the position
 * (RecruitmentEvaluationIndicators).
 *
 * @property int $id
 * @property string $key
 * @property string $scope
 * @property int|null $program_id
 * @property string $label_en
 * @property string $label_ar
 * @property int $sort_order
 * @property bool $is_active
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable(['key', 'scope', 'program_id', 'label_en', 'label_ar', 'sort_order', 'is_active'])]
class RecruitmentEvaluationIndicator extends Model
{
    /** @use HasFactory<RecruitmentEvaluationIndicatorFactory> */
    use HasFactory;

    public const SCOPES = ['general', 'leadership', 'programme', 'department', 'position_title'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'sort_order' => 'integer'];
    }

    /**
     * @return BelongsTo<Program, $this>
     */
    public function program(): BelongsTo
    {
        return $this->belongsTo(Program::class);
    }

    public function label(): string
    {
        return app()->getLocale() === 'ar' ? $this->label_ar : $this->label_en;
    }
}
