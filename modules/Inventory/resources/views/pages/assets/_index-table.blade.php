{{--
    The asset register's table. Included by ⚡index.blade.php; reads $assets
    (the paginator), $hasFilters and $manageCities (the cities the user manages, null = all) and $transferCities (where they may transfer, null = all, [] = nowhere).
    The eye opens the show page; the pencil, first for managers, is the edit link.
--}}
@php
    $muted = 'text-secondary-medium dark:text-ink-muted';
    // Shown only while the rows are stacked (phones), where the table head is hidden.
    $stackedLabel = '@3xl:hidden me-1 text-xs '.$muted;
    // The select column is for users who may transfer somewhere; each row's box only where that row can go.
    $canSelect = $transferCities === null || $transferCities !== [];
@endphp

@if ($assets->isEmpty())
    @if ($hasFilters)
        <x-center-empty-state variant="filtered" icon="magnifying-glass" :title="__('inventory.assets.no_matches')" :description="__('common.change_the_search_or_filters_and_try_again')">
            <x-slot:action>
                <x-button variant="primary" icon="arrow-path" wire:click="clearFilters">{{ __('common.reset_filters') }}</x-button>
            </x-slot:action>
        </x-center-empty-state>
    @else
        <x-center-empty-state icon="inbox" :title="__('inventory.assets.empty.heading')" :description="__('inventory.assets.empty.body')" />
    @endif
@else
    <x-ui.data-table loading-target="search,city,center,program,group,category,status,holder,retired,gotoPage,nextPage,previousPage,clearFilters" :caption="__('inventory.assets.title')">
        <x-slot:head>
            @if ($canSelect)
                <th><span class="sr-only">{{ __('inventory.transfers.bulk.select_label') }}</span></th>
            @endif
            <th>{{ __('inventory.assets.columns.tag') }}</th>
            <th>{{ __('inventory.assets.columns.category') }}</th>
            <th>{{ __('inventory.assets.columns.brand_model') }}</th>
            <th>{{ __('inventory.assets.columns.serial') }}</th>
            <th>{{ __('inventory.assets.columns.status') }}</th>
            <th>{{ __('inventory.assets.columns.holder') }}</th>
            <th>{{ __('inventory.assets.columns.location') }}</th>
            <th>{{ __('inventory.assets.columns.last_verified') }}</th>
            <th><span class="sr-only">{{ __('common.actions') }}</span></th>
        </x-slot:head>

        @foreach ($assets as $asset)
            @php
                $holderName = \Modules\Inventory\Support\AssetHolder::name($asset);
                $brandModel = trim($asset->brand.' '.$asset->model);
            @endphp
            <tr wire:key="asset-{{ $asset->id }}" data-asset="{{ $asset->id }}">
                @if ($canSelect)
                    <td>
                        @if ($asset->status === \Modules\Inventory\Enums\AssetStatus::InStock && $asset->inTransitItem === null && ($transferCities === null || in_array($asset->city_id, $transferCities, true)))
                            <flux:checkbox wire:model.live="selected" value="{{ $asset->id }}" :aria-label="__('inventory.transfers.bulk.select_row', ['tag' => $asset->asset_tag])" data-test="select-asset-{{ $asset->id }}" />
                        @endif
                    </td>
                @endif
                <td><span class="inline-block whitespace-nowrap font-semibold" dir="ltr">{{ $asset->asset_tag }}</span></td>
                <td dir="auto">{{ $asset->category->name }}</td>
                <td @class(['@max-3xl:hidden' => $brandModel === ''])>
                    @if ($brandModel !== '')
                        <span dir="auto">{{ $brandModel }}</span>
                    @else
                        <span class="{{ $muted }}">—</span>
                    @endif
                </td>
                <td @class(['@max-3xl:hidden' => $asset->serial_number === null])>
                    @if ($asset->serial_number !== null)
                        <span dir="ltr" class="break-all">{{ $asset->serial_number }}</span>
                    @else
                        <span class="{{ $muted }}">—</span>
                    @endif
                </td>
                <td>
                    <x-inventory::status-badge :status="$asset->status" />
                    <x-inventory::in-transit-badge :item="$asset->inTransitItem" class="mt-1" />
                </td>
                <td dir="auto" @class(['@max-3xl:hidden' => $holderName === ''])>
                    @if ($holderName !== '')
                        <span class="{{ $stackedLabel }}">{{ __('inventory.assets.columns.holder') }}</span>
                        {{ $holderName }}
                    @else
                        <span class="{{ $muted }}">—</span>
                    @endif
                </td>
                <td>
                    <span class="block" dir="auto">{{ $asset->city->name }}</span>
                    @if ($asset->center !== null)
                        <span class="block text-xs {{ $muted }}" dir="auto">{{ $asset->center->name }}</span>
                    @endif
                </td>
                <td @class(['@max-3xl:hidden' => $asset->last_verified_at === null])>
                    @if ($asset->last_verified_at !== null)
                        <span class="{{ $stackedLabel }}">{{ __('inventory.assets.columns.last_verified') }}</span>
                        {{ $asset->last_verified_at->translatedFormat(__('formats.date')) }}
                    @else
                        <span class="{{ $muted }}">—</span>
                    @endif
                </td>
                <td>
                    <span class="flex items-center justify-end gap-1">
                        <x-button variant="ghost" size="sm" icon="eye" :href="route('inventory.assets.show', $asset->id)" wire:navigate :aria-label="__('common.view_name', ['name' => $asset->asset_tag])" data-test="view-asset" />
                        @if ($manageCities === null || in_array($asset->city_id, $manageCities, true))
                            <x-button variant="ghost" size="sm" icon="pencil-square" :href="route('inventory.assets.edit', $asset->id)" wire:navigate :aria-label="__('common.edit_name', ['name' => $asset->asset_tag])" data-test="edit-asset" />
                        @endif
                    </span>
                </td>
            </tr>
        @endforeach
    </x-ui.data-table>

    <x-ui.pager class="mt-3" :paginator="$assets" scroll-to="#inventory-assets-heading" />
@endif
