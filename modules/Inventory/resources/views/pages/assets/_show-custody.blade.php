{{--
    The asset show page's Custody tab: who holds the asset now (with "Confirm
    receipt" on an open custody for whoever CustodyPolicy allows), then every
    hand-over, newest first. Included by ⚡show.blade.php with $record and
    $holder. The history comes from the page's custodyHistory computed
    (CustodyHistory), in a fixed number of queries.
--}}
@use('Illuminate\Support\Carbon')
@use('Modules\Inventory\Support\CustodyHistory')

@php
    $history = $this->custodyHistory;
    $custodies = $history['custodies'];
    $users = $history['users'];
    $open = $record->openCustody;
    $muted = 'text-secondary-medium dark:text-ink-muted';
    $byLine = fn (?\DateTimeInterface $at, ?int $userId): string => __('inventory.custody.history.by', [
        'date' => $at === null ? '' : Carbon::instance($at)->translatedFormat(__('formats.datetime')),
        'name' => $userId === null ? '—' : ($users[$userId] ?? '—'),
    ]);
@endphp

<div class="flex flex-col gap-4" data-test="asset-custody">
    <x-card :title="__('inventory.assets.show.custody.holder')">
        <dl class="grid gap-3 @2xl/show:grid-cols-2">
            <div class="flex flex-col gap-0.5">
                <dt class="type-label">{{ __('inventory.assets.show.custody.holder_type') }}</dt>
                <dd>{{ $record->holder_type->label() }}</dd>
            </div>
            <div class="flex flex-col gap-0.5">
                <dt class="type-label">{{ __('inventory.assets.columns.holder') }}</dt>
                <dd dir="auto">{{ $holder !== '' ? $holder : '—' }}</dd>
            </div>
        </dl>

        @if ($open !== null && ! $open->isAcknowledged())
            <div class="mt-4 flex flex-wrap items-center gap-3" data-test="custody-awaiting">
                <p class="text-sm {{ $muted }}">{{ __('inventory.custody.history.awaiting') }}</p>
                @can('acknowledge', $open)
                    <x-button variant="primary" size="sm" icon="check" :reveal="false" wire:click="acknowledgeReceipt" data-test="confirm-receipt">{{ __('inventory.custody.confirm_receipt') }}</x-button>
                @endcan
            </div>
        @endif

        @error('acknowledge')
            <p class="mt-2 text-sm font-medium text-status-critical" role="alert">{{ $message }}</p>
        @enderror
    </x-card>

    @if ($custodies->isEmpty())
        <x-center-empty-state icon="clock" :title="__('inventory.assets.show.custody.empty_title')" :description="__('inventory.assets.show.custody.empty_body')" data-test="custody-empty" />
    @else
        <x-card flush :title="__('inventory.custody.history.title')" :count="$custodies->count()">
            <ol class="divide-y divide-panel-border" data-test="custody-history">
                @foreach ($custodies as $custody)
                    <li class="flex flex-col gap-3 p-4" wire:key="custody-{{ $custody->id }}" data-test="custody-entry">
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="font-semibold" dir="auto">{{ CustodyHistory::holderName($custody) ?: '—' }}</span>
                            <x-ui.tone-badge tone="neutral">{{ $custody->holder_type->label() }}</x-ui.tone-badge>
                            @if ($custody->isOpen())
                                <x-ui.tone-badge tone="active" data-test="custody-open">{{ __('inventory.custody.history.open') }}</x-ui.tone-badge>
                            @else
                                <x-ui.tone-badge tone="good">{{ __('inventory.custody.history.returned') }}</x-ui.tone-badge>
                            @endif
                        </div>

                        <dl class="grid gap-3 text-sm @2xl/show:grid-cols-2">
                            <div class="flex flex-col gap-0.5">
                                <dt class="type-label">{{ __('inventory.custody.history.handed_over') }}</dt>
                                <dd dir="auto">{{ $byLine($custody->handed_at, $custody->handed_by) }}</dd>
                            </div>
                            <div class="flex flex-col gap-0.5">
                                <dt class="type-label">{{ __('inventory.custody.history.condition_out') }}</dt>
                                <dd>{{ $custody->condition_out->label() }}</dd>
                            </div>
                            <div class="flex flex-col gap-0.5">
                                <dt class="type-label">{{ __('inventory.custody.history.confirmed') }}</dt>
                                <dd dir="auto">{{ $custody->isAcknowledged() ? $byLine($custody->acknowledged_at, $custody->acknowledged_by) : __('inventory.custody.history.not_confirmed') }}</dd>
                            </div>
                            @if (! $custody->isOpen())
                                <div class="flex flex-col gap-0.5">
                                    <dt class="type-label">{{ __('inventory.custody.history.returned_at') }}</dt>
                                    <dd dir="auto">{{ $byLine($custody->returned_at, $custody->received_by) }}</dd>
                                </div>
                                <div class="flex flex-col gap-0.5">
                                    <dt class="type-label">{{ __('inventory.custody.history.condition_in') }}</dt>
                                    <dd>{{ $custody->condition_in?->label() ?? '—' }}</dd>
                                </div>
                            @endif
                            @if ($custody->notes !== null && $custody->notes !== '')
                                <div class="flex flex-col gap-0.5 @2xl/show:col-span-2">
                                    <dt class="type-label">{{ __('inventory.custody.history.notes') }}</dt>
                                    {{-- One <bdi> per line: the hand-over and return notes can be in different languages, and each keeps its own direction while the block stays aligned with the page. --}}
                                    <dd>
                                        @foreach (preg_split('/\R/u', $custody->notes) as $line)
                                            <bdi>{{ $line }}</bdi>@if (! $loop->last)<br>@endif
                                        @endforeach
                                    </dd>
                                </div>
                            @endif
                        </dl>
                    </li>
                @endforeach
            </ol>
        </x-card>
    @endif
</div>
