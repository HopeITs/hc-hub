{{--
    The disposals table of the current tab. Included by ⚡index.blade.php;
    reads $disposals (the paginator) and the page's computeds `prices` (only
    the sales the viewer may see the price of) and `userNames`. The asset tag
    links to the asset page; the eye button opens the request in the dialog.
--}}
@php
    $muted = 'text-secondary-medium dark:text-ink-muted';
    $stackedLabel = '@3xl:hidden me-1 text-xs '.$muted;
    $prices = $this->prices;
    $names = $this->userNames;
    $decidedTab = $tab === 'decided';
    $tones = ['pending' => 'warn', 'approved' => 'good', 'rejected' => 'critical'];
@endphp

@if ($disposals->isEmpty())
    <x-center-empty-state
        icon="inbox"
        :title="__('inventory.disposals.empty.'.($decidedTab ? 'decided_heading' : 'pending_heading'))"
        :description="__('inventory.disposals.empty.'.($decidedTab ? 'decided_body' : 'pending_body'))"
    />
@else
    <x-ui.data-table loading-target="tab,gotoPage,nextPage,previousPage" :caption="__('inventory.disposals.title')">
        <x-slot:head>
            <th>{{ __('inventory.disposals.columns.asset') }}</th>
            <th>{{ __('inventory.disposals.columns.type') }}</th>
            <th>{{ __('inventory.disposals.columns.reason') }}</th>
            <th>{{ __('inventory.disposals.columns.requester') }}</th>
            <th>{{ __('inventory.disposals.columns.date') }}</th>
            @if ($prices !== [])
                <th>{{ __('inventory.disposals.columns.price') }}</th>
            @endif
            <th>{{ __('inventory.disposals.columns.status') }}</th>
            <th><span class="sr-only">{{ __('common.actions') }}</span></th>
        </x-slot:head>

        @foreach ($disposals as $disposal)
            @php $tag = (string) $disposal->asset?->asset_tag; @endphp
            <tr wire:key="disposal-{{ $disposal->id }}" data-disposal="{{ $disposal->id }}">
                <td>
                    @if ($disposal->asset !== null && auth()->user()->can('view', $disposal->asset))
                        <a class="whitespace-nowrap font-semibold underline" dir="ltr" href="{{ route('inventory.assets.show', $disposal->asset_id) }}" wire:navigate data-test="disposal-asset">{{ $tag }}</a>
                    @else
                        <span class="whitespace-nowrap font-semibold" dir="ltr">{{ $tag }}</span>
                    @endif
                </td>
                <td>{{ $disposal->type->label() }}</td>
                <td class="max-w-xs" dir="auto">
                    <span class="line-clamp-2">{{ $disposal->reason }}</span>
                </td>
                <td dir="auto">
                    <span class="{{ $stackedLabel }}">{{ __('inventory.disposals.columns.requester') }}</span>
                    {{ $names[$disposal->requested_by] ?? '—' }}
                </td>
                <td class="whitespace-nowrap tabular-nums" dir="ltr">{{ $disposal->created_at?->translatedFormat(__('formats.date')) }}</td>
                @if ($prices !== [])
                    <td class="whitespace-nowrap tabular-nums" dir="ltr">
                        @isset($prices[$disposal->id])
                            {{ number_format((float) $prices[$disposal->id]['amount'], 2) }} {{ $prices[$disposal->id]['currency'] }}
                        @else
                            <span class="{{ $muted }}">—</span>
                        @endisset
                    </td>
                @endif
                <td><x-tag :tone="$tones[$disposal->status->value]">{{ $disposal->status->label() }}</x-tag></td>
                <td>
                    <span class="flex items-center justify-end gap-1">
                        <x-button variant="ghost" size="sm" icon="eye" wire:click="openReview({{ $disposal->id }})" :aria-label="__('inventory.disposals.actions.open', ['asset' => $tag])" data-test="open-disposal" />
                    </span>
                </td>
            </tr>
        @endforeach
    </x-ui.data-table>

    <x-ui.pager class="mt-3" :paginator="$disposals" scroll-to="#inventory-disposals-heading" />
@endif
