{{-- Qualification matrix: the level keywords and what each level gives against the level a role asks for. Part of the rules page; reads its variables. --}}
<section aria-labelledby="qualification-title"
         class="{{ $card }} scroll-mt-48 sm:scroll-mt-36 p-5 transition-opacity duration-200 sm:p-6"
         :class="$wire.enabled.qualification ? '' : 'opacity-60'">
    <div class="flex flex-wrap items-start justify-between gap-4">
        <div class="max-w-3xl">
            <h2 id="qualification-title" class="scroll-mt-48 sm:scroll-mt-36 text-h4 font-semibold text-secondary-dark dark:text-ink">{{ $t('qualification_title') }}</h2>
            <p class="mt-1 text-small text-secondary-medium dark:text-ink-muted">{{ $t('qualification_hint') }}</p>
        </div>
        <p x-cloak x-show="! $wire.enabled.qualification" class="inline-flex items-center gap-1.5 rounded-control border border-neutral-300 bg-white dark:bg-surface-1 px-2.5 py-1 text-small font-medium text-secondary-dark"><span aria-hidden="true" class="size-1.5 rounded-full bg-neutral-400"></span>{{ $t('switched_off') }}</p>
    </div>

    <div class="mt-6 grid gap-8 xl:grid-cols-[minmax(0,5fr)_minmax(0,7fr)]">
        {{-- Level ladder with its words --}}
        <div class="space-y-6">
            <div>
                <label for="defaultLevel" class="block text-sm font-semibold">{{ $t('default_qualification') }}</label>
                <select id="defaultLevel" wire:model="defaultLevel"
                        aria-describedby="defaultLevel-hint @error('defaultLevel') defaultLevel-error @enderror"
                        @error('defaultLevel') aria-invalid="true" @enderror
                        class="mt-1 w-full max-w-xs rounded-control border-neutral-300 text-body shadow-e1 focus:border-primary focus:ring-2 focus:ring-neutral-200">
                    <option value="">{{ $t('no_default') }}</option>
                    @foreach ($levels as $level)
                        <option value="{{ $level }}">{{ $levelLabel($level) }}</option>
                    @endforeach
                </select>
                <p id="defaultLevel-hint" class="mt-1 text-small text-secondary-medium dark:text-ink-muted">{{ $t('default_qualification_hint') }}</p>
                @error('defaultLevel') <p id="defaultLevel-error" class="mt-1 text-body text-primary">{{ $message }}</p> @enderror
            </div>

            <div>
                <h3 class="text-body font-medium text-secondary-medium dark:text-ink-muted">{{ $t('keywords_title') }}</h3>
                <ol class="mt-2 space-y-2">
                    @foreach (array_reverse($levels) as $level)
                        @php $invalid = $errors->has('keywords.'.$level); @endphp
                        <li wire:key="keywords-{{ $level }}"
                            class="rounded-control border px-3 py-2.5 transition-colors duration-150"
                            :class="levelActive('{{ $level }}') ? 'border-neutral-400 bg-selection' : 'border-panel-border'">
                            <div class="flex items-center gap-2">
                                <span class="grid size-6 place-items-center rounded-inset bg-neutral-800 text-caption font-semibold tabular-nums text-white"
                                      title="{{ $t('level_rank', ['rank' => $ranks[$level]]) }}">{{ $ranks[$level] }}</span>
                                <span class="font-semibold text-secondary-dark dark:text-ink">{{ $levelLabel($level) }}</span>
                            </div>
                            <div class="mt-2 flex flex-wrap items-center gap-1.5">
                                <template x-for="(word, i) in chips('{{ $level }}')" :key="word + i">
                                    <span class="inline-flex items-center gap-1 rounded-control bg-neutral-100 dark:bg-surface-3 py-0.5 ps-2 pe-1 text-small font-medium text-neutral-800"
                                          :class="testResult?.keyword && norm(testResult.keyword) === norm(word) && testResult.level === '{{ $level }}' ? 'bg-neutral-800 text-white' : ''">
                                        <span x-text="word" dir="auto"></span>
                                        <button type="button" @click="removeChip('{{ $level }}', i)"
                                                class="-me-0.5 grid size-6 cursor-pointer place-items-center rounded-inset opacity-60 hover:opacity-100 focus-visible:outline-2 focus-visible:outline-primary"
                                                :aria-label="@js($t('remove_keyword', ['word' => '__W__'])).replace('__W__', word)">
                                            <flux:icon.x-mark variant="micro" class="size-3" />
                                        </button>
                                    </span>
                                </template>
                                <p x-cloak x-show="chips('{{ $level }}').length === 0" class="text-small text-secondary-medium dark:text-ink-muted">{{ $t('no_keywords') }}</p>
                                <label for="kw-{{ $level }}" class="sr-only">{{ $t('add_keyword', ['level' => $levelLabel($level)]) }}</label>
                                <input id="kw-{{ $level }}" type="text" x-model="drafts['{{ $level }}']"
                                       @keydown.enter.prevent="addChip('{{ $level }}')"
                                       @keydown.comma.prevent="addChip('{{ $level }}')"
                                       @blur="addChip('{{ $level }}')"
                                       placeholder="{{ $t('add_keyword_placeholder') }}"
                                       @if ($invalid) aria-invalid="true" aria-describedby="keywords-{{ $level }}-error" @endif
                                       class="min-w-32 flex-1 border-0 bg-transparent px-1 py-0.5 text-small placeholder:text-secondary-medium dark:placeholder:text-ink-faint focus:ring-0 focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-primary rounded-inset">
                            </div>
                            @error('keywords.'.$level) <p id="keywords-{{ $level }}-error" class="mt-1 text-small text-primary">{{ $message }}</p> @enderror
                        </li>
                    @endforeach
                </ol>
            </div>
        </div>

        {{-- Level matrix --}}
        <div class="min-w-0">
            <div class="overflow-x-auto pb-1">
                <table class="w-full min-w-[32rem] border-separate border-spacing-1 text-body" @keydown="gridKey($event, 'qual')" aria-describedby="grid-keys-hint">
                    <caption class="sr-only">{{ $t('qualification_title') }}</caption>
                    <thead>
                        <tr>
                            <td></td>
                            <th scope="colgroup" colspan="{{ count($levels) + 1 }}" class="pb-1 text-center text-caption font-semibold uppercase tracking-wide rtl:normal-case rtl:tracking-normal text-secondary-medium dark:text-ink-muted">
                                {{ $t('required_level') }}
                            </th>
                        </tr>
                        <tr>
                            <td class="sticky start-0 z-[1] w-36 bg-white dark:bg-surface-1 align-bottom text-small text-secondary-medium dark:text-ink-muted">{{ $t('applicant_level') }}</td>
                            @foreach ($levels as $level)
                                <th scope="col" class="rounded-inset px-1 py-1.5 text-center align-bottom text-small font-semibold text-neutral-800 transition-colors duration-150"
                                    :class="testMode === 'request' && testResult?.level === '{{ $level }}' ? 'bg-selection' : ''">
                                    {{ $levelLabel($level) }}
                                    <span x-cloak x-show="$wire.defaultLevel === '{{ $level }}'"
                                          class="mx-auto mt-0.5 block w-fit rounded-inset bg-neutral-800 px-1 text-caption font-medium text-white">{{ $t('default_marker') }}</span>
                                </th>
                            @endforeach
                            @foreach (['no_text', 'no_level'] as $special)
                                <th scope="col" class="rounded-inset border border-dashed border-neutral-300 px-1 py-1.5 text-center align-bottom text-small font-semibold text-secondary-dark">
                                    {{ $t($special) }}
                                    <span class="mt-1 flex flex-col items-center gap-0.5 text-caption font-medium text-secondary-medium dark:text-ink-muted">
                                        <span class="inline-flex items-center gap-1"><flux:icon.clipboard-document-list variant="micro" class="size-3" aria-hidden="true" />{{ $t('split_form') }}</span>
                                        <span class="inline-flex items-center gap-1"><flux:icon.document-text variant="micro" class="size-3" aria-hidden="true" />{{ $t('split_cv') }}</span>
                                    </span>
                                </th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach (array_reverse($levels) as $found)
                            <tr wire:key="qual-row-{{ $found }}">
                                <th scope="row" class="sticky start-0 z-[1] rounded-inset px-2 text-start font-medium text-secondary-dark dark:text-ink transition-colors duration-150"
                                    :class="testMode === 'cv' && testResult?.level === '{{ $found }}' ? 'bg-selection' : 'bg-white dark:bg-surface-1'">
                                    {{ $levelLabel($found) }}
                                </th>
                                @foreach ([...$levels, 'no_text', 'no_level'] as $col)
                                    @php
                                        $args = "'{$found}', '{$col}'";
                                        $split = in_array($col, ['no_text', 'no_level'], true);
                                    @endphp
                                    <td class="p-0">
                                        <button type="button" data-grid="qual" data-r="{{ $loop->parent->index }}" data-c="{{ $loop->index }}"
                                                :tabindex="tabStop('qual', {{ $loop->parent->index }}, {{ $loop->index }})"
                                                @class([
                                                    'flex w-full overflow-hidden rounded-inset transition-[background-color,color,box-shadow] duration-200 focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-primary',
                                                    'h-12 flex-col' => $split,
                                                    'h-10 items-center justify-center' => ! $split,
                                                ])
                                                :class="[{{ $split ? "''" : "toneFor(qualCell({$args}).form)" }}, isSelected('qual', '{{ $found }}', '{{ $col }}') ? 'ring-2 ring-neutral-900 ring-offset-1' : '']"
                                                :aria-label="qualLabel({{ $args }})"
                                                :aria-current="isSelected('qual', '{{ $found }}', '{{ $col }}') ? 'true' : null"
                                                @click="select({ kind: 'qual', option: '{{ $found }}', req: '{{ $col }}' }, 'qual', {{ $loop->parent->index }}, {{ $loop->index }})">
                                            @if ($split)
                                                @foreach (['form' => 'clipboard-document-list', 'cv' => 'document-text'] as $part => $icon)
                                                    <span class="flex flex-1 items-center justify-center" :class="toneFor(qualCell({{ $args }}).{{ $part }})">
                                                        @include('hr::pages.recruitment.indicators._outcome-icon', ['expr' => "qualCell({$args}).{$part}", 'size' => 'size-3'])
                                                    </span>
                                                @endforeach
                                            @else
                                                @include('hr::pages.recruitment.indicators._outcome-icon', ['expr' => "qualCell({$args}).form"])
                                            @endif
                                        </button>
                                    </td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <p class="mt-3 flex min-h-12 items-start gap-2 rounded-control bg-neutral-50 px-3 py-2.5 text-body text-neutral-800" aria-live="polite">
                <flux:icon.cursor-arrow-rays variant="micro" class="mt-0.5 size-4 shrink-0 text-secondary-light" />
                <span x-text="qualReading">{{ $t('select_cell') }}</span>
            </p>

            {{-- Word tester --}}
            <div class="mt-6 border-t border-neutral-100 pt-5">
                <h3 id="tester-title" class="scroll-mt-48 sm:scroll-mt-36 flex items-center gap-2 text-body font-semibold text-secondary-dark dark:text-ink"><flux:icon.beaker variant="mini" class="size-4 text-secondary-medium dark:text-ink-muted" aria-hidden="true" />{{ $t('tester_title') }}</h3>
                <p class="mt-0.5 text-small text-secondary-medium dark:text-ink-muted">{{ $t('tester_hint') }}</p>

                <div role="radiogroup" aria-label="{{ $t('tester_title') }}" class="mt-3 inline-flex rounded-control bg-neutral-100 dark:bg-surface-3 p-0.5">
                    @foreach (['request', 'cv'] as $mode)
                        <label class="cursor-pointer">
                            <input type="radio" name="testMode" value="{{ $mode }}" x-model="testMode" class="peer sr-only">
                            <span class="block rounded-[calc(var(--radius-control)-2px)] px-3 py-1 text-small font-semibold text-secondary-dark transition-colors duration-150
                                         peer-checked:bg-white dark:bg-surface-1 peer-checked:text-secondary-dark dark:text-ink peer-checked:shadow-e1
                                         peer-focus-visible:outline-2 peer-focus-visible:outline-offset-1 peer-focus-visible:outline-primary">
                                {{ $t('tester_modes.'.$mode) }}
                            </span>
                        </label>
                    @endforeach
                </div>

                <label for="testText" class="sr-only">{{ $t('tester_title') }}</label>
                <textarea id="testText" rows="3" dir="auto" x-model="testText"
                          :placeholder="testMode === 'request' ? @js($t('tester_placeholder.request')) : @js($t('tester_placeholder.cv'))"
                          class="mt-3 w-full rounded-control border-neutral-300 text-body shadow-e1 placeholder:text-secondary-medium dark:placeholder:text-ink-faint focus:border-primary focus:ring-2 focus:ring-neutral-200"></textarea>

                <div x-cloak x-show="testText.trim() !== ''" x-collapse class="mt-3 space-y-2">
                    <p dir="auto" class="rounded-control border border-neutral-100 bg-neutral-50 px-3 py-2 text-body leading-relaxed text-neutral-800 whitespace-pre-wrap"><template x-for="(part, i) in testSegments" :key="i"><span :class="part.chosen ? 'rounded-inset bg-neutral-800 px-0.5 text-white' : (part.hit ? 'rounded-inset bg-selection px-0.5 underline decoration-neutral-400 underline-offset-2' : '')" x-text="part.text"></span></template></p>
                    <ul class="space-y-1.5 text-body" aria-live="polite">
                        <template x-for="line in testLines" :key="line.who">
                            <li class="flex flex-wrap items-center gap-2">
                                <span class="text-secondary-medium dark:text-ink-muted" x-text="line.who"></span>
                                <template x-if="line.level">
                                    <span class="inline-flex flex-wrap items-center gap-2">
                                        <span class="rounded-control bg-neutral-800 px-2 py-0.5 text-small font-semibold text-white" x-text="ui.levels[line.level].label"></span>
                                        <span class="text-small text-secondary-medium dark:text-ink-muted" x-text="ui.text.matchedWord.replace(':word', line.keyword)"></span>
                                    </span>
                                </template>
                                <template x-if="! line.level">
                                    <span class="text-secondary-dark" x-text="line.note"></span>
                                </template>
                            </li>
                        </template>
                    </ul>
                    <p class="text-small text-secondary-medium dark:text-ink-muted" x-text="testMode === 'request' ? @js($t('tester_rule.request')) : @js($t('tester_rule.cv'))"></p>
                </div>
            </div>
        </div>
    </div>
</section>
