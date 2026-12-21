{{--
    The audit history table. Included by ⚡index.blade.php; reads $audits (the
    paginator). Open audits come first. The progress figure is the row's
    items_count / recorded_count (one query for the page).
--}}
@php
    $muted = 'text-secondary-medium dark:text-ink-muted';
    // Shown only while the rows are stacked (phones), where the table head is hidden.
    $stackedLabel = '@3xl:hidden me-1 text-xs '.$muted;
@endphp

@if ($audits->isEmpty())
    <x-center-empty-state icon="inbox" :title="__('inventory.audits.empty.heading')" :description="__('inventory.audits.empty.body')" />
@else
    <x-ui.data-table loading-target="gotoPage,nextPage,previousPage" :caption="__('inventory.audits.title')">
        <x-slot:head>
            <th>{{ __('inventory.audits.columns.scope') }}</th>
            <th>{{ __('inventory.audits.columns.status') }}</th>
            <th>{{ __('inventory.audits.columns.started') }}</th>
            <th>{{ __('inventory.audits.columns.closed') }}</th>
            <th>{{ __('inventory.audits.columns.progress') }}</th>
            <th><span class="sr-only">{{ __('common.actions') }}</span></th>
        </x-slot:head>

        @foreach ($audits as $audit)
            @php
                $total = (int) $audit->items_count;
                $recorded = (int) $audit->recorded_count;
                $percent = $total === 0 ? 0 : (int) round($recorded / $total * 100);
            @endphp
            <tr wire:key="audit-{{ $audit->id }}" data-audit="{{ $audit->id }}">
                <td>
                    <a class="block font-semibold hover:underline" href="{{ route('inventory.audits.show', $audit->id) }}" wire:navigate dir="auto">{{ $audit->city->name }}</a>
                    <span class="block text-xs {{ $muted }}" dir="auto">{{ $audit->center?->name ?? __('inventory.audits.whole_city') }}</span>
                </td>
                <td>
                    @if ($audit->isOpen())
                        <x-tag tone="warn">{{ __('inventory.audits.status.open') }}</x-tag>
                    @else
                        <x-tag tone="good">{{ __('inventory.audits.status.closed') }}</x-tag>
                    @endif
                </td>
                <td>
                    <span class="{{ $stackedLabel }}">{{ __('inventory.audits.columns.started') }}</span>
                    <span class="whitespace-nowrap" dir="auto">{{ $audit->started_at->translatedFormat(__('formats.date')) }}</span>
                    <span class="block text-xs {{ $muted }}" dir="auto">{{ $audit->startedBy?->name }}</span>
                </td>
                <td @class(['@max-3xl:hidden' => $audit->closed_at === null])>
                    @if ($audit->closed_at !== null)
                        <span class="{{ $stackedLabel }}">{{ __('inventory.audits.columns.closed') }}</span>
                        <span class="whitespace-nowrap" dir="auto">{{ $audit->closed_at->translatedFormat(__('formats.date')) }}</span>
                    @else
                        <span class="{{ $muted }}">—</span>
                    @endif
                </td>
                <td>
                    <span class="block tabular-nums" dir="auto">{{ __('inventory.audits.progress_of', ['recorded' => $recorded, 'total' => $total]) }}</span>
                    <x-ui.progress-bar class="mt-1 min-w-24" :value="$percent" :tone="$audit->isOpen() ? 'warn' : 'good'" :label="__('inventory.audits.columns.progress')" label-hidden />
                </td>
                <td>
                    <span class="flex items-center justify-end gap-1">
                        <x-button variant="ghost" size="sm" icon="eye" :href="route('inventory.audits.show', $audit->id)" :aria-label="__('inventory.audits.open', ['place' => $audit->center?->name ?? $audit->city->name])" data-test="open-audit" />
                    </span>
                </td>
            </tr>
        @endforeach
    </x-ui.data-table>

    <x-ui.pager class="mt-3" :paginator="$audits" scroll-to="#inventory-audits-heading" />
@endif
