{{--
    The three headline figures of the funding agreements page: every
    agreement sorted into one of three states, each figure a filter.

    The three are disjoint and cover every agreement that passes the other
    filters, so they always add up to the figure beside the page title.
    Included by ⚡index.blade.php.
--}}
@use('Modules\Tracking\Support\AgreementHealth')
@php
    $counts = $this->healthCounts;
    // Phase 6 (UI_SWITCH_TRACKING): each figure on hc-hr's card frame, its state as hc-hr's <x-status> (shape and words).
    $hcLook = (bool) config('ui-switch.tracking');
    $hcTone = [AgreementHealth::ATTENTION => 'attn', AgreementHealth::MOVING => 'work', AgreementHealth::NOT_STARTED => 'wait'];
    $matching = array_sum($counts);

    $headlines = [
        [
            'key' => AgreementHealth::ATTENTION,
            'label' => __('funding_agreements.health_attention'),
            'note' => __('funding_agreements.late_failed_or_an_overdue_report'),
            'tone' => 'text-status-critical-text',
            'dot' => 'bg-primary dark:bg-status-critical',
        ],
        [
            'key' => AgreementHealth::MOVING,
            'label' => __('funding_agreements.health_moving'),
            'note' => __('funding_agreements.money_scheduled_nothing_late'),
            'tone' => 'text-funding',
            'dot' => 'bg-funding',
        ],
        [
            'key' => AgreementHealth::NOT_STARTED,
            'label' => __('funding_agreements.health_not_started'),
            'note' => __('funding_agreements.no_tranche_scheduled_yet'),
            'tone' => 'text-secondary-dark dark:text-ink',
            'dot' => 'border border-dashed border-secondary-medium dark:border-ink-faint',
        ],
    ];
@endphp

<section aria-labelledby="agreement-headline-heading" class="mb-8" data-agreement-headline>
    <h2 id="agreement-headline-heading" class="sr-only">{{ __('funding_agreements.where_every_agreement_stands') }}</h2>

    <ul class="grid grid-cols-1 gap-3 sm:grid-cols-3">
        @foreach ($headlines as $headline)
            @php
                $count = $counts[$headline['key']] ?? 0;
                $isActive = $this->health === $headline['key'];
                $isEmpty = $count === 0;
            @endphp
            <li>
                @php
                    // Nothing in this state: the figure still reads 0, but pressing it
                    // would only cost an empty page. It stays a tab stop all the same.
                    $isUnavailable = $isEmpty && ! $isActive;
                @endphp
                <button
                    type="button"
                    @unless ($isUnavailable)
                        wire:click="toggleHealth('{{ $headline['key'] }}')"
                    @else
                        aria-disabled="true"
                        title="{{ __('finance_tables.nothing_matches_this_here') }}"
                    @endunless
                    aria-pressed="{{ $isActive ? 'true' : 'false' }}"
                    @class([
                        'group flex w-full min-h-[4.5rem] flex-col justify-center rounded-xl border p-4 text-start transition-colors duration-150 touch-manipulation focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-secondary-medium dark:border-line',
                        'border-secondary-soft hover:bg-board-head dark:hover:bg-white/5' => ! $hcLook && ! $isActive && ! $isUnavailable,
                        'border-secondary-dark bg-board-head dark:border-ink dark:bg-white/5' => ! $hcLook && $isActive,
                        'border-secondary-soft cursor-default opacity-60' => ! $hcLook && $isUnavailable,
                        'rounded-surface! bg-card shadow-e1' => $hcLook,
                        'border-line-soft hover:bg-hover' => $hcLook && ! $isActive && ! $isUnavailable,
                        'border-ink' => $hcLook && $isActive,
                        'border-line-soft cursor-default opacity-60' => $hcLook && $isUnavailable,
                    ])
                    data-headline="{{ $headline['key'] }}"
                >
                    @if ($hcLook)
                        <span><x-status :tone="$hcTone[$headline['key']]" :label="$headline['label']" /></span>
                    @else
                        <span class="flex items-center gap-1.5 text-xs font-semibold text-secondary-medium dark:text-ink-muted">
                            <span class="size-2 shrink-0 rounded-full {{ $headline['dot'] }}" aria-hidden="true"></span>
                            {{ $headline['label'] }}
                        </span>
                    @endif
                    <span class="mt-1.5 flex items-baseline gap-2">
                        <span @class(['text-3xl leading-none font-extrabold tracking-tight tabular-nums', $headline['tone']])>{{ $count }}</span>
                        <span class="text-xs tabular-nums text-secondary-medium dark:text-ink-muted">{{ trans_choice('funding_agreements.of_count_agreements', $matching, ['count' => $matching]) }}</span>
                    </span>
                    <span @class(['mt-1 block text-xs text-secondary-medium dark:text-ink-muted group-aria-pressed:underline', 'group-hover:underline' => ! $isUnavailable])>{{ $headline['note'] }}</span>
                </button>
            </li>
        @endforeach
    </ul>
</section>
