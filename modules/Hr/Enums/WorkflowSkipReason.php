<?php

declare(strict_types=1);

namespace Modules\Hr\Enums;

/**
 * Why a step was skipped.

 * Value 3 (NoManagerOnPosition) is retired and must not be reused: a position
 * with no manager whose holder does not hold submit-without-manager has its
 * submission rejected rather than the step skipped (D28).
 */
enum WorkflowSkipReason: int
{
    case SelfApprovalEscalated = 1;

    case TopLevelRequester = 2;

    /** The requester is the only person who could have decided this step. */
    case RequesterIsApprover = 3;

    /** The step was removed from the workflow while the request waited on it (M3). */
    case StepRetired = 4;

    /**
     * @return array<string, mixed>
     */
    public static function getLocalizedName(int $value): array
    {
        $val = match ($value) {
            self::SelfApprovalEscalated->value => ['text' => ['en' => "Escalated to the approver's manager", 'ar' => 'صُعِّدت لمدير الموافِق'], 'color' => 'secondary-medium'],
            self::TopLevelRequester->value => ['text' => ['en' => 'Requester is at the top of the org chart', 'ar' => 'المُقدِّم على رأس الهيكل'], 'color' => 'secondary-medium'],
            self::StepRetired->value => ['text' => ['en' => 'The step was removed from the workflow', 'ar' => 'أُزيلت الخطوة من مسار الموافقات'], 'color' => 'secondary-medium'],
            default => ['text' => ['en' => 'Unknown', 'ar' => 'غير معروف'], 'color' => 'secondary-light'],
        };

        return [
            'value' => $val['text'][app()->getLocale()],
            'color' => $val['color'],
        ];
    }
}
