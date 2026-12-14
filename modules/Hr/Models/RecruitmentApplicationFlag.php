<?php

declare(strict_types=1);

namespace Modules\Hr\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Models\User;

/**
 * @property int $id
 * @property int $application_id
 * @property string $type
 * @property string $category
 * @property string $reason
 * @property string|null $note
 * @property array{key: string, label_en: string, label_ar: string, scope: string}|null $indicator_snapshot
 * @property int $created_by_user_id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Hidden(['indicator_snapshot'])]
class RecruitmentApplicationFlag extends Model
{
    public const TYPE_GREEN = 'green';

    public const TYPE_RED = 'red';

    protected $guarded = ['id'];

    public function application(): BelongsTo
    {
        return $this->belongsTo(RecruitmentApplication::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    /** @return array<int, string> */
    public static function types(): array
    {
        return [self::TYPE_GREEN, self::TYPE_RED];
    }

    /** @return array<string, array<string, string>> */
    public static function reasons(): array
    {
        return [
            'technical' => ['strong' => 'strong', 'below_requirement' => 'below_requirement'],
            'ethics' => ['integrity' => 'integrity', 'concern' => 'concern'],
            'communication' => ['strong' => 'strong', 'weak' => 'weak'],
            'reliability' => ['dependable' => 'dependable', 'concern' => 'concern'],
            'experience' => ['relevant' => 'relevant', 'insufficient' => 'insufficient'],
            'eligibility' => ['verified' => 'verified', 'issue' => 'issue'],
        ];
    }

    public function typeLabel(): string
    {
        return __('hr_recruitment.applicant_ui.flags.types.'.$this->type);
    }

    public function categoryLabel(): string
    {
        if ($this->indicator_snapshot !== null) {
            return __('hr_recruitment.evaluation_indicators.title');
        }

        return __('hr_recruitment.applicant_ui.flags.categories.'.$this->category);
    }

    public function reasonLabel(): string
    {
        if ($this->indicator_snapshot !== null) {
            return $this->indicator_snapshot[app()->getLocale() === 'ar' ? 'label_ar' : 'label_en'];
        }

        $snapshot = $this->indicator_snapshot;
        $locale = app()->getLocale() === 'ar' ? 'ar' : 'en';
        $fallbackLocale = $locale === 'ar' ? 'en' : 'ar';

        foreach ([$locale, $fallbackLocale] as $language) {
            $label = $snapshot['label_'.$language] ?? null;
            if (is_string($label) && trim($label) !== '') {
                return $label;
            }
        }

        return __('hr_recruitment.applicant_ui.flags.reasons.'.$this->reason);
    }

    protected function casts(): array
    {
        return ['indicator_snapshot' => 'array'];
    }
}
