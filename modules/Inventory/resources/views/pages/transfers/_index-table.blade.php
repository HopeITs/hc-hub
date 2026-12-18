{{--
    The transfers register's table. Included by ⚡index.blade.php; reads $transfers
    (the paginator, with both cities and centers loaded and the items counted).
    The eye opens the transfer's page.
--}}
@php
    $muted = 'text-secondary-medium dark:text-ink-muted';
    $place = fn ($city, $center): string => trim(($city?->name ?? '').($center !== null ? ' · '.$center->name : ''), ' ·');
@endphp

@if ($transfers->isEmpty())
    <x-center-empty-state icon="inbox" :title="__('inventory.transfers.empty.'.$tab)" :description="__('inventory.transfers.empty.body')" />
@else
    <x-ui.data-table loading-target="tab,gotoPage,nextPage,previousPage" :caption="__('inventory.transfers.title')">
        <x-slot:head>
            <th>{{ __('inventory.transfers.columns.reference') }}</th>
            <th>{{ __('inventory.transfers.columns.route') }}</th>
            <th>{{ __('inventory.transfers.columns.status') }}</th>
            <th>{{ __('inventory.transfers.columns.items') }}</th>
            <th>{{ __('inventory.transfers.columns.received') }}</th>
            <th>{{ __('inventory.transfers.columns.sent') }}</th>
            <th><span class="sr-only">{{ __('common.actions') }}</span></th>
        </x-slot:head>

        @foreach ($transfers as $transfer)
            <tr wire:key="transfer-{{ $transfer->id }}" data-transfer="{{ $transfer->id }}">
                <td><span class="inline-block whitespace-nowrap font-semibold" dir="ltr">{{ $transfer->reference }}</span></td>
                <td dir="auto">
                    <span class="block">{{ $place($transfer->fromCity, $transfer->fromCenter) }}</span>
                    <span class="block text-xs {{ $muted }}">{{ __('inventory.transfers.show.to') }}: {{ $place($transfer->toCity, $transfer->toCenter) }}</span>
                </td>
                <td><x-inventory::transfer-status-badge :status="$transfer->status" /></td>
                <td class="tabular-nums" data-items="{{ $transfer->items_count }}">{{ $transfer->items_count }}</td>
                <td class="tabular-nums" data-received="{{ $transfer->received_items_count }}">{{ __('inventory.transfers.progress', ['received' => $transfer->received_items_count, 'total' => $transfer->items_count]) }}</td>
                <td @class(['@max-3xl:hidden' => $transfer->sent_at === null])>
                    @if ($transfer->sent_at !== null)
                        {{ $transfer->sent_at->translatedFormat(__('formats.date')) }}
                    @else
                        <span class="{{ $muted }}">—</span>
                    @endif
                </td>
                <td>
                    <span class="flex items-center justify-end gap-1">
                        <x-button variant="ghost" size="sm" icon="eye" :href="route('inventory.transfers.show', $transfer->id)" wire:navigate :aria-label="__('common.view_name', ['name' => $transfer->reference])" data-test="view-transfer" />
                    </span>
                </td>
            </tr>
        @endforeach
    </x-ui.data-table>

    <x-ui.pager class="mt-3" :paginator="$transfers" scroll-to="#inventory-transfers-heading" />
@endif
