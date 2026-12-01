{{--
    The body of one planned activity. Editable: bound to $form (the open
    activity). Read-only ($readOnly, the MEAL review): the same rows and
    fields, every one disabled, filled from the stored item.

    The fields stay native on purpose: they sit several to a line inside a
    batch row, each with a short inline label, which the shared form fields
    (one stacked label + field per row, 46px high) cannot do.
--}}
@use('Modules\Tracking\Enums\CountUnit')

@php
    $readOnly ??= false;
    $data = $readOnly ? [
        'single_week' => $item->is_single_week,
        'unit' => $item->unit->value,
        'unit_other' => (string) $item->unit_other,
        'cities' => array_map('strval', $item->cityIds()),
        'expected_people' => $item->expected_people === null ? '' : (string) $item->expected_people,
        'note' => (string) $item->note,
        'batches' => $this->batchRows($item),
    ] : $form;
    $unit = CountUnit::tryFrom((string) $data['unit']) ?? CountUnit::Session;
    $single = (bool) $data['single_week'];
    $otherName = $data['unit_other'] !== '' ? $data['unit_other'] : null;
    $plural = $unit === CountUnit::Other ? ($otherName ?? __('annual_plans.unit_other_fallback')) : $unit->label();
    $timeline = $this->timeline($data['batches'], $single);
    $dis = $readOnly ? 'disabled' : '';
    $model = fn (string $path): string => $readOnly ? '' : 'wire:model.live="form.'.$path.'"';
    $plannedCities = $readOnly ? array_intersect_key($this->cityNames, array_flip(array_map('intval', $data['cities']))) : $this->cityNames;
    $field = 'h-9.5 max-w-full rounded-lg border bg-paper px-3 text-sm text-desk-ink disabled:bg-sunk disabled:text-desk-ink-2';
    $fieldOk = 'border-desk-line-2';
    $fieldBad = 'border-2 border-primary';
    $number = 'w-20 text-center tabular-nums';
    $group = 'flex min-w-0 flex-col gap-2';
    $label = 'text-sm font-bold text-desk-ink-2';
    $mini = 'flex items-center gap-1.5 text-xs font-semibold text-desk-ink-2';
    $chip = 'inline-flex min-h-9.5 cursor-pointer items-center gap-2 rounded-full border border-desk-line-2 bg-paper px-3 text-sm has-checked:border-primary has-checked:bg-brand-soft has-checked:font-semibold';
    $error = 'text-xs font-bold text-status-critical';
@endphp

<div class="flex flex-col gap-4 border-t border-desk-line p-4" data-item-form="{{ $item->id }}">
    {{-- Short fields share a line (how it runs + what it counts; where + people + note)
         so the card reads in about six bands, not eleven (AP-1 review). --}}
    <div class="flex flex-wrap items-start gap-x-6 gap-y-4" data-item-line>
        <div class="{{ $group }}">
            <span class="{{ $label }}">{{ __('annual_plans.wf.how_it_runs') }}</span>
            <div class="inline-flex flex-wrap gap-1 self-start rounded-lg border border-desk-line p-1">
                @if ($readOnly)
                    <x-ui.button tone="inverse" size="sm" type="button" aria-pressed="true" disabled>{{ $single ? __('annual_plans.wf.runs_single') : __('annual_plans.wf.runs_weeks') }}</x-ui.button>
                @else
                    <x-ui.button :tone="$single ? 'ghost' : 'inverse'" size="sm" type="button" wire:click="setRunsOnSingleWeek(false)" aria-pressed="{{ $single ? 'false' : 'true' }}">{{ __('annual_plans.wf.runs_weeks') }}</x-ui.button>
                    <x-ui.button :tone="$single ? 'inverse' : 'ghost'" size="sm" type="button" wire:click="setRunsOnSingleWeek(true)" aria-pressed="{{ $single ? 'true' : 'false' }}" data-test="runs-single">{{ __('annual_plans.wf.runs_single') }}</x-ui.button>
                @endif
            </div>
        </div>

        <div class="{{ $group }}">
            <span class="{{ $label }}">{{ __('annual_plans.wf.what_you_count') }}</span>
            <div class="flex flex-wrap items-center gap-2.5">
                <select class="{{ $field }} {{ $fieldOk }}" {!! $model('unit') !!} {{ $dis }} aria-label="{{ __('annual_plans.wf.what_you_count') }}" data-test="item-unit">
                    @foreach (CountUnit::cases() as $case)
                        <option value="{{ $case->value }}" @selected($case === $unit)>{{ __('enums.count_unit.'.$case->value, [], 'en') }} · {{ __('enums.count_unit.'.$case->value, [], 'ar') }}</option>
                    @endforeach
                </select>
                @if ($unit === CountUnit::Other)
                    <input class="{{ $field }} max-w-60 {{ $errors->has('unit_other') || (! $readOnly && $otherName === null) ? $fieldBad : $fieldOk }}" {!! $readOnly ? '' : 'wire:model.live.blur="form.unit_other"' !!} value="{{ $data['unit_other'] }}" placeholder="{{ __('annual_plans.wf.unit_other_placeholder') }}" {{ $dis }} aria-label="{{ __('annual_plans.wf.unit_other_label') }}">
                @endif
                <span class="text-xs text-desk-ink-3">{{ $unit->needsHours() ? __('annual_plans.wf.hours_needed') : __('annual_plans.wf.no_hours') }}</span>
            </div>
            @error('unit_other') <p class="{{ $error }}">{{ $message }}</p> @enderror
        </div>
    </div>

    <div class="{{ $group }}">
        <span class="{{ $label }}">{{ $single ? __('annual_plans.wf.which_weeks') : __('annual_plans.wf.from_to') }}</span>
        @foreach ($data['batches'] as $index => $batch)
            @php
                $endBefore = ! $single && filled($batch['end'] ?? null) && $batch['end'] < $batch['start'];
                $span = $single || blank($batch['end'] ?? null) ? 1 : intdiv((int) \Carbon\CarbonImmutable::parse($batch['start'])->diffInDays(\Carbon\CarbonImmutable::parse($batch['end'])), 7) + 1;
                $countMissing = $errors->has('batches.'.$index.'.count') || (! $readOnly && blank($batch['count'] ?? null));
                $hoursMissing = $errors->has('batches.'.$index.'.hours') || (! $readOnly && blank($batch['hours'] ?? null));
            @endphp
            <div class="flex flex-wrap items-center gap-2 rounded-lg border border-desk-line bg-tint p-2.5" wire:key="batch-{{ $item->id }}-{{ $index }}" data-batch="{{ $index }}">
                <b class="text-sm">{{ $single ? __('annual_plans.wf.week_n', ['n' => $index + 1]) : __('annual_plans.wf.batch_n', ['n' => $index + 1]) }}</b>
                <select class="{{ $field }} {{ $errors->has('batches.'.$index) || $endBefore ? $fieldBad : $fieldOk }}" {!! $model('batches.'.$index.'.start') !!} {{ $dis }} aria-label="{{ __('annual_plans.wf.start_week') }}">
                    @foreach ($this->weekOptions as $value => $optionLabel)
                        <option value="{{ $value }}" @selected($value === $batch['start'])>{{ $optionLabel }}</option>
                    @endforeach
                </select>
                @unless ($single)
                    <span class="text-sm text-desk-ink-3">{{ __('annual_plans.wf.until') }}</span>
                    <select class="{{ $field }} {{ $endBefore ? $fieldBad : $fieldOk }}" {!! $model('batches.'.$index.'.end') !!} {{ $dis }} aria-label="{{ __('annual_plans.wf.end_week') }}">
                        @foreach ($this->weekOptions as $value => $optionLabel)
                            <option value="{{ $value }}" @selected($value === $batch['end'])>{{ $optionLabel }}</option>
                        @endforeach
                    </select>
                    @if ($endBefore)
                        <span class="text-xs font-bold text-status-critical">{{ __('annual_plans.end_before_start') }}</span>
                    @else
                        <label class="{{ $mini }}">{{ __('annual_plans.wf.weeks_label') }}
                            <input class="{{ $field }} {{ $number }} {{ $fieldOk }}" type="number" min="1" step="1" value="{{ $span }}" @if (! $readOnly) wire:change="setBatchWeeks({{ $index }}, $event.target.value)" @endif {{ $dis }} aria-label="{{ __('annual_plans.wf.weeks_label') }}" data-test="batch-weeks">
                        </label>
                    @endif
                @endunless
                <span class="min-w-0 flex-1"></span>
                <label class="{{ $mini }}">{{ $plural }}
                    <input class="{{ $field }} {{ $number }} {{ $countMissing ? $fieldBad : $fieldOk }}" type="number" min="1" step="1" {!! $model('batches.'.$index.'.count') !!} value="{{ $batch['count'] }}" {{ $dis }} aria-label="{{ __('annual_plans.wf.how_many', ['unit' => $plural]) }}" data-test="batch-count">
                </label>
                @if ($unit->needsHours())
                    <label class="{{ $mini }}">{{ __('annual_plans.wf.hours_each') }}
                        <input class="{{ $field }} {{ $number }} {{ $hoursMissing ? $fieldBad : $fieldOk }}" type="number" min="0.5" step="0.5" {!! $model('batches.'.$index.'.hours') !!} value="{{ $batch['hours'] }}" {{ $dis }} aria-label="{{ __('annual_plans.wf.hours_each') }}" data-test="batch-hours">
                    </label>
                @endif
                @if (! $readOnly && count($data['batches']) > 1)
                    <x-ui.button tone="ghost" size="sm" type="button" wire:click="removeBatch({{ $index }})">{{ __('annual_plans.wf.remove') }}</x-ui.button>
                @endif
            </div>
            @error('batches.'.$index) <p class="{{ $error }}">{{ $message }}</p> @enderror
            @error('batches.'.$index.'.count') <p class="{{ $error }}">{{ $message }}</p> @enderror
            @error('batches.'.$index.'.hours') <p class="{{ $error }}">{{ $message }}</p> @enderror
        @endforeach
        <div class="flex flex-wrap items-center gap-2.5">
            @unless ($readOnly)
                <x-ui.button tone="neutral" size="sm" type="button" wire:click="addBatch" :title="$single ? null : __('annual_plans.wf.batches_may_overlap')" data-test="add-batch">+ {{ $single ? __('annual_plans.wf.add_week') : __('annual_plans.wf.add_batch') }}</x-ui.button>
            @endunless
            <b class="text-sm" data-item-totals>{{ $this->totalsLine($unit, $otherName, $data['batches']) }}</b>
        </div>
        <div class="ap-tl border-transparent bg-tint" aria-hidden="true">
            @foreach ($timeline['months'] as $month)<span class="ap-m" style="inset-inline-start: {{ $month['left'] }}%">{{ $month['label'] }}</span>@endforeach
            @foreach ($timeline['bars'] as $bar)
                @if ($bar['single'])<span class="ap-o" style="inset-inline-start: {{ $bar['left'] }}%" title="{{ $bar['title'] }}"></span>
                @else<span class="ap-b {{ $bar['alt'] ? 'is-alt' : '' }}" style="inset-inline-start: {{ $bar['left'] }}%; width: {{ $bar['width'] }}%" title="{{ $bar['title'] }}"></span>@endif
            @endforeach
        </div>
    </div>

    <div class="flex flex-wrap items-start gap-x-6 gap-y-4" data-item-line>
        <div class="{{ $group }}">
            <span class="{{ $label }}">{{ __('annual_plans.wf.where') }}</span>
            <div class="flex flex-wrap items-center gap-2.5">
                @forelse ($plannedCities as $cityId => $cityName)
                    <label class="{{ $chip }}"><input type="checkbox" class="accent-primary" value="{{ $cityId }}" @if (! $readOnly) wire:model.live="form.cities" @endif @checked(in_array((string) $cityId, $data['cities'], true)) {{ $dis }}>{{ $cityName }}</label>
                @empty
                    @if ($this->centresWithoutGovernorate === [])
                        <span class="text-sm text-desk-ink-3">{{ __('annual_plans.wf.no_centres') }}</span>
                    @endif
                @endforelse
            </div>
            @error('cities') <p class="{{ $error }}">{{ $message }}</p> @enderror
            @unless ($readOnly)
                @foreach ($this->centresWithoutGovernorate as $centre)
                    <x-ui.alert tone="warning" class="text-sm" data-centre-without-governorate>{{ __('annual_plans.wf.centre_no_governorate', ['centre' => $centre['name']]) }} <a class="underline" href="{{ $centre['url'] }}" wire:navigate>{{ __('annual_plans.wf.fix_centre') }}</a></x-ui.alert>
                @endforeach
                @if ($removedCitiesNote !== null && $openItemId === $item->id)
                    <x-ui.alert tone="warning" class="text-sm" data-removed-cities>{{ $removedCitiesNote }}</x-ui.alert>
                @endif
            @endunless
        </div>
        <label class="{{ $group }} w-40"><span class="{{ $label }}">{{ __('annual_plans.wf.expected_people') }}</span>
            <input class="{{ $field }} {{ $errors->has('expected_people') ? $fieldBad : $fieldOk }}" type="number" min="0" {!! $readOnly ? '' : 'wire:model.live.blur="form.expected_people"' !!} value="{{ $data['expected_people'] }}" placeholder="{{ $readOnly ? __('annual_plans.wf.not_set') : __('annual_plans.wf.whole_activity') }}" {{ $dis }}>
            @error('expected_people') <p class="{{ $error }}">{{ $message }}</p> @enderror</label>
        <label class="{{ $group }} min-w-60 flex-1"><span class="{{ $label }}">{{ __('annual_plans.wf.note') }}</span>
            <input class="{{ $field }} {{ $fieldOk }}" {!! $readOnly ? '' : 'wire:model.live.blur="form.note"' !!} value="{{ $data['note'] }}" placeholder="{{ $readOnly ? __('annual_plans.wf.no_note') : __('annual_plans.wf.note_placeholder') }}" {{ $dis }} dir="auto"></label>
    </div>

    @unless ($readOnly)
        {{-- Only activities of the same kind can take these settings (see
             CopyActivityPlanItemSettings), so a one-off event is never offered a
             weekly-sessions activity's batches and hours. --}}
        @php
            $copyOptions = $plan->items->where('id', '!=', $item->id)->filter(fn ($other) => ($other->activity?->activity_kind) === ($item->activity?->activity_kind));
        @endphp
        @if ($copyOptions->isNotEmpty())
            <details class="rounded-lg border border-dashed border-desk-line-2 p-3">
                <summary class="cursor-pointer text-sm font-bold">{{ __('annual_plans.wf.copy_title') }}</summary>
                <p class="mt-2 text-xs text-desk-ink-3">{{ __('annual_plans.wf.copy_help') }}</p>
                <div class="mt-2.5 flex flex-wrap gap-x-3 gap-y-2.5" data-copy-list>
                    @foreach ($copyOptions as $other)
                        <label class="{{ $chip }}" wire:key="copy-{{ $other->id }}"><input type="checkbox" class="accent-primary" value="{{ $other->id }}" wire:model="copyTargets" data-test="copy-target-{{ $other->id }}"><span dir="auto">{{ $other->activity?->statement }}</span></label>
                    @endforeach
                </div>
                <div class="mt-3"><x-ui.button tone="neutral" size="sm" type="button" wire:click="copySettings" data-test="copy-settings">{{ __('annual_plans.wf.copy_button') }}</x-ui.button></div>
            </details>
        @endif
        @error('item') <p class="{{ $error }}">{{ $message }}</p> @enderror
        {{-- Done alone: what each batch needs is already said by the unit hint and, on a miss, by the field's own error. --}}
        <div class="flex flex-wrap items-center justify-end gap-2.5 border-t border-desk-line pt-3" data-item-foot>
            <x-ui.button tone="primary" size="sm" type="button" wire:click="finishItem" data-test="item-done">{{ $plan->items->last()?->id !== $item->id ? __('annual_plans.wf.done_next') : __('annual_plans.wf.done') }}</x-ui.button>
        </div>
    @endunless
</div>
