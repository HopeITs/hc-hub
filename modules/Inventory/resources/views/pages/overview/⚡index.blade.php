<?php

use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use Modules\Inventory\Enums\AssetStatus;
use Modules\Inventory\Models\Asset;
use Modules\Inventory\Support\Desk\InventoryOverview;

/*
 * The inventory overview (I18): what is the state of our equipment, at a
 * glance. Every figure comes from InventoryOverview (the registers' own
 * scopes, grouped queries) and links to the register already filtered. A
 * user who only holds equipment (inventory.view-own, no register) is sent to
 * My equipment. No price and no licence key is ever read here.
 */
new #[Layout('layouts::desk'), Title('inventory.title')] class extends Component {
    public function mount(): void
    {
        if (! Auth::user()->can('viewAny', Asset::class)) {
            $this->redirectRoute('inventory.mine');
        }
    }

    /**
     * @return array<string, mixed>
     */
    #[Computed]
    public function overview(): array
    {
        return app(InventoryOverview::class)->for(Auth::user());
    }
};
?>

@php
    $overview = $this->overview;
    $statuses = InventoryOverview::statuses();
    $tiles = [
        'in_use' => ['icon' => 'computer-desktop', 'tone' => null],
        'in_stock' => ['icon' => 'archive-box', 'tone' => 'good'],
        'broken' => ['icon' => 'wrench-screwdriver', 'tone' => 'warn'],
        'missing' => ['icon' => 'question-mark-circle', 'tone' => 'critical'],
    ];
    $queues = $overview['queues'];
    $queueRows = [
        'handovers' => ['route' => route('inventory.assets.index', ['unconfirmed' => 1]), 'label' => __('inventory.overview.queues.handovers')],
        'transfers' => ['route' => route('inventory.transfers.index', ['tab' => 'incoming']), 'label' => __('inventory.overview.queues.transfers')],
        'disposals' => ['route' => route('inventory.disposals.index', ['tab' => 'pending']), 'label' => __('inventory.overview.queues.disposals')],
        'licenses' => ['route' => route('inventory.licenses.index', ['expiry' => 'soon']), 'label' => __('inventory.overview.queues.licenses', ['days' => InventoryOverview::LicenseDays])],
        'sims' => ['route' => route('inventory.sims.index', ['status' => 'suspended']), 'label' => __('inventory.overview.queues.sims')],
    ];
    $muted = 'text-secondary-medium dark:text-ink-muted';
    $stackedLabel = '@3xl:hidden me-1 text-xs '.$muted;
    $numberLink = 'tabular-nums font-semibold hover:underline focus-visible:underline';
@endphp

<x-desk.register heading-id="inventory-heading" :title="__('inventory.title')">
    <div class="grid gap-8" data-test="inventory-overview">
        <div class="grid grid-cols-2 gap-4 lg:grid-cols-4">
            @foreach ($statuses as $status)
                <x-ui.stat-tile
                    :label="$status->label()"
                    :value="number_format($overview['statuses'][$status->value])"
                    :icon="$tiles[$status->value]['icon']"
                    :tone="$tiles[$status->value]['tone']"
                    :href="route('inventory.assets.index', ['status' => $status->value])"
                    data-test="overview-tile-{{ $status->value }}"
                />
            @endforeach
        </div>

        <x-ui.section :title="__('inventory.overview.queues.title')" key="inventory-queues">
            <ul class="divide-y divide-board-line rounded-surface border border-board-line bg-board shadow-card dark:border-transparent dark:shadow-raised">
                @foreach ($queueRows as $key => $row)
                    @continue($queues[$key] === null)
                    <li class="flex items-center justify-between gap-3 px-4 py-3" wire:key="queue-{{ $key }}">
                        <a class="min-w-0 hover:underline" href="{{ $row['route'] }}" wire:navigate>{{ $row['label'] }}</a>
                        <a class="{{ $numberLink }} {{ $queues[$key] > 0 ? '' : $muted }}" href="{{ $row['route'] }}" wire:navigate data-test="overview-queue-{{ $key }}">{{ number_format($queues[$key]) }}</a>
                    </li>
                @endforeach
            </ul>
        </x-ui.section>

        <x-ui.section :title="__('inventory.overview.cities.title')" key="inventory-cities">
            @if ($overview['cities'] === [])
                <x-center-empty-state icon="inbox" :title="__('inventory.empty.heading')" :description="__('inventory.empty.body')" />
            @else
                <x-ui.data-table :caption="__('inventory.overview.cities.title')">
                    <x-slot:head>
                        <th>{{ __('common.city') }}</th>
                        @foreach ($statuses as $status)
                            <th>{{ $status->label() }}</th>
                        @endforeach
                        <th>{{ __('inventory.overview.total') }}</th>
                    </x-slot:head>

                    @foreach ($overview['cities'] as $city)
                        <tr wire:key="overview-city-{{ $city['id'] }}" data-test="overview-city-{{ $city['id'] }}">
                            <td class="font-semibold">
                                <a class="hover:underline" href="{{ route('inventory.assets.index', ['city' => $city['id']]) }}" wire:navigate>{{ $city['name'] }}</a>
                            </td>
                            @foreach ($statuses as $status)
                                <td>
                                    <span class="{{ $stackedLabel }}">{{ $status->label() }}</span>
                                    <a class="{{ $numberLink }} {{ $city['counts'][$status->value] > 0 ? '' : $muted }}" href="{{ route('inventory.assets.index', ['status' => $status->value, 'city' => $city['id']]) }}" wire:navigate>{{ number_format($city['counts'][$status->value]) }}</a>
                                </td>
                            @endforeach
                            <td>
                                <span class="{{ $stackedLabel }}">{{ __('inventory.overview.total') }}</span>
                                <a class="{{ $numberLink }}" href="{{ route('inventory.assets.index', ['city' => $city['id']]) }}" wire:navigate>{{ number_format($city['total']) }}</a>
                            </td>
                        </tr>
                    @endforeach
                </x-ui.data-table>
            @endif
        </x-ui.section>

        @if ($overview['groups'] !== [])
            <x-ui.section :title="__('inventory.overview.groups.title')" key="inventory-groups">
                <x-ui.data-table :caption="__('inventory.overview.groups.title')">
                    <x-slot:head>
                        <th>{{ __('inventory.assets.filters.category_group') }}</th>
                        @foreach ($statuses as $status)
                            <th>{{ $status->label() }}</th>
                        @endforeach
                        <th>{{ __('inventory.overview.total') }}</th>
                    </x-slot:head>

                    @foreach ($overview['groups'] as $group)
                        <tr wire:key="overview-group-{{ $group['group'] }}" data-test="overview-group-{{ $group['group'] }}">
                            <td class="font-semibold">
                                <a class="hover:underline" href="{{ route('inventory.assets.index', ['group' => $group['group']]) }}" wire:navigate>{{ $group['label'] }}</a>
                            </td>
                            @foreach ($statuses as $status)
                                <td>
                                    <span class="{{ $stackedLabel }}">{{ $status->label() }}</span>
                                    <a class="{{ $numberLink }} {{ $group['counts'][$status->value] > 0 ? '' : $muted }}" href="{{ route('inventory.assets.index', ['group' => $group['group'], 'status' => $status->value]) }}" wire:navigate>{{ number_format($group['counts'][$status->value]) }}</a>
                                </td>
                            @endforeach
                            <td>
                                <span class="{{ $stackedLabel }}">{{ __('inventory.overview.total') }}</span>
                                <a class="{{ $numberLink }}" href="{{ route('inventory.assets.index', ['group' => $group['group']]) }}" wire:navigate>{{ number_format($group['total']) }}</a>
                            </td>
                        </tr>
                    @endforeach
                </x-ui.data-table>
            </x-ui.section>
        @endif
    </div>
</x-desk.register>
