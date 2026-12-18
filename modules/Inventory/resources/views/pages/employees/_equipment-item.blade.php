{{--
    One item of the "Asset custody" tab: tag, what, when. Included by
    ⚡equipment.blade.php with $asset, $custody (null for an imported asset
    with no custody row) and $mode (held | returned). Read-only; no price, no
    invoice, no other person's name. The tag links to the asset only when the
    viewer may open it.
--}}
@php
    $muted = 'text-secondary-medium dark:text-ink-muted';
    $format = fn (?\DateTimeInterface $at): string => $at === null ? '—' : \Illuminate\Support\Carbon::instance($at)->translatedFormat(__('formats.date'));
    $makeModel = trim(($asset->brand ?? '').' '.($asset->model ?? ''));
    $canOpen = auth()->user()->can('view', $asset);
@endphp

<x-card class="h-full" data-test="employee-equipment-row" data-asset-tag="{{ $asset->asset_tag }}">
    <div class="flex flex-col gap-3">
        <div class="flex flex-wrap items-start justify-between gap-2">
            <div class="min-w-0">
                <p class="font-mono font-bold text-secondary-dark dark:text-ink">
                    @if ($canOpen)
                        <a href="{{ route('inventory.assets.show', $asset) }}" wire:navigate class="underline-offset-2 hover:underline"><bdi>{{ $asset->asset_tag }}</bdi></a>
                    @else
                        <bdi>{{ $asset->asset_tag }}</bdi>
                    @endif
                </p>
                <p class="text-sm {{ $muted }}" dir="auto">{{ $asset->category?->name }}@if ($makeModel !== '') · {{ $makeModel }}@endif</p>
            </div>
            @if ($mode === 'held')
                <x-inventory::status-badge :status="$asset->status" />
            @endif
        </div>

        <dl class="grid grid-cols-2 gap-x-4 gap-y-2 text-sm">
            @if ($asset->serial_number !== null)
                <div class="col-span-2 flex flex-col gap-0.5">
                    <dt class="type-label">{{ __('inventory.employee_tab.fields.serial') }}</dt>
                    <dd><bdi class="font-mono">{{ $asset->serial_number }}</bdi></dd>
                </div>
            @endif
            @if ($custody !== null)
                <div class="flex flex-col gap-0.5">
                    <dt class="type-label">{{ __('inventory.employee_tab.fields.handed_at') }}</dt>
                    <dd><bdi>{{ $format($custody->handed_at) }}</bdi></dd>
                </div>
                @if ($mode === 'returned')
                    <div class="flex flex-col gap-0.5">
                        <dt class="type-label">{{ __('inventory.employee_tab.fields.returned_at') }}</dt>
                        <dd><bdi>{{ $format($custody->returned_at) }}</bdi></dd>
                    </div>
                    <div class="flex flex-col gap-0.5">
                        <dt class="type-label">{{ __('inventory.employee_tab.fields.condition_in') }}</dt>
                        <dd>{{ $custody->condition_in?->label() ?? '—' }}</dd>
                    </div>
                @elseif (! $custody->isAcknowledged())
                    <div class="flex flex-col gap-0.5">
                        <dt class="type-label">{{ __('inventory.mine.fields.acknowledged_at') }}</dt>
                        <dd>{{ __('inventory.employee_tab.waiting') }}</dd>
                    </div>
                @endif
            @else
                <div class="col-span-2 {{ $muted }}">{{ __('inventory.employee_tab.no_record') }}</div>
            @endif
        </dl>
    </div>
</x-card>
