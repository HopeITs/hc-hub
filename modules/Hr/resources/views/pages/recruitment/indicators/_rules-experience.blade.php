{{-- Experience matrix: the answer ranges against the years a role asks for, plus the CV reading. Part of the rules page; reads its variables. --}}
<section aria-labelledby="experience-title"
         class="{{ $card }} scroll-mt-48 sm:scroll-mt-36 p-5 transition-opacity duration-200 sm:p-6"
         :class="$wire.enabled.experience ? '' : 'opacity-60'">
    <div class="flex flex-wrap items-start justify-between gap-4">
        <div class="max-w-3xl">
            <h2 id="experience-title" class="scroll-mt-48 sm:scroll-mt-36 text-h4 font-semibold text-secondary-dark dark:text-ink">{{ $t('experience_title') }}</h2>
            <p class="mt-1 text-small text-secondary-medium dark:text-ink-muted">{{ $t('experience_hint') }}</p>
        </div>
        <p x-cloak x-show="! $wire.enabled.experience" class="inline-flex items-center gap-1.5 rounded-control border border-neutral-300 bg-white dark:bg-surface-1 px-2.5 py-1 text-small font-medium text-secondary-dark"><span aria-hidden="true" class="size-1.5 rounded-full bg-neutral-400"></span>{{ $t('switched_off') }}</p>
    </div>

    <div class="mt-5 flex flex-wrap items-start gap-x-4 gap-y-1">
        <div>
            <label for="defaultYears" class="block text-sm font-semibold">{{ $t('default_experience') }}</label>
            <input id="defaultYears" type="number" dir="ltr" inputmode="numeric" min="0" max="50" wire:model="defaultYears"
                   aria-describedby="defaultYears-hint @error('defaultYears') defaultYears-error @enderror"
                   @error('defaultYears') aria-invalid="true" @enderror
                   class="mt-1 w-28 rounded-control border-neutral-300 text-body tabular-nums shadow-e1 focus:border-primary focus:ring-2 focus:ring-neutral-200">
        </div>
        <div class="max-w-xl pt-1 sm:pt-7">
            <p id="defaultYears-hint" class="text-small text-secondary-medium dark:text-ink-muted">{{ $t('default_experience_hint') }}</p>
            @error('defaultYears') <p id="defaultYears-error" class="mt-1 text-body text-primary">{{ $message }}</p> @enderror
        </div>
    </div>

    <div class="mt-6">
        {{-- Matrix: each answer's range is edited in its own row header --}}
        <div class="min-w-0">
            <div class="overflow-x-auto pb-1">
                <table class="w-full min-w-[26rem] border-separate border-spacing-0.5 text-body sm:min-w-[38rem] sm:border-spacing-1" @mouseleave="hoverCol = null" @keydown="gridKey($event, 'exp')" aria-describedby="grid-keys-hint">
                    <caption class="sr-only">{{ $t('experience_title') }}: {{ $t('years_axis') }}</caption>
                    <thead>
                        <tr>
                            <td></td>
                            <th scope="colgroup" colspan="{{ count($years) }}" class="pb-1 text-start text-caption font-semibold uppercase tracking-wide rtl:normal-case rtl:tracking-normal text-secondary-medium dark:text-ink-muted">
                                <span class="sticky start-28 inline-block max-w-48 sm:start-52 sm:max-w-none">{{ $t('years_axis') }}</span>
                            </th>
                        </tr>
                        <tr>
                            <td class="sticky start-0 z-[1] w-20 bg-white dark:bg-surface-1 sm:w-48 align-bottom pb-1 text-small text-secondary-medium dark:text-ink-muted">{{ $t('answer') }}</td>
                            @foreach ($years as $year)
                                <th scope="col" class="relative h-12 min-w-9 rounded-inset text-center align-top text-body font-semibold tabular-nums text-neutral-800 transition-colors duration-150"
                                    :class="colActive({{ $year }}) ? 'bg-selection' : ''">
                                    <span class="block pt-1">{{ $year }}</span>
                                    <span x-cloak x-show="defaultYearsInt === {{ $year }}"
                                          class="mx-auto mt-0.5 block w-fit rounded-inset bg-neutral-800 px-1 text-caption font-medium text-white">{{ $t('default_marker') }}</span>
                                </th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        <tr>
                            <th scope="rowgroup" colspan="{{ count($years) + 1 }}" class="pt-1 text-start text-small font-semibold text-secondary-medium dark:text-ink-muted">
                                <span class="inline-flex items-center gap-1.5"><flux:icon.clipboard-document-list variant="micro" class="size-4" />{{ $t('from_form') }}</span>
                            </th>
                        </tr>
                        @foreach ($ranges as $option => $range)
                            <tr wire:key="exp-row-{{ $option }}">
                                @php $invalid = $errors->has('ranges.'.$option); @endphp
                                <th scope="row" class="sticky start-0 z-[1] rounded-inset px-2 py-1.5 text-start align-middle font-medium text-secondary-dark dark:text-ink transition-colors duration-150"
                                    :class="selected?.kind === 'exp' && selected.option === '{{ $option }}' ? 'bg-selection' : 'bg-white dark:bg-surface-1'">
                                    <span class="block leading-tight">{{ $rangeLabel($option) }}</span>
                                    <span class="mt-1 flex items-center gap-1 font-normal sm:gap-1.5">
                                        <label class="sr-only" for="min-{{ $option }}">{{ $rangeLabel($option) }}: {{ $t('min_years') }}</label>
                                        <input id="min-{{ $option }}" type="number" dir="ltr" inputmode="numeric" min="0" max="50"
                                               wire:model="ranges.{{ $option }}.min"
                                               @focus="select({ kind: 'exp', option: '{{ $option }}', req: selected?.req ?? 3 })"
                                               @if ($invalid) aria-invalid="true" aria-describedby="range-{{ $option }}-error" @endif
                                               class="w-10 rounded-control border-neutral-300 bg-white dark:bg-surface-1 px-1 py-0.5 text-body tabular-nums sm:w-16 sm:px-2 shadow-e1 focus:border-primary focus:ring-2 focus:ring-neutral-200">
                                        <span aria-hidden="true" class="text-secondary-light">–</span>
                                        <label class="sr-only" for="max-{{ $option }}">{{ $rangeLabel($option) }}: {{ $t('max_years') }} ({{ $t('open_ended') }})</label>
                                        <input id="max-{{ $option }}" type="number" dir="ltr" inputmode="numeric" min="0" max="50"
                                               wire:model="ranges.{{ $option }}.max" placeholder="{{ $t('no_limit') }}"
                                               @focus="select({ kind: 'exp', option: '{{ $option }}', req: selected?.req ?? 3 })"
                                               @if ($invalid) aria-invalid="true" aria-describedby="range-{{ $option }}-error" @endif
                                               class="w-10 rounded-control border-neutral-300 bg-white dark:bg-surface-1 px-1 py-0.5 text-body tabular-nums sm:w-20 sm:px-2 shadow-e1 placeholder:text-small placeholder:text-secondary-medium dark:placeholder:text-ink-faint focus:border-primary focus:ring-2 focus:ring-neutral-200">
                                    </span>
                                    @error('ranges.'.$option) <span id="range-{{ $option }}-error" class="mt-1 block text-small font-normal text-primary">{{ $message }}</span> @enderror
                                </th>
                                @foreach ($years as $year)
                                    <td class="p-0">
                                        <button type="button" data-grid="exp" data-r="{{ $loop->parent->index }}" data-c="{{ $year }}"
                                                :tabindex="tabStop('exp', {{ $loop->parent->index }}, {{ $year }})"
                                                class="flex h-10 w-full min-w-8 items-center sm:min-w-9 justify-center rounded-inset transition-[background-color,color,box-shadow] duration-200
                                                       focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-primary"
                                                :class="[toneFor(expOutcome('{{ $option }}', {{ $year }})), isSelected('exp', '{{ $option }}', {{ $year }}) ? 'ring-2 ring-neutral-900 ring-offset-1' : '']"
                                                :aria-label="cellLabel(@js($rangeLabel($option)), {{ $year }}, expOutcome('{{ $option }}', {{ $year }}))"
                                                :aria-current="isSelected('exp', '{{ $option }}', {{ $year }}) ? 'true' : null"
                                                @mouseenter="hoverCol = {{ $year }}"
                                                @focus="hoverCol = {{ $year }}"
                                                @click="select({ kind: 'exp', option: '{{ $option }}', req: {{ $year }} }, 'exp', {{ $loop->parent->index }}, {{ $year }})">
                                            @include('hr::pages.recruitment.indicators._outcome-icon', ['expr' => "expOutcome('{$option}', {$year})"])
                                        </button>
                                    </td>
                                @endforeach
                            </tr>
                        @endforeach

                        <tr>
                            <th scope="rowgroup" colspan="{{ count($years) + 1 }}" class="pt-3 text-start text-small font-semibold text-secondary-medium dark:text-ink-muted">
                                <span class="inline-flex items-center gap-1.5"><flux:icon.document-text variant="micro" class="size-4" />{{ $t('from_cv') }}</span>
                            </th>
                        </tr>
                        <tr>
                            <th scope="row" class="sticky start-0 z-[1] rounded-inset px-2 py-1.5 text-start align-middle font-medium text-secondary-dark dark:text-ink"
                                :class="selected?.kind === 'cv' ? 'bg-selection' : 'bg-white dark:bg-surface-1'">
                                <label for="cvYears" class="sr-only">{{ $t('cv_years_label') }}</label>
                                <span class="flex items-center gap-1">
                                    <button type="button" @click="cvYears = Math.max(0, cvYears - 1)"
                                            class="grid size-6 cursor-pointer place-items-center rounded-control text-secondary-dark sm:size-7 hover:bg-neutral-100 dark:bg-surface-3 focus-visible:outline-2 focus-visible:outline-primary"
                                            aria-label="{{ $t('fewer_years') }}">
                                        <flux:icon.minus variant="micro" class="size-4" />
                                    </button>
                                    <input id="cvYears" type="number" dir="ltr" min="0" max="50" x-model.number="cvYears"
                                           class="w-10 rounded-control border-neutral-300 px-1 py-1 text-center text-body tabular-nums sm:w-12 focus:border-primary focus:ring-2 focus:ring-neutral-200">
                                    <button type="button" @click="cvYears = Math.min(50, cvYears + 1)"
                                            class="grid size-6 cursor-pointer place-items-center rounded-control text-secondary-dark sm:size-7 hover:bg-neutral-100 dark:bg-surface-3 focus-visible:outline-2 focus-visible:outline-primary"
                                            aria-label="{{ $t('more_years') }}">
                                        <flux:icon.plus variant="micro" class="size-4" />
                                    </button>
                                </span>
                                <span class="mt-0.5 block text-small font-normal text-secondary-medium dark:text-ink-muted">{{ $t('cv_years_label') }}</span>
                            </th>
                            @foreach ($years as $year)
                                <td class="p-0">
                                    <button type="button" data-grid="exp" data-r="{{ count($ranges) }}" data-c="{{ $year }}"
                                            :tabindex="tabStop('exp', {{ count($ranges) }}, {{ $year }})"
                                            class="flex h-10 w-full min-w-8 items-center sm:min-w-9 justify-center rounded-inset transition-[background-color,color,box-shadow] duration-200
                                                   focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-primary"
                                            :class="[toneFor(cvOutcome({{ $year }})), isSelected('cv', null, {{ $year }}) ? 'ring-2 ring-neutral-900 ring-offset-1' : '']"
                                            :aria-label="cellLabel(ui.text.yearsShort.replace(':count', cvYears), {{ $year }}, cvOutcome({{ $year }}))"
                                            :aria-current="isSelected('cv', null, {{ $year }}) ? 'true' : null"
                                            @mouseenter="hoverCol = {{ $year }}"
                                            @focus="hoverCol = {{ $year }}"
                                            @click="select({ kind: 'cv', option: null, req: {{ $year }} }, 'exp', {{ count($ranges) }}, {{ $year }})">
                                        @include('hr::pages.recruitment.indicators._outcome-icon', ['expr' => "cvOutcome({$year})"])
                                    </button>
                                </td>
                            @endforeach
                        </tr>
                    </tbody>
                </table>
            </div>

            <p class="mt-3 flex min-h-12 items-start gap-2 rounded-control bg-neutral-50 px-3 py-2.5 text-body text-neutral-800" aria-live="polite">
                <flux:icon.cursor-arrow-rays variant="micro" class="mt-0.5 size-4 shrink-0 text-secondary-light" />
                <span x-text="expReading">{{ $t('select_cell') }}</span>
            </p>
        </div>
    </div>
</section>
