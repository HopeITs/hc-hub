{{--
    The job offer letter (خطاب عرض عمل), Arabic RTL on A4, ported from hc-hr
    (scenario P5, finding 3): the terms of the version that was sent, for the
    candidate to read and sign, printed from the browser. The pay line is
    printed only for a viewer who may see the offer's pay; for anyone else it
    says the figure is withheld, so a copy never carries a figure its reader
    could not see on screen. Rendered in Arabic by RecruitmentJobOfferLetterController.
--}}
@use('Modules\Hr\Support\Recruitment\OfferTerms')
@php
    $l = fn (string $key, array $replace = []): string => (string) __('hr_recruitment.applicant_ui.offers.letter.'.$key, $replace);
    $date = fn (?\DateTimeInterface $value): string => $value?->format('d/m/Y') ?? '—';
    $terms = $version->terms_json ?? [];
    $rows = [
        $l('position') => (string) ($offer->position?->title_ar ?: $offer->position?->title_en),
        $l('contract_type') => (string) ($version->contractType?->name_ar ?: $version->contractType?->name_en),
        $l('employment_type') => OfferTerms::employmentType(isset($terms['employment_type']) ? (int) $terms['employment_type'] : null),
        $l('place') => OfferTerms::place(isset($terms['place']) ? (int) $terms['place'] : null),
        $l('start_date') => $date($version->start_date),
        $l('end_date') => $date($version->end_date),
        $l('weekly_hours') => (string) $version->weekly_hours,
        $l('probation') => $version->probation_days === null ? '—' : $l('probation_days', ['days' => $version->probation_days]),
        $l('salary') => OfferTerms::salary($version, $canSeeSalary),
    ];
@endphp

<x-layouts::print :title="$l('title').' – '.($offer->application?->applicant?->full_name ?? '')">
    <div class="mb-8 flex items-start justify-between gap-4 print:hidden">
        <p class="text-sm text-secondary-medium">{{ $l('hint') }}</p>
        <button type="button" onclick="window.print()" class="rounded-lg bg-primary px-4 py-2 text-sm font-semibold text-white" data-test="print-offer-letter">{{ $l('print') }}</button>
    </div>

    <article class="mx-auto max-w-3xl text-base leading-relaxed" dir="rtl" lang="ar" data-test="offer-letter">
        <h1 class="mb-8 text-center text-2xl font-bold">{{ $l('title') }}</h1>

        <div class="mb-6 flex justify-between gap-4">
            <span>{{ $l('to') }} <strong dir="auto">{{ $offer->application?->applicant?->full_name }}</strong></span>
            <span>{{ $l('date') }} <span class="tabular-nums" dir="ltr">{{ $date($version->sent_at) }}</span></span>
        </div>

        <p>{{ $l('opening') }}</p>

        <table class="my-6 w-full border-collapse text-sm">
            @foreach ($rows as $label => $value)
                <tr>
                    <th class="w-2/5 border border-secondary-light bg-secondary-soft/40 px-3 py-2 text-start align-top font-semibold">{{ $label }}</th>
                    <td class="border border-secondary-light px-3 py-2 align-top">{{ $value }}</td>
                </tr>
            @endforeach
            @if (filled($terms['notes'] ?? null))
                <tr>
                    <th class="w-2/5 border border-secondary-light bg-secondary-soft/40 px-3 py-2 text-start align-top font-semibold">{{ $l('other_terms') }}</th>
                    <td class="border border-secondary-light px-3 py-2 align-top whitespace-pre-line" dir="auto">{{ $terms['notes'] }}</td>
                </tr>
            @endif
        </table>

        @if ($offer->expires_at)
            <p>{{ $l('valid_until', ['date' => $date($offer->expires_at)]) }}</p>
        @endif
        <p>{{ $l('closing') }}</p>

        <div class="mt-16 grid grid-cols-2 gap-10 text-center text-sm">
            <div class="border-t border-secondary-dark pt-2">{{ $l('employer_signature') }}</div>
            <div class="border-t border-secondary-dark pt-2">{{ $l('candidate_signature') }}</div>
        </div>
    </article>
</x-layouts::print>
