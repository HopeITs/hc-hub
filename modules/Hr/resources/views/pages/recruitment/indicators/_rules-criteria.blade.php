{{-- Criteria: one row each. Switch, what it reads, and every result it can give, in that reading order. Part of the rules page; reads its variables. --}}
<section aria-labelledby="criteria-title" class="{{ $card }} scroll-mt-48 sm:scroll-mt-36">
    <div class="flex flex-wrap items-center justify-between gap-x-6 gap-y-2 border-b border-neutral-100 px-5 py-4 sm:px-6">
        <h2 id="criteria-title" class="text-h4 font-semibold text-secondary-dark dark:text-ink scroll-mt-48 sm:scroll-mt-36">{{ $t('criteria_title') }}</h2>
        <p class="inline-flex items-center gap-2 rounded-control bg-selection px-2.5 py-1 text-small font-semibold text-secondary-dark" aria-live="polite">
            <flux:icon.calculator variant="micro" class="size-4 text-secondary-medium dark:text-ink-muted" aria-hidden="true" />
            <span x-text="ui.counted[countedCount]">{{ trans_choice('hr_recruitment.indicator_rules.counted', $countedNow, ['count' => $countedNow]) }}</span>
        </p>
    </div>

    <ul class="divide-y divide-neutral-100">
        @foreach ($indicatorKeys as $key)
            <li wire:key="criterion-{{ $key }}"
                class="grid gap-x-6 gap-y-3 px-5 py-4 transition-colors duration-150 sm:px-6 lg:grid-cols-[minmax(0,5fr)_minmax(0,6fr)]"
                :class="$wire.enabled['{{ $key }}'] ? '' : 'bg-neutral-50 dark:bg-surface-2'">
                <div class="flex min-w-0 items-start gap-4">
                    <label class="relative inline-flex min-h-11 shrink-0 cursor-pointer items-center">
                        <input type="checkbox" role="switch" id="criterion-{{ $key }}"
                               wire:model="enabled.{{ $key }}"
                               aria-describedby="criterion-{{ $key }}-reads"
                               class="peer sr-only">
                        <span aria-hidden="true"
                              class="h-6 w-11 rounded-round bg-neutral-300 transition-colors duration-200 ease-[var(--ease-fluid)]
                                     peer-checked:bg-neutral-900
                                     peer-focus-visible:outline-2 peer-focus-visible:outline-offset-2 peer-focus-visible:outline-primary"></span>
                        <span aria-hidden="true"
                              class="absolute start-0.5 top-1/2 -translate-y-1/2 size-5 rounded-round bg-white dark:bg-surface-1 shadow-e1 transition-transform duration-200 ease-[var(--ease-fluid)]
                                     ltr:peer-checked:translate-x-5 rtl:peer-checked:-translate-x-5"></span>
                    </label>
                    <div class="min-w-0">
                        <div class="flex flex-wrap items-center gap-2">
                            <label for="criterion-{{ $key }}" class="cursor-pointer font-semibold text-secondary-dark dark:text-ink"
                                   :class="$wire.enabled['{{ $key }}'] ? '' : 'text-secondary-medium dark:text-ink-muted'">
                                {{ $criterionName($key) }}
                            </label>
                            @if ($key === 'previous_applicant')
                                <span class="inline-flex items-center gap-1 rounded-control bg-neutral-100 dark:bg-surface-3 px-1.5 py-0.5 text-caption font-semibold text-secondary-dark">
                                    <flux:icon.information-circle variant="micro" class="size-3.5" aria-hidden="true" />{{ $t('not_scored') }}
                                </span>
                            @endif
                            <span x-cloak x-show="! $wire.enabled['{{ $key }}']" class="rounded-control border border-neutral-300 px-1.5 py-0.5 text-caption font-semibold text-secondary-medium dark:text-ink-muted">{{ $t('off') }}</span>
                        </div>
                        <p id="criterion-{{ $key }}-reads" class="mt-0.5 max-w-prose text-small text-secondary-medium dark:text-ink-muted">{{ $t('criterion_reads.'.$key) }}</p>
                        {{-- Sources as labelled chips: solid = counts, outline = shown as a separate reading, soft = for information. --}}
                        <ul class="mt-2 flex flex-wrap gap-1.5" :class="$wire.enabled['{{ $key }}'] ? '' : 'opacity-50'">
                            @foreach ($sources[$key] as $source => $kind)
                                <li @class([
                                    'inline-flex items-center gap-1 rounded-control px-1.5 py-0.5 text-caption font-semibold',
                                    'bg-neutral-900 text-white' => $kind === 'indicator',
                                    'border border-neutral-900 bg-white dark:bg-surface-1 text-secondary-dark dark:text-ink' => $kind === 'reading',
                                    'bg-neutral-100 dark:bg-surface-3 text-secondary-dark' => $kind === 'info',
                                ]) title="{{ $t('source_kinds.'.$kind) }}">
                                    <flux:icon :name="$sourceIcons[$source]" variant="micro" class="size-3" aria-hidden="true" />{{ $t('sources.'.$source) }}<span class="sr-only">: {{ $t('source_kinds.'.$kind) }}</span>
                                </li>
                            @endforeach
                        </ul>
                    </div>
                </div>
                <div class="min-w-0 lg:pt-0.5" :class="$wire.enabled['{{ $key }}'] ? '' : 'opacity-50'">
                    <p class="mb-1.5 text-caption font-semibold uppercase tracking-wider rtl:normal-case rtl:tracking-normal text-secondary-medium dark:text-ink-muted lg:sr-only">{{ $t('possible_outcomes') }}</p>
                    @include('hr::pages.recruitment.indicators._criterion-cases', ['key' => $key, 'name' => $criterionName($key), 'cases' => $cases[$key] ?? [], 'class' => '', 'tones' => $tones])
                </div>
            </li>
        @endforeach
    </ul>

    <div class="flex flex-wrap items-center gap-x-5 gap-y-2 border-t border-neutral-100 bg-neutral-50 dark:border-line dark:bg-surface-2 px-5 py-3 text-small text-secondary-medium dark:text-ink-muted sm:px-6 rounded-b-surface" aria-hidden="true">
        <span class="inline-flex items-center gap-1.5"><span class="h-3 w-5 rounded-inset bg-neutral-900"></span>{{ $t('source_kinds.indicator') }}</span>
        <span class="inline-flex items-center gap-1.5"><span class="h-3 w-5 rounded-inset border border-neutral-900"></span>{{ $t('source_kinds.reading') }}</span>
        <span class="inline-flex items-center gap-1.5"><span class="h-3 w-5 rounded-inset bg-neutral-200"></span>{{ $t('source_kinds.info') }}</span>
    </div>
    @error('disabled') <p class="px-6 pb-4 text-body text-primary" role="alert">{{ $message }}</p> @enderror
</section>
