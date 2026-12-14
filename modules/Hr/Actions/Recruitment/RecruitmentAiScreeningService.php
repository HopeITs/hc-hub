<?php

declare(strict_types=1);

namespace Modules\Hr\Actions\Recruitment;

use App\Support\Ai\AiGateway;
use Illuminate\Support\Str;
use Modules\Hr\Actions\Recruitment\Cv\CvRedactor;
use Modules\Hr\Actions\Recruitment\Cv\CvScreeningAgent;
use Modules\Hr\Models\RecruitmentAiScreening;
use Modules\Hr\Models\RecruitmentApplicantFile;
use Modules\Hr\Models\RecruitmentApplication;
use Modules\Hr\Support\Recruitment\RecruitmentConfig;
use Throwable;

/**
 * Asks the AI how well a CV fits the vacancy and stores its answer: a score,
 * a short summary and a suggested decision (hc-hr M4, ported 2026-12-13;
 * there through Gemini, here through the hub's AiGateway, which records the
 * call in ai_requests).
 *
 * - A suggestion only. Nothing here changes an application's status; the
 *   score feeds the match score (MatchScore::blend).
 * - Only redacted text leaves the server (CvRedactor): no name, phone, email,
 *   address, links or identity numbers.
 * - It never throws: a provider that is down, refuses the request or answers
 *   nonsense is recorded as `failed` and the CV reading goes on without it.
 * - A suggestion HR already accepted is history and is not screened again.
 */
class RecruitmentAiScreeningService
{
    /** The reason a rejection suggestion falls back to when the AI names none we know. */
    public const FALLBACK_REASON = 'qualifications_mismatch';

    /** The ai_requests feature name. */
    public const FEATURE = 'recruitment-cv-screening';

    public function __construct(
        private readonly AiGateway $gateway,
        private readonly CvRedactor $redactor,
    ) {}

    public function enabled(): bool
    {
        return (bool) RecruitmentConfig::get('recruitment.ai_screening.enabled') && filled(config('ai.default')) && filled(config('ai.models.default'));
    }

    /**
     * @param  array<string, mixed>|null  $facts  what the rule-based reading found
     * @param  array<string, mixed>|null  $comparison
     */
    public function screen(RecruitmentApplication $application, ?RecruitmentApplicantFile $file, string $text, ?array $facts = null, ?array $comparison = null): ?RecruitmentAiScreening
    {
        if (! $this->enabled()) {
            return null;
        }

        $existing = RecruitmentAiScreening::query()->where('application_id', $application->getKey())->first();
        if ($existing?->isApplied()) {
            return $existing;
        }

        try {
            $detail = $application->campaign?->vacancy?->createdFromRequest?->latestVersion?->positionDetail;
            $requirements = array_filter([
                'required_experience_years' => $detail?->required_experience_years,
                'required_qualifications' => $detail?->required_qualifications,
                'required_skills' => $detail?->required_skills,
            ], fn (mixed $value): bool => filled($value));

            $redacted = $this->redactor->redact($text, $application->applicant, (int) RecruitmentConfig::get('recruitment.ai_screening.max_chars', 12000));

            // Nothing to compare with, or nothing to read: no call, no guess.
            if ($requirements === [] || mb_strlen($redacted) < 40) {
                return $this->store($application, $file, [
                    'status' => RecruitmentAiScreening::SKIPPED,
                    'error' => $requirements === [] ? 'The vacancy has no requirements to compare with.' : 'The CV has too little text.',
                ]);
            }

            $answer = $this->gateway->answerText(
                $this->gateway->prompt(new CvScreeningAgent, $this->prompt($requirements, $redacted, $facts), self::FEATURE),
            );

            return $this->store($application, $file, $this->interpret($answer));
        } catch (Throwable $e) {
            report($e);

            return rescue(fn () => $this->store($application, $file, [
                'status' => RecruitmentAiScreening::FAILED,
                'error' => Str::limit($e->getMessage(), 180, ''),
            ]), null, false);
        }
    }

    /**
     * @param  array<string, mixed>  $requirements
     * @param  array<string, mixed>|null  $facts
     */
    private function prompt(array $requirements, string $cv, ?array $facts): string
    {
        $lines = [];
        if (isset($requirements['required_experience_years'])) {
            $lines[] = 'Years of experience required: '.$requirements['required_experience_years'];
        }
        if (isset($requirements['required_qualifications'])) {
            $lines[] = 'Qualifications required: '.$requirements['required_qualifications'];
        }
        if (isset($requirements['required_skills'])) {
            $lines[] = 'Skills required: '.$requirements['required_skills'];
        }

        $years = $facts['experience']['years'] ?? null;
        $hint = is_numeric($years) ? "\n\nA rule-based reading counted about {$years} years of experience; check it against the CV." : '';

        return "VACANCY REQUIREMENTS\n".implode("\n", $lines).$hint
            ."\n\nCV TEXT (personal details removed)\n<<<CV\n".$cv."\nCV>>>";
    }

    /** @return array<string, mixed> */
    private function interpret(string $answer): array
    {
        $start = strpos($answer, '{');
        $end = strrpos($answer, '}');
        $data = $start !== false && $end !== false && $end > $start
            ? json_decode(substr($answer, $start, $end - $start + 1), true)
            : null;

        if (! is_array($data) || ! is_numeric($data['score'] ?? null)) {
            return ['status' => RecruitmentAiScreening::FAILED, 'error' => 'The AI answer could not be read.'];
        }

        $score = max(0, min(100, (int) round((float) $data['score'])));
        $suggestion = $this->suggestion($score, $data['suggestion'] ?? null);

        $reason = null;
        if ($suggestion === RecruitmentAiScreening::SUGGEST_REJECT) {
            $reason = in_array($data['reason_code'] ?? null, CvScreeningAgent::reasonCodes(), true) ? $data['reason_code'] : self::FALLBACK_REASON;
        }

        return [
            'status' => RecruitmentAiScreening::COMPLETED,
            'score' => $score,
            'suggestion' => $suggestion,
            'reason_code' => $reason,
            'summary' => $this->clean($data['summary'] ?? null, 600),
            'strengths_json' => $this->items($data['strengths'] ?? null),
            'gaps_json' => $this->items($data['gaps'] ?? null),
            'error' => null,
        ];
    }

    /**
     * The score decides the band; the AI may only be more careful than the
     * band (say "review"), never bolder.
     */
    private function suggestion(int $score, mixed $said): string
    {
        if ($said === RecruitmentAiScreening::SUGGEST_REVIEW) {
            return RecruitmentAiScreening::SUGGEST_REVIEW;
        }

        return match (true) {
            $score >= (int) RecruitmentConfig::get('recruitment.ai_screening.thresholds.shortlist', 75) => RecruitmentAiScreening::SUGGEST_SHORTLIST,
            $score < (int) RecruitmentConfig::get('recruitment.ai_screening.thresholds.reject', 40) => RecruitmentAiScreening::SUGGEST_REJECT,
            default => RecruitmentAiScreening::SUGGEST_REVIEW,
        };
    }

    private function clean(mixed $value, int $limit): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        return Str::limit(trim(preg_replace('/\s+/u', ' ', strip_tags($value)) ?? ''), $limit, '…');
    }

    /** @return list<string> */
    private function items(mixed $value): array
    {
        return collect(is_array($value) ? $value : [])
            ->map(fn (mixed $item): ?string => $this->clean($item, 200))
            ->filter()
            ->take(4)
            ->values()
            ->all();
    }

    /** @param array<string, mixed> $result */
    private function store(RecruitmentApplication $application, ?RecruitmentApplicantFile $file, array $result): RecruitmentAiScreening
    {
        return RecruitmentAiScreening::query()->updateOrCreate(
            ['application_id' => $application->getKey()],
            $result + [
                'file_id' => $file?->getKey(),
                'score' => null,
                'suggestion' => null,
                'reason_code' => null,
                'summary' => null,
                'strengths_json' => null,
                'gaps_json' => null,
                'error' => null,
                'model' => $this->gateway->modelFor('default'),
                'prompt_version' => (string) RecruitmentConfig::get('recruitment.ai_screening.prompt_version', 'v1'),
                'screened_at' => now(),
            ],
        );
    }
}
