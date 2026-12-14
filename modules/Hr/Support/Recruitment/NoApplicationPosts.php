<?php

declare(strict_types=1);

namespace Modules\Hr\Support\Recruitment;

use App\Support\ArabicText;
use Modules\Hr\Models\Position;

/**
 * Posts recruited without an application stage (hc-hr M5): the Center Keeper.
 *
 * The list is `recruitment.no_application_position_titles`; no title is
 * written in a service. A position is one of them when its English or Arabic
 * title matches an entry once both are folded the way people type them
 * (case, spacing, Arabic diacritics and alef forms), so the positions' own
 * "مُدَبِرة مركز" matches "مدبرة مركز".
 *
 * Read by the campaign form (preselects the mode) and by M6's evaluation
 * indicators (the position-title scope).
 */
final class NoApplicationPosts
{
    public static function includes(?Position $position): bool
    {
        if ($position === null) {
            return false;
        }

        $titles = array_map(self::fold(...), (array) RecruitmentConfig::get('recruitment.no_application_position_titles', []));
        $own = array_filter([self::fold((string) $position->title_en), self::fold((string) $position->title_ar)], fn (string $title): bool => $title !== '');

        return array_intersect($titles, $own) !== [];
    }

    private static function fold(mixed $title): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', ArabicText::normalize((string) $title)));
    }
}
