{{--
    The SIM register's table. Included by ⚡index.blade.php; reads $lines (the
    paginator) and $hasFilters. Every line shown is one the viewer manages, so
    each row has the pencil that opens the line modal.
--}}
@php
    $muted = 'text-secondary-medium dark:text-ink-muted';
    // Shown only while the rows are stacked (phones), where the table head is hidden.
    $stackedLabel = '@3xl:hidden me-1 text-xs '.$muted;
@endphp

@if ($lines->isEmpty())
    @if ($hasFilters)
        <x-center-empty-state variant="filtered" icon="magnifying-glass" :title="__('inventory.sims.no_matches')" :description="__('common.change_the_search_or_filters_and_try_again')">
            <x-slot:action>
                <x-button variant="primary" icon="arrow-path" wire:click="clearFilters">{{ __('common.reset_filters') }}</x-button>
            </x-slot:action>
        </x-center-empty-state>
    @else
        <x-center-empty-state icon="inbox" :title="__('inventory.sims.empty.heading')" :description="__('inventory.sims.empty.body')" />
    @endif
@else
    <x-ui.data-table loading-target="search,status,operator,plan,holder,city,gotoPage,nextPage,previousPage,clearFilters" :caption="__('inventory.sims.title')">
        <x-slot:head>
            <th>{{ __('inventory.sims.columns.number') }}</th>
            <th>{{ __('inventory.sims.columns.operator') }}</th>
            <th>{{ __('inventory.sims.columns.account_name') }}</th>
            <th>{{ __('inventory.sims.columns.status') }}</th>
            <th>{{ __('inventory.sims.columns.plan') }}</th>
            <th>{{ __('inventory.sims.columns.holder') }}</th>
            <th>{{ __('inventory.sims.columns.location') }}</th>
            <th>{{ __('inventory.sims.columns.credit_limit') }}</th>
            <th>{{ __('inventory.sims.columns.balance') }}</th>
            <th><span class="sr-only">{{ __('common.actions') }}</span></th>
        </x-slot:head>

        @foreach ($lines as $line)
            @php
                $holderName = $line->holderName();
            @endphp
            <tr wire:key="sim-line-{{ $line->id }}" data-sim-line="{{ $line->id }}">
                <td><span class="inline-block whitespace-nowrap font-semibold tabular-nums" dir="ltr">{{ $line->number }}</span></td>
                <td>{{ __('inventory.sims.operators.'.$line->operator) }}</td>
                <td @class(['@max-3xl:hidden' => $line->account_name === null])>
                    @if ($line->account_name !== null)
                        <span dir="auto">{{ $line->account_name }}</span>
                    @else
                        <span class="{{ $muted }}">—</span>
                    @endif
                </td>
                <td><x-inventory::sim-status-badge :status="$line->status" /></td>
                <td @class(['@max-3xl:hidden' => $line->plan === null])>
                    @if ($line->plan !== null)
                        <span class="{{ $stackedLabel }}">{{ __('inventory.sims.columns.plan') }}</span>
                        <span dir="auto" class="whitespace-nowrap">{{ $line->plan->name }}</span>
                    @else
                        <span class="{{ $muted }}">—</span>
                    @endif
                </td>
                <td dir="auto" @class(['@max-3xl:hidden' => $holderName === null])>
                    @if ($holderName !== null)
                        <span class="{{ $stackedLabel }}">{{ __('inventory.sims.columns.holder') }}</span>
                        {{ $holderName }}
                    @else
                        <span class="{{ $muted }}">—</span>
                    @endif
                </td>
                <td @class(['@max-3xl:hidden' => $line->city === null])>
                    @if ($line->city !== null)
                        <span class="block" dir="auto">{{ $line->city->name }}</span>
                        @if ($line->center !== null)
                            <span class="block text-xs {{ $muted }}" dir="auto">{{ $line->center->name }}</span>
                        @endif
                    @else
                        <span class="{{ $muted }}">—</span>
                    @endif
                </td>
                <td @class(['@max-3xl:hidden' => $line->credit_limit === null])>
                    @if ($line->credit_limit !== null)
                        <span class="{{ $stackedLabel }}">{{ __('inventory.sims.columns.credit_limit') }}</span>
                        <span class="tabular-nums" dir="ltr">{{ number_format((float) $line->credit_limit, 2) }}</span>
                    @else
                        <span class="{{ $muted }}">—</span>
                    @endif
                </td>
                <td @class(['@max-3xl:hidden' => $line->balance === null])>
                    @if ($line->balance !== null)
                        <span class="{{ $stackedLabel }}">{{ __('inventory.sims.columns.balance') }}</span>
                        <span class="tabular-nums" dir="ltr">{{ number_format((float) $line->balance, 2) }}</span>
                    @else
                        <span class="{{ $muted }}">—</span>
                    @endif
                </td>
                <td>
                    <span class="flex items-center justify-end gap-1">
                        <x-button variant="ghost" size="sm" icon="pencil-square" wire:click="openEdit({{ $line->id }})" :aria-label="__('inventory.sims.edit', ['number' => $line->number])" data-test="edit-line" />
                    </span>
                </td>
            </tr>
        @endforeach
    </x-ui.data-table>

    <x-ui.pager class="mt-3" :paginator="$lines" scroll-to="#inventory-sims-heading" />
@endif
