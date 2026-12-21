{{--
    One item of "My equipment": tag, status, what and when. Included by
    ⚡index.blade.php with $asset, $custody (null for an imported asset with
    no custody row) and $mode (pending | held | returned). Shows no price, no
    invoice and no person's name. "Confirm receipt" only on a pending item;
    "Report a problem" only while a report is still possible.
--}}
@use('Modules\Inventory\Support\CustodyOptions')

@php
    $muted = 'text-secondary-medium dark:text-ink-muted';
    $format = fn (?\DateTimeInterface $at): string => $at === null ? '—' : \Illuminate\Support\Carbon::instance($at)->translatedFormat(__('formats.date'));
    $reportable = $mode !== 'returned' && CustodyOptions::problemTargets($asset->status) !== [];
    $makeModel = trim(($asset->brand ?? '').' '.($asset->model ?? ''));
@endphp

<x-card class="h-full" data-test="mine-item" data-asset-tag="{{ $asset->asset_tag }}">
    <div class="flex flex-col gap-3">
        <div class="flex flex-wrap items-start justify-between gap-2">
            <div class="min-w-0">
                <p class="font-mono text-base font-bold text-secondary-dark dark:text-ink"><bdi>{{ $asset->asset_tag }}</bdi></p>
                <p class="text-sm {{ $muted }}" dir="auto">{{ $asset->category?->name }}@if ($makeModel !== '') · {{ $makeModel }}@endif</p>
            </div>
            {{-- A returned item is no longer theirs: where it is today is not shown. --}}
            @if ($mode !== 'returned')
                <x-inventory::status-badge :status="$asset->status" />
            @endif
        </div>

        <dl class="grid grid-cols-2 gap-x-4 gap-y-2 text-sm">
            @if ($asset->serial_number !== null)
                <div class="col-span-2 flex flex-col gap-0.5">
                    <dt class="type-label">{{ __('inventory.mine.fields.serial') }}</dt>
                    <dd><bdi class="font-mono">{{ $asset->serial_number }}</bdi></dd>
                </div>
            @endif
            @if ($custody !== null)
                <div class="flex flex-col gap-0.5">
                    <dt class="type-label">{{ __('inventory.mine.fields.handed_at') }}</dt>
                    <dd><bdi>{{ $format($custody->handed_at) }}</bdi></dd>
                </div>
                <div class="flex flex-col gap-0.5">
                    <dt class="type-label">{{ __('inventory.custody.fields.condition') }}</dt>
                    <dd>{{ $custody->condition_out->label() }}</dd>
                </div>
                @if ($mode === 'returned')
                    <div class="flex flex-col gap-0.5">
                        <dt class="type-label">{{ __('inventory.mine.fields.returned_at') }}</dt>
                        <dd><bdi>{{ $format($custody->returned_at) }}</bdi></dd>
                    </div>
                    <div class="flex flex-col gap-0.5">
                        <dt class="type-label">{{ __('inventory.mine.fields.condition_in') }}</dt>
                        <dd>{{ $custody->condition_in?->label() ?? '—' }}</dd>
                    </div>
                @endif
                <div class="flex flex-col gap-0.5">
                    <dt class="type-label">{{ __('inventory.mine.fields.acknowledged_at') }}</dt>
                    <dd>
                        @if ($custody->acknowledged_at !== null)
                            <bdi>{{ $format($custody->acknowledged_at) }}</bdi>
                        @else
                            {{ __('inventory.custody.history.not_confirmed') }}
                        @endif
                    </dd>
                </div>
            @else
                <div class="col-span-2 {{ $muted }}">{{ __('inventory.mine.no_confirm_needed') }}</div>
            @endif
        </dl>

        @if ($mode === 'pending' || $reportable)
            <div class="flex flex-wrap items-center gap-2">
                @if ($mode === 'pending')
                    <x-button variant="primary" size="sm" icon="check" :reveal="false" :target="'confirmReceipt('.$custody->id.')'" wire:click="confirmReceipt({{ $custody->id }})" data-test="confirm-receipt">{{ __('inventory.custody.confirm_receipt') }}</x-button>
                @endif
                @if ($reportable)
                    <x-button variant="outline" size="sm" icon="exclamation-triangle" :reveal="false" :target="'openReport('.$asset->id.')'" wire:click="openReport({{ $asset->id }})" data-test="report-problem">{{ __('inventory.custody.menu.report_problem') }}</x-button>
                @endif
            </div>
        @endif
    </div>
</x-card>
