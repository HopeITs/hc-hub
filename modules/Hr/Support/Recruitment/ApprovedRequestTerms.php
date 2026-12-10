<?php

declare(strict_types=1);

namespace Modules\Hr\Support\Recruitment;

use Illuminate\Support\Carbon;
use Modules\Hr\Enums\ContractPlace;
use Modules\Hr\Enums\ContractType as EmploymentType;
use Modules\Hr\Models\ContractType;
use Modules\Hr\Models\RecruitmentApplication;
use Modules\Hr\Models\RecruitmentRequestPositionDetail;

/**
 * What the approved recruitment request said about the position, in the
 * offer form's own field names (scenario P5): the offer starts from it, and
 * every field HR changes is recorded as "differs from the approved request".
 * Never blocking.
 *
 * Read from the latest version of the request the vacancy was opened from.
 * A vacancy opened without a request has none. The salary is in here:
 * callers show it only to whom may see the offer's pay.
 */
class ApprovedRequestTerms
{
    /**
     * The whole prefill of a new offer when the vacancy came from an approved
     * request: its own terms, and for every field it does not carry the same
     * default a direct opening gets (defaults()).
     *
     * @return array<string, int|string> empty when there is no approved request
     */
    public static function forApplication(RecruitmentApplication $application): array
    {
        $detail = self::detail($application);

        if ($detail === null) {
            return [];
        }

        $terms = self::requestTerms($detail);

        return $terms + self::defaults($terms);
    }

    /**
     * What a field the request leaves out starts as, from the contract type
     * and the contract rules (recruitment.conversions): the working week, the
     * end of a trial / of the year, the probation of a trial (trial_months ×
     * 30 days, so the offer and the contract it becomes cannot disagree), the
     * work type, on site. A direct opening (no request) starts from these
     * alone. Only fields not in $known are returned; a field with no honest
     * default (salary, start date, contract type) is left out.
     *
     * @param  array<string, int|string>  $known  terms already decided
     * @return array<string, int|string>
     */
    public static function defaults(array $known = []): array
    {
        $contractType = ($known['contractTypeId'] ?? '') !== ''
            ? ContractType::query()->recruitmentOptions()->find($known['contractTypeId'])
            : null;
        $service = $contractType?->category === 'service';
        $fullWeek = (int) RecruitmentConfig::get('recruitment.conversions.weekly_hours', 40);
        $trialMonths = (int) RecruitmentConfig::get('recruitment.conversions.trial_months', 3);
        $weeklyHours = $known['weeklyHours'] ?? ($service ? 0 : $fullWeek);

        $defaults = [
            'weeklyHours' => $weeklyHours,
            'probationDays' => $trialMonths * 30,
            'place' => ContractPlace::Onsite->value,
        ];

        if ($contractType !== null) {
            $defaults['employmentType'] = match (true) {
                $service => EmploymentType::Freelance->value,
                (int) $weeklyHours >= $fullWeek => EmploymentType::FullTime->value,
                default => EmploymentType::PartTime->value,
            };
        }

        if (($known['startDate'] ?? '') !== '' && ($known['endDate'] ?? '') === '') {
            $start = Carbon::parse((string) $known['startDate'])->startOfDay();
            $defaults['endDate'] = ($contractType?->category === 'trial'
                ? $start->copy()->addMonthsNoOverflow($trialMonths)
                : $start->copy()->endOfYear()->startOfDay())->toDateString();
        }

        return array_diff_key($defaults, array_filter($known, fn (int|string $value): bool => $value !== ''));
    }

    /**
     * The fields whose value is not the approved one (names only, never a
     * value). A field the request does not carry is never "different".
     *
     * @param  array<string, mixed>  $approved  forApplication()
     * @param  array<string, mixed>  $offer  the form's values
     * @return array<int, string>
     */
    public static function differences(array $approved, array $offer): array
    {
        return array_values(array_filter(
            array_keys($approved),
            fn (string $field): bool => self::normalize($field, $offer[$field] ?? '') !== self::normalize($field, $approved[$field]),
        ));
    }

    /** @return array<string, int|string> */
    private static function requestTerms(RecruitmentRequestPositionDetail $detail): array
    {
        $contractType = $detail->contract_type_id
            ? ContractType::query()->recruitmentOptions()->find($detail->contract_type_id)
            : null;

        $terms = [
            'salary' => $detail->salary_amount !== null ? (string) $detail->salary_amount : '',
            'currency' => $detail->currency ?? '',
            'salaryPer' => $detail->salary_per ?? '',
            'contractTypeId' => $contractType?->getKey() ?? '',
            // A service contract is freelance, the one work type it allows; a
            // trial contract's work type is HR's to choose.
            'employmentType' => $contractType?->category === 'service' ? EmploymentType::Freelance->value : '',
            'place' => match ($detail->volunteer_type) {
                'onsite' => ContractPlace::Onsite->value,
                'remote' => ContractPlace::Online->value,
                default => '',
            },
            'weeklyHours' => $detail->weekly_hours ?? '',
            'startDate' => (string) ($detail->volunteer_period_start_date ?? $detail->expected_start_date)?->toDateString(),
            'endDate' => (string) $detail->volunteer_period_end_date?->toDateString(),
        ];

        return array_filter($terms, fn (mixed $value): bool => $value !== '' && $value !== null);
    }

    private static function normalize(string $field, mixed $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        return $field === 'salary' ? number_format((float) $value, 2, '.', '') : (string) $value;
    }

    private static function detail(RecruitmentApplication $application): ?RecruitmentRequestPositionDetail
    {
        $request = ($application->vacancy ?? $application->campaign?->vacancy)?->createdFromRequest;

        return $request?->latestVersion?->positionDetail;
    }
}
