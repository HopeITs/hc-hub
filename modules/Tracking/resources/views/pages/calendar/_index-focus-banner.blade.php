{{--
    Above the grid on calendar/index: the "showing one type" banner when the
    calendar is focused on a type, otherwise the colour legend. Included by
    ⚡index.blade.php, whose top PHP block defines $focusedType,
    $typeDotClasses, $typeLabels and $layerToneClasses. The legend ends with
    one switch per layer other modules add (birthdays, leave, holidays…),
    in the layer's own tone, dimmed while it is off.
--}}
        @if ($focusedType !== null)
            <div class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-secondary-soft bg-secondary-soft/30 px-4 py-3 dark:border-line dark:bg-white/[0.04]" data-test="calendar-focused-banner">
                <div class="flex items-center gap-3">
                    <span class="flex size-9 shrink-0 items-center justify-center rounded-full bg-white ring-1 ring-secondary-soft dark:bg-surface-1 dark:ring-line">
                        <span class="size-2.5 rounded-full {{ $typeDotClasses[$focusedType] }}"></span>
                    </span>
                    <div>
                        <p class="text-sm font-bold text-secondary-dark dark:text-ink">{{ __('calendar.showing_type', ['type' => $typeLabels[$focusedType]]) }}</p>
                        <p class="text-xs text-secondary-medium dark:text-ink-muted">{{ trans_choice('calendar.items_count', $this->focusedItems->count(), ['count' => $this->focusedItems->count()]) }}</p>
                    </div>
                </div>
                <x-button variant="quiet" size="sm" wire:click="resetFilters" data-test="calendar-clear-focus">{{ __('calendar.clear_filter') }}</x-button>
            </div>
        @else
            <div class="flex flex-wrap items-center gap-4 text-xs text-secondary-medium dark:text-ink-muted">
                <span class="flex items-center gap-1.5"><span class="size-2 shrink-0 rounded-full {{ $typeDotClasses['task'] }}"></span>{{ __('tasks.task') }}</span>
                <span class="flex items-center gap-1.5"><span class="size-2 shrink-0 rounded-full {{ $typeDotClasses['report'] }}"></span>{{ __('calendar.report_deadline') }}</span>
                @if ($this->canSeeType('monthly_report'))
                    <span class="flex items-center gap-1.5"><span class="size-2 shrink-0 rounded-full {{ $typeDotClasses['monthly_report'] }}"></span>{{ __('calendar.monthly_report_due') }}</span>
                @endif
                @if ($this->canSeeType('proposal'))
                    <span class="flex items-center gap-1.5"><span class="size-2 shrink-0 rounded-full {{ $typeDotClasses['proposal'] }}"></span>{{ __('calendar.proposal_deadline') }}</span>
                @endif
                @if ($this->canSeeType('transfer'))
                    <span class="flex items-center gap-1.5"><span class="size-2 shrink-0 rounded-full {{ $typeDotClasses['transfer'] }}"></span>{{ __('calendar.transfer') }}</span>
                @endif
                @if ($this->canSeeType('donor'))
                    <span class="flex items-center gap-1.5"><span class="size-2 shrink-0 rounded-full {{ $typeDotClasses['donor'] }}"></span>{{ __('calendar.donor_follow_up') }}</span>
                @endif
                <span class="flex items-center gap-1.5"><span class="size-2 shrink-0 rounded-full {{ $typeDotClasses['project'] }}"></span>{{ __('calendar.project_timeline') }}</span>
                @if ($this->calendarLayers !== [])
                    <span class="hidden h-4 w-px bg-secondary-soft sm:block dark:bg-line" aria-hidden="true"></span>
                    <div class="flex flex-wrap items-center gap-1.5" role="group" aria-label="{{ __('calendar.layers_heading') }}" data-test="calendar-layer-chips">
                        @foreach ($this->calendarLayers as $layer)
                            <button
                                type="button"
                                wire:click="toggleLayer('{{ $layer['key'] }}')"
                                aria-pressed="{{ $layer['shown'] ? 'true' : 'false' }}"
                                @class([
                                    'inline-flex cursor-pointer items-center gap-1 rounded-full px-2 py-0.5 text-xs font-medium focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus-ring',
                                    $layerToneClasses[$layer['tone']] ?? $layerToneClasses['neutral'] => $layer['shown'],
                                    'border border-dashed border-secondary-light bg-transparent text-secondary-medium opacity-70 hover:opacity-100 dark:border-line dark:text-ink-faint' => ! $layer['shown'],
                                ])
                                data-tone="{{ $layer['tone'] }}"
                                data-test="calendar-layer-chip-{{ $layer['key'] }}"
                            >
                                <flux:icon :name="$layer['shown'] ? $layer['icon'] : 'eye-slash'" variant="micro" class="size-3 shrink-0" aria-hidden="true" />
                                <span @class(['line-through' => ! $layer['shown']])>{{ $layer['label'] }}</span>
                            </button>
                        @endforeach
                    </div>
                @endif
            </div>
        @endif
