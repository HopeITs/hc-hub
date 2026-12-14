{{-- The AI screening of the CV (hc-hr M4). Its score feeds the match score (60%); the suggestion itself decides nothing. Expects $screening. --}}
@php
    $muted = 'text-secondary-medium dark:text-ink-muted';
    $score = $screening->score === null ? null : max(0, min(100, (int) $screening->score));
    $shapes = [
        'shortlist' => 'bg-secondary-dark text-white',
        'review' => 'border border-panel-border',
        'reject' => 'border border-dashed border-panel-border '.$muted,
    ];
@endphp
@if ($screening->isCompleted() || $screening->status === \Modules\Hr\Models\RecruitmentAiScreening::FAILED)
    <details class="mt-3 rounded-lg border border-panel-border p-3 text-sm" open data-test="ai-screening">
        <summary class="cursor-pointer font-semibold">
            {{ __('hr_recruitment.applicant_ui.ai_screening.title') }}
            @if ($screening->screened_at)
                <span class="font-normal {{ $muted }}">· <span class="tabular-nums">{{ $screening->screened_at->format('Y-m-d H:i') }}</span></span>
            @endif
        </summary>
        <p class="mt-2 text-xs {{ $muted }}">{{ __('hr_recruitment.applicant_ui.ai_screening.disclaimer') }}</p>

        @if (! $screening->isCompleted())
            <p class="mt-2">{{ __('hr_recruitment.applicant_ui.ai_screening.failed') }}</p>
        @else
            <div class="mt-3 flex flex-wrap items-center gap-x-4 gap-y-2">
                @if ($score !== null)
                    <div>
                        <p class="text-xs {{ $muted }}">{{ __('hr_recruitment.applicant_ui.ai_screening.score_label') }}</p>
                        <p class="text-lg font-bold tabular-nums">{{ __('hr_recruitment.applicant_ui.ai_screening.score', ['score' => $score]) }}</p>
                    </div>
                @endif
                @if (isset($shapes[$screening->suggestion]))
                    <span class="inline-flex rounded-md px-2 py-0.5 text-xs font-semibold {{ $shapes[$screening->suggestion] }}">
                        {{ __('hr_recruitment.applicant_ui.ai_screening.suggestion_label', ['suggestion' => __('hr_recruitment.applicant_ui.ai_screening.suggestions.'.$screening->suggestion)]) }}
                    </span>
                @endif
            </div>

            @if (filled($screening->summary))
                <p class="mt-3" dir="auto">{{ $screening->summary }}</p>
            @endif

            @if ($screening->suggestion === \Modules\Hr\Models\RecruitmentAiScreening::SUGGEST_REJECT && filled($screening->reason_code))
                <p class="mt-3 {{ $muted }}">
                    <span class="font-medium">{{ __('hr_recruitment.applicant_ui.ai_screening.suggested_reason') }}:</span>
                    {{ __('hr_recruitment.applicant_ui.decisions.rejection_reasons.'.$screening->reason_code) }}
                </p>
            @endif

            <div class="mt-3 grid gap-3 sm:grid-cols-2">
                @foreach (['strengths' => $screening->strengths_json, 'gaps' => $screening->gaps_json] as $key => $items)
                    @if (! empty($items))
                        <div>
                            <p class="font-medium">{{ __('hr_recruitment.applicant_ui.ai_screening.'.$key) }}</p>
                            <ul class="mt-1 list-disc space-y-1 ps-5 {{ $muted }}">
                                @foreach ($items as $item)
                                    @if (is_scalar($item))
                                        <li dir="auto">{{ $item }}</li>
                                    @endif
                                @endforeach
                            </ul>
                        </div>
                    @endif
                @endforeach
            </div>
        @endif
    </details>
@endif
