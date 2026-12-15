<?php

declare(strict_types=1);

namespace Modules\Tracking\Enums;

use App\Enums\Concerns\HasStatusTone;
use App\Enums\Concerns\HasTranslatedLabel;
use App\Enums\StatusTone;

/**
 * Where a place's monthly report template stands (`report_templates.status`,
 * contracts.md §12.4): pre-filled and waiting for MEAL, or confirmed. The
 * first confirmation lets the place's waiting centers start reporting
 * (ConfirmReportTemplate).
 *
 * Values are lower case and casing is part of the value.
 */
enum ReportTemplateStatus: string implements HasStatusTone
{
    use HasTranslatedLabel;

    case Pending = 'pending';
    case Confirmed = 'confirmed';

    /**
     * All status values, for validation rules and console prompts.
     *
     * @return array<int, string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    /**
     * The shared visual tone for this case (W-28); exhaustive, no default arm.
     */
    public function tone(): StatusTone
    {
        return match ($this) {
            self::Pending => StatusTone::Warn,
            self::Confirmed => StatusTone::Good,
        };
    }

    /**
     * The Heroicon drawn before the label in every badge and pill.
     */
    public function icon(): string
    {
        return match ($this) {
            self::Pending => 'clock',
            self::Confirmed => 'check-circle',
        };
    }
}
