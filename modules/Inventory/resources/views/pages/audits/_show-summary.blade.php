{{--
    The close summary of a closed audit. Included by ⚡show.blade.php with
    $summary (AuditSummary::of) and $discrepancies (AuditSummary::discrepancies,
    the same rule as the count). Read-only.
--}}
@php
    $muted = 'text-secondary-medium dark:text-ink-muted';
@endphp

<div class="flex flex-col gap-4" data-test="audit-summary">
    <div class="grid grid-cols-2 gap-3 @2xl/show:grid-cols-4">
        <x-ui.stat-tile :label="__('enums.inventory.audit_result.found')" :value="$summary['found']" :denominator="$summary['total']" tone="good" data-test="summary-found" />
        <x-ui.stat-tile :label="__('enums.inventory.audit_result.missing')" :value="$summary['missing']" tone="critical" data-test="summary-missing" />
        <x-ui.stat-tile :label="__('enums.inventory.audit_result.damaged')" :value="$summary['damaged']" tone="warn" data-test="summary-damaged" />
        <x-ui.stat-tile :label="__('inventory.audits.summary.discrepancies')" :value="$summary['discrepancies']" data-test="summary-discrepancies" />
    </div>

    @if ($discrepancies->isNotEmpty())
        <section class="flex flex-col gap-2" aria-labelledby="audit-discrepancies-heading" data-test="discrepancy-list">
            <h2 class="type-label" id="audit-discrepancies-heading">{{ __('inventory.audits.summary.discrepancy_list') }}</h2>
            <p class="text-sm {{ $muted }}">{{ __('inventory.audits.summary.discrepancy_hint') }}</p>
            <ul class="flex flex-col gap-2">
                @foreach ($discrepancies as $item)
                    @php
                        $asset = $item->asset;
                        $registered = trim($asset->city->name.($asset->center !== null ? ' · '.$asset->center->name : ''), ' ·');
                    @endphp
                    <li wire:key="discrepancy-{{ $item->id }}" class="flex flex-col gap-1 rounded-xl border border-secondary-soft bg-white p-3 dark:border-line dark:bg-surface-1" data-discrepancy="{{ $item->asset_id }}">
                        <div class="flex items-start justify-between gap-3">
                            <p class="font-semibold" dir="ltr">{{ $asset->asset_tag }}</p>
                            <x-tag tone="warn">{{ $item->is_added ? __('inventory.audits.summary.reason_added') : __('inventory.audits.summary.reason_elsewhere') }}</x-tag>
                        </div>
                        <p class="text-sm {{ $muted }}" dir="auto">{{ $asset->category->name }}@if (trim($asset->brand.' '.$asset->model) !== '') · {{ trim($asset->brand.' '.$asset->model) }}@endif</p>
                        <p class="text-sm" dir="auto"><span class="font-medium">{{ __('inventory.audits.summary.registered_in') }}:</span> {{ $registered }}</p>
                        @if ($item->note !== null)
                            <p class="text-sm" dir="auto">{{ $item->note }}</p>
                        @endif
                    </li>
                @endforeach
            </ul>
        </section>
    @endif
</div>
