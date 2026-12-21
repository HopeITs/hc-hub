<?php

use App\Livewire\Concerns\Desk\IsDeskPanel;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Modules\Inventory\Support\Desk\InventoryQueues;

/**
 * The Inventory Desk panel (I17, Modules\Inventory\Support\Desk\InventoryPanels):
 * the register by status and the queues for someone with city or all scope,
 * a "my equipment" summary for an employee who only holds equipment, and
 * nothing for a person who no longer holds a view right. Every figure comes
 * from InventoryQueues, read once for the request; nothing is public state.
 */
new class extends Component {
    use IsDeskPanel;

    #[Locked]
    public string $card = 'inventory-overview';

    /**
     * @return array{viewable: bool, operator: bool, statuses: array<string, int>, queues: array<string, int>, mine: array{held: int, pending: int}|null}
     */
    #[Computed]
    public function overview(): array
    {
        return app(InventoryQueues::class)->overview(auth()->user());
    }
};
?>

@php
    $overview = $this->overview;
    $queues = [
        'transfers' => ['route' => 'inventory.transfers.index', 'label' => __('inventory.hub.panel.queues.transfers')],
        'disposals' => ['route' => 'inventory.disposals.index', 'label' => __('inventory.hub.panel.queues.disposals')],
        'audits' => ['route' => 'inventory.audits.index', 'label' => __('inventory.hub.panel.queues.audits')],
    ];
    $tones = ['in_use' => 'active', 'in_stock' => 'good', 'broken' => 'warn', 'missing' => 'critical', 'disposed' => 'neutral', 'sold' => 'neutral'];
    $mine = $overview['mine'];
    $mineRow = $mine !== null && ($overview['operator'] ? $mine['pending'] > 0 : true);
@endphp

<x-desk.panel :empty="! $overview['viewable']"
    :id="$card"
    :title="__('inventory.hub.panel.title')"
    :tagline="__('inventory.hub.panel.tagline')"
    :register="$overview['viewable'] ? 'inventory.overview' : null"
    :filterable="false"
    :size="$size"
    :cols="$gridCols"
    :height="$gridRows"
    :index="$index"
    :total="$total"
    class="dk-pagecard"
    data-inventory-panel
>
    @if (! $overview['viewable'])
        <p class="dk-pempty">{{ __('inventory.hub.panel.locked') }}</p>
    @else
        <div class="dk-card" data-card-body>
            @if ($overview['operator'])
                <dl class="dk-card-figs" data-card-figures>
                    @foreach ($overview['statuses'] as $status => $total)
                        <div class="dk-card-fig" data-tone="{{ $tones[$status] ?? 'neutral' }}">
                            <dt>{{ \Modules\Inventory\Enums\AssetStatus::from($status)->label() }}</dt>
                            <dd class="dk-num" data-test="inventory-status-{{ $status }}">{{ $total }}</dd>
                        </div>
                    @endforeach
                </dl>
            @elseif ($mine !== null)
                <dl class="dk-card-figs" data-card-figures>
                    <div class="dk-card-fig" data-tone="active">
                        <dt>{{ __('inventory.hub.panel.mine.held') }}</dt>
                        <dd class="dk-num" data-test="inventory-mine-held">{{ $mine['held'] }}</dd>
                    </div>
                    <div class="dk-card-fig" data-tone="{{ $mine['pending'] > 0 ? 'warn' : 'neutral' }}">
                        <dt>{{ __('inventory.hub.panel.mine.pending') }}</dt>
                        <dd class="dk-num" data-test="inventory-mine-pending">{{ $mine['pending'] }}</dd>
                    </div>
                </dl>
            @endif

            <ul class="dk-card-rows" data-card-rows data-layout="list">
                @foreach ($overview['queues'] as $queue => $total)
                    <li wire:key="{{ $card }}-{{ $queue }}">
                        <a href="{{ route($queues[$queue]['route']) }}" wire:navigate class="dk-card-row" title="{{ $queues[$queue]['label'] }}" data-tone="{{ $total > 0 ? 'warn' : 'neutral' }}">
                            <span class="dk-card-t">{{ $queues[$queue]['label'] }}</span>
                            <span class="dk-card-e"><b class="dk-num" data-test="inventory-queue-{{ $queue }}">{{ $total }}</b></span>
                        </a>
                    </li>
                @endforeach

                @if ($mineRow)
                    <li wire:key="{{ $card }}-mine">
                        <a href="{{ route('inventory.mine') }}" wire:navigate class="dk-card-row" title="{{ __('inventory.hub.panel.mine.open') }}" data-tone="{{ $mine['pending'] > 0 ? 'warn' : 'neutral' }}">
                            @if ($overview['operator'])
                                <span class="dk-card-t">{{ __('inventory.hub.panel.mine.pending') }}</span>
                                <span class="dk-card-e"><b class="dk-num" data-test="inventory-mine-pending">{{ $mine['pending'] }}</b></span>
                            @else
                                <span class="dk-card-t">{{ __('inventory.hub.panel.mine.open') }}</span>
                            @endif
                        </a>
                    </li>
                @endif
            </ul>
        </div>
    @endif
</x-desk.panel>
