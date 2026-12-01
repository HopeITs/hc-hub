{{-- The header row of one planned activity: name, its summary once ready, and the Ready / Needs details badge. --}}
@php
    $summaryBatches = $this->batchRows($item);
    $countTotal = array_sum(array_map(fn (array $batch): int => (int) ($batch['count'] ?? 0), $summaryBatches));
    $placeNames = array_values(array_intersect_key($this->cityNames, array_flip($item->cityIds())));
    $showSummary = $item->is_ready || $readOnly;
@endphp

{{-- A raw button on purpose: the whole row is the toggle and wraps over several lines, which the shared button (one fixed-height line) cannot do. --}}
<button type="button" @class(['flex w-full flex-wrap items-center gap-x-2.5 gap-y-1.5 px-4 py-3.5 text-start', 'cursor-pointer hover:bg-tint' => ! $readOnly, 'cursor-default' => $readOnly]) @unless ($readOnly) wire:click="toggleItem({{ $item->id }})" @endunless aria-expanded="{{ $isOpen ? 'true' : 'false' }}" @if ($readOnly) tabindex="-1" @endif data-item-head>
    <b class="min-w-0 flex-1" dir="auto">{{ $item->activity?->statement }}</b>
    @if ($showSummary)
        <span class="text-sm text-desk-ink-2">{{ $item->is_single_week ? trans_choice('annual_plans.wf.single_weeks', count($summaryBatches), ['count' => count($summaryBatches)]) : trans_choice('annual_plans.wf.batches', count($summaryBatches), ['count' => count($summaryBatches)]) }} · {{ $item->counted($countTotal) }} · {{ implode(__('common.list_separator'), $placeNames) }}</span>
    @endif
    @unless ($readOnly)
        <x-ui.chip :tone="$item->is_ready ? 'good' : 'warn'" data-item-badge="{{ $item->is_ready ? 'ready' : 'needs' }}">{{ $item->is_ready ? __('annual_plans.wf.ready') : __('annual_plans.wf.needs_details') }}</x-ui.chip>
        <span class="text-desk-ink-3" aria-hidden="true">{{ $isOpen ? '▲' : '▼' }}</span>
    @endunless
</button>
