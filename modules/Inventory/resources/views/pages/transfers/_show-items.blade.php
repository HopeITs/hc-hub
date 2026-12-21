{{--
    The transfer's checklist. Included by ⚡show.blade.php with $record, $items,
    $canEdit (a draft the viewer may edit: remove per row) and $canReceive (in
    transit and the viewer is the destination: "Received" per waiting row). A
    tag links to the asset only for a viewer who may open that asset.
--}}
@php
    $muted = 'text-secondary-medium dark:text-ink-muted';
    $openable = $this->openableAssetIds;
@endphp

<div>
    <h2 class="type-label mb-2">{{ __('inventory.transfers.show.items') }}</h2>

    @if ($items->isEmpty())
        <x-center-empty-state icon="inbox" :title="__('inventory.transfers.show.no_items')" />
    @else
        <x-ui.data-table :caption="__('inventory.transfers.show.items')">
            <x-slot:head>
                <th>{{ __('inventory.transfers.show.item_columns.tag') }}</th>
                <th>{{ __('inventory.transfers.show.item_columns.asset') }}</th>
                <th>{{ __('inventory.transfers.show.item_columns.received') }}</th>
                <th>{{ __('inventory.transfers.show.item_columns.note') }}</th>
                <th><span class="sr-only">{{ __('common.actions') }}</span></th>
            </x-slot:head>

            @foreach ($items as $item)
                @php
                    $asset = $item->asset;
                    $name = trim(($asset->category?->name ?? '').' '.trim($asset->brand.' '.$asset->model));
                @endphp
                <tr wire:key="item-{{ $item->id }}" data-item="{{ $item->asset_id }}" @if ($item->isReceived()) data-received @endif>
                    <td>
                        @if (in_array($item->asset_id, $openable, true))
                            <a class="inline-block whitespace-nowrap font-semibold underline" dir="ltr" href="{{ route('inventory.assets.show', $item->asset_id) }}" wire:navigate>{{ $asset->asset_tag }}</a>
                        @else
                            <span class="inline-block whitespace-nowrap font-semibold" dir="ltr">{{ $asset->asset_tag }}</span>
                        @endif
                    </td>
                    <td dir="auto">{{ $name }}</td>
                    <td>
                        @if ($item->isReceived())
                            <span class="block">{{ $item->received_at->translatedFormat(__('formats.date')) }}</span>
                            <span class="block text-xs {{ $muted }}" dir="auto">{{ $item->receivedBy?->name }}</span>
                        @else
                            <span class="{{ $muted }}">{{ __('inventory.transfers.show.waiting') }}</span>
                        @endif
                    </td>
                    <td @class(['@max-3xl:hidden' => $item->note === null])>
                        @if ($item->note !== null)
                            <span dir="auto">{{ $item->note }}</span>
                        @else
                            <span class="{{ $muted }}">—</span>
                        @endif
                    </td>
                    <td>
                        <span class="flex items-center justify-end gap-1">
                            @if ($canReceive && ! $item->isReceived())
                                <x-button variant="outline" size="sm" icon="check" wire:click="openReceive({{ $item->asset_id }})" :aria-label="__('inventory.transfers.show.actions.receive_name', ['tag' => $asset->asset_tag])" data-test="receive-item">{{ __('inventory.transfers.show.actions.receive') }}</x-button>
                            @endif
                            @if ($canEdit)
                                <x-button variant="ghost" size="sm" icon="x-mark" wire:click="removeItem({{ $item->asset_id }})" :aria-label="__('inventory.transfers.show.actions.remove_name', ['tag' => $asset->asset_tag])" data-test="remove-item" />
                            @endif
                        </span>
                    </td>
                </tr>
            @endforeach
        </x-ui.data-table>
    @endif
</div>
