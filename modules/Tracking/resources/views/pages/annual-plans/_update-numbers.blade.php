{{-- Part 1, step 2: what was done per batch this month next to the plan for the whole batch, and the supporting files. --}}
@php
    $rows = $this->rows;
    $monthName = $this->monthStart->translatedFormat('F');
    $files = $record?->files ?? collect();
    $doneLabel = __('annual_plans.up.col_done', ['month' => $monthName]);
@endphp

<div class="flex flex-col gap-2.5" data-update-numbers>
    <h3 class="text-lg font-bold">2. {{ __('annual_plans.up.numbers_title') }}</h3>
    @unless ($readOnly)<p class="text-sm text-desk-ink-2">{{ __('annual_plans.up.numbers_help', ['month' => $monthName]) }}</p>@endunless
    @if ($rows !== [])
        <x-ui.data-table :caption="__('annual_plans.up.numbers_title')">
            <x-slot:head>
                <th>{{ __('annual_plans.up.col_batch') }}</th>
                <th>{{ __('annual_plans.up.col_planned_batch') }}</th>
                <th>{{ $doneLabel }}</th>
                <th>{{ __('annual_plans.wf.hours_each') }}</th>
            </x-slot:head>
            @foreach ($rows as $row)
                @php $item = $row['item']; $batch = $row['batch']; @endphp
                <tr wire:key="num-{{ $batch->id }}">
                    <x-ui.data-table.cell :label="__('annual_plans.up.col_batch')">
                        <span class="block font-semibold" dir="auto">{{ $item->activity?->statement }}</span>
                        <span class="block text-xs text-desk-ink-3">{{ $item->is_single_week ? __('annual_plans.wf.week_n', ['n' => $row['index'] + 1]) : __('annual_plans.wf.batch_n', ['n' => $row['index'] + 1]) }} · {{ $batch->start_week->translatedFormat('j M') }}@unless ($item->is_single_week) – {{ $batch->end_week->translatedFormat('j M') }}@endunless</span>
                    </x-ui.data-table.cell>
                    <x-ui.data-table.cell :label="__('annual_plans.up.col_planned_batch')">
                        <span class="tabular-nums">{{ $item->counted((int) $batch->planned_count) }}</span>
                    </x-ui.data-table.cell>
                    <x-ui.data-table.cell :label="$doneLabel">
                        <x-ui.form-input
                            type="number"
                            min="0"
                            wire:model.live.blur="draft.numbers.{{ $batch->id }}"
                            :label="$doneLabel"
                            :disabled="$readOnly"
                            :class="'w-24 '.($this->isMissing('number:'.$batch->id) ? 'rounded-lg ring-2 ring-primary' : '')"
                            compact
                            hide-label
                            data-test="done-count"
                        />
                    </x-ui.data-table.cell>
                    <x-ui.data-table.cell :label="__('annual_plans.wf.hours_each')">
                        <span class="tabular-nums">{{ $item->unit->needsHours() && $batch->hours_each !== null ? rtrim(rtrim((string) $batch->hours_each, '0'), '.').' h' : '—' }}</span>
                    </x-ui.data-table.cell>
                </tr>
            @endforeach
        </x-ui.data-table>
    @endif

    <div class="flex flex-col gap-2" data-update-files>
        <span class="text-sm font-bold text-desk-ink-2">{{ __('annual_plans.up.files_title') }}</span>
        @unless ($readOnly)<p class="text-xs text-desk-ink-3">{{ __('annual_plans.up.files_help') }}</p>@endunless
        <div class="flex flex-col gap-1.5">
            @forelse ($files as $file)
                <div class="flex items-center gap-2.5 rounded-lg border border-desk-line bg-paper px-3 py-1.5 text-sm" wire:key="file-{{ $file->id }}">
                    <flux:icon icon="paper-clip" variant="micro" class="size-4 shrink-0 text-desk-ink-3" aria-hidden="true" />
                    <span class="min-w-0 flex-1 truncate" dir="auto">{{ $file->original_name }}</span>
                    <x-button :wire:navigate="false" variant="ghost" size="sm" :href="route('plan-updates.files.download', $file)" target="_blank" rel="noopener" data-test="open-plan-update-file">{{ __('annual_plans.up.open_file') }}</x-button>
                    @unless ($readOnly)<x-button variant="ghost" size="sm" type="button" wire:click="confirmRemoveFile({{ $file->id }})">{{ __('annual_plans.wf.remove') }}</x-button>@endunless
                </div>
            @empty
                @if ($readOnly)<span class="text-sm text-desk-ink-3">{{ __('annual_plans.up.no_files') }}</span>@endif
            @endforelse
        </div>
        @unless ($readOnly)
            {{-- A native picker on purpose: the shared file field takes one file, this one takes several at once. --}}
            <label @class(['inline-flex h-9.5 cursor-pointer items-center gap-2 self-start rounded-lg border border-dashed bg-paper px-3 text-sm font-semibold focus-within:ring-2 focus-within:ring-primary', 'border-2 border-primary' => $this->isMissing('files'), 'border-desk-line-2' => ! $this->isMissing('files')])>+ {{ __('annual_plans.up.add_files') }}<input type="file" class="sr-only" multiple accept=".pdf,.docx,.xlsx,.jpg,.png" wire:model="newFiles" aria-label="{{ __('annual_plans.up.add_files') }}" data-test="add-files"></label>
            <span wire:loading wire:target="newFiles" class="text-xs text-desk-ink-3">{{ __('common.updating') }}</span>
            @error('file') <p class="text-xs font-bold text-status-critical">{{ $message }}</p> @enderror
            @if ($errors->has('newFiles.*'))<p class="text-xs font-bold text-status-critical" data-test="file-rejected">{{ __('annual_plans.up.file_rejected') }}</p>@endif
            @if ($this->isMissing('files'))<p class="text-xs font-bold text-status-critical">{{ __('annual_plans.up.add_one_file') }}</p>@endif
        @endunless
    </div>
</div>

<x-ui.confirm-modal
    wire:model="showRemoveFileModal"
    close="cancelRemoveFile"
    :title="__('annual_plans.up.remove_file_title')"
    :message="__('annual_plans.up.remove_file_message')"
    confirm="removeConfirmedFile"
    :confirm-label="__('annual_plans.wf.remove')"
    confirm-test="confirm-remove-plan-update-file"
/>
