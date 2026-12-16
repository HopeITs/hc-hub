{{--
    My leaves' requests, drawn as hc-hr's MyLeaveRequestTable (livewire-tables
    with hc-hr's published views): the bar (search all columns, refresh,
    columns, rows per page), sortable headers with a filter row, one row per
    request, phone cards below md and the pager. A pending row opens the form,
    any other its details. Reads the page's $requests, $columns and filters.
--}}
@php
    use Modules\Hr\Enums\LeaveRequestStatus;

    $pricing = app(\Modules\Hr\Support\Leave\LeaveRequestPricing::class);
    $labels = [
        'type' => __('hr_leave.my.leave_type'),
        'unit' => __('hr_leave.my.unit.column'),
        'duration' => __('hr_leave.my.duration'),
        'status' => __('hr_leave.my.status'),
        'start' => __('hr_leave.my.table.start'),
        'end' => __('hr_leave.my.table.end'),
        'seen' => __('hr_leave.my.table.seen'),
        'actions' => __('hr_leave.my.table.actions'),
    ];
    $sortable = ['type', 'unit', 'start', 'end'];
    $shown = array_values(array_intersect($this::COLUMNS, $columns));
    $loadingTargets = 'globalSearch,search,perPage,sort,setActiveTab,gotoPage,previousPage,nextPage,setPage';
    $selectClass = 'h-8 min-w-full me-auto rounded-inset border border-neutral-200 bg-white px-2 py-1 font-normal text-black shadow-e1 outline-hidden transition ease-in-out focus:border-secondary-medium';
    $barButton = 'relative flex h-full items-center gap-1 rounded-control border border-neutral-200 bg-white px-3 py-2 text-body text-neutral-800 shadow-e1 transition ease-in-out hover:text-neutral-500 focus:border-secondary-medium active:bg-neutral-100 active:text-neutral-800';
    $date = fn (\Modules\Hr\Models\LeaveRequest $leave, ?\Carbon\CarbonInterface $at): string => $at === null ? '-' : ($leave->type === 'hour' ? $at->format('H:i d-m-Y') : $at->format('d-m-Y'));
    $duration = function (\Modules\Hr\Models\LeaveRequest $leave) use ($pricing): string {
        $contract = $leave->leaveBalance?->contract;

        return \Modules\Hr\Support\Leave\LeaveFormat::duration($leave, $contract === null ? null : $pricing->hoursPerDayFor($contract), 'hr_leave.my.units');
    };
    $rowClick = fn (\Modules\Hr\Models\LeaveRequest $leave): string => $leave->status === LeaveRequestStatus::Pending->value && auth()->user()->can('update', $leave)
        ? 'openEditForm('.$leave->id.')'
        : 'openDetails('.$leave->id.')';
@endphp

<div class="relative flex flex-col gap-3" data-my-leave-requests>
    {{-- The bar --}}
    <div class="flex flex-col gap-3">
        <div class="flex flex-col gap-3 lg:flex-row lg:items-start">
            <div class="flex gap-3">
                <input type="search" wire:model.live.debounce.500ms="globalSearch" placeholder="{{ __('hr_leave.my.table.search') }}" aria-label="{{ __('hr_leave.my.table.search') }}" data-leave-search
                    class="w-full rounded-control border border-neutral-200 bg-white px-3 py-2 text-base text-ink shadow-e1 outline-hidden transition ease-in-out focus:border-secondary-medium md:w-64">
            </div>
            <div class="w-full items-center justify-center border-y border-transparent" wire:loading.flex wire:target="{{ $loadingTargets }}">
                <span class="my-2 inline-block rounded-full border-4 border-primary border-e-transparent p-2 motion-safe:animate-spin"></span>
            </div>
            <div class="ms-auto flex flex-wrap items-center gap-2 sm:gap-3">
                <button type="button" class="{{ $barButton }}" title="{{ __('hr_leave.my.table.refresh') }}" aria-label="{{ __('hr_leave.my.table.refresh') }}" wire:click="$refresh" data-leave-refresh>
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" class="size-6" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M16.023 9.348h4.992v-.001M2.985 19.644v-4.992m0 0h4.992m-4.993 0 3.181 3.183a8.25 8.25 0 0 0 13.803-3.7M4.031 9.865a8.25 8.25 0 0 1 13.803-3.7l3.181 3.182m0-4.991v4.99" /></svg>
                </button>

                <div class="md:relative" x-data="{ show: false }">
                    <button type="button" class="{{ $barButton }}" title="{{ __('hr_leave.my.table.columns') }}" aria-label="{{ __('hr_leave.my.table.columns') }}" x-on:click="show = ! show" x-bind:aria-expanded="show.toString()" data-leave-columns>
                        <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" class="size-6" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M9 4.5v15m6-15v15m-10.875 0h15.75c.621 0 1.125-.504 1.125-1.125V5.625c0-.621-.504-1.125-1.125-1.125H4.125C3.504 4.5 3 5.004 3 5.625v12.75c0 .621.504 1.125 1.125 1.125z" /></svg>
                    </button>
                    <div class="absolute end-0 z-10 mt-2 max-h-56 w-full overflow-y-auto rounded-sm border border-neutral-200 bg-white text-black shadow-xl md:w-56" x-show="show" x-on:click.outside="show = false" x-cloak>
                        <span class="flex gap-2 border-b border-neutral-200 bg-neutral-50 px-3 py-2 text-small font-bold uppercase text-neutral-500">
                            <span class="me-auto">{{ __('hr_leave.my.table.columns') }}</span>
                            <a href="#" class="text-primary" wire:click.prevent="selectAllColumns(true)">{{ __('hr_leave.my.table.all') }}</a>
                            <a href="#" class="text-primary" wire:click.prevent="selectAllColumns(false)">{{ __('hr_leave.my.table.none') }}</a>
                        </span>
                        @foreach ($labels as $code => $label)
                            <label class="flex cursor-pointer items-center gap-2 px-3 py-1" wire:key="column-{{ $code }}">
                                <input type="checkbox" class="size-4 rounded border-secondary-medium text-secondary-medium!" value="{{ $code }}" wire:model.live="columns">
                                <span class="truncate" title="{{ $label }}">{{ $label }}</span>
                            </label>
                        @endforeach
                    </div>
                </div>

                <div class="w-24">
                    <select wire:model.live="perPage" aria-label="{{ __('hr_leave.my.table.per_page') }}" class="h-[42px] w-full rounded-control border border-neutral-200 bg-white px-3 text-body text-ink shadow-e1" data-leave-per-page>
                        @foreach ($this::PER_PAGE as $size)
                            <option value="{{ $size }}" wire:key="per-page-{{ $size }}">{{ $size }}</option>
                        @endforeach
                    </select>
                </div>
            </div>
        </div>
    </div>

    {{-- Phones: the header's filters, folded (the header row is not shown below md). --}}
    <div class="md:hidden" x-data="{ filtersOpen: false }">
        <button type="button" x-on:click="filtersOpen = ! filtersOpen" x-bind:aria-expanded="filtersOpen.toString()" aria-controls="my-leave-phone-filters"
            class="inline-flex min-h-11 w-full items-center justify-between rounded-control border-[1.5px] border-line bg-field px-4 text-small font-semibold text-ink hover:border-ink-2">
            <span>{{ __('hr_leave.my.table.filters') }}</span>
            <svg class="size-5 transition-transform motion-reduce:transition-none" x-bind:class="filtersOpen && 'rotate-180'" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m19.5 8.25-7.5 7.5-7.5-7.5" /></svg>
        </button>
        <div id="my-leave-phone-filters" x-show="filtersOpen" x-cloak class="mt-2 flex flex-col gap-2">
            @foreach (['type', 'unit'] as $code)
                <div wire:key="phone-filter-{{ $code }}" class="rounded-surface border border-line-soft bg-card">
                    <span class="block px-3 pt-2 text-th font-bold text-ink-2">{{ $labels[$code] }}</span>
                    @include('hr::pages.leave._my-requests-filter', ['code' => $code])
                </div>
            @endforeach
        </div>
    </div>

    {{-- Phones: a list of cards instead of a table (nothing scrolls sideways). --}}
    <div class="md:hidden" wire:loading.class="opacity-60" wire:target="{{ $loadingTargets }}">
        @if ($requests->isNotEmpty())
            <ul class="flex flex-col gap-3">
                @foreach ($requests as $leave)
                    <li wire:key="card-{{ $leave->id }}" class="min-w-0 break-words rounded-surface border border-line-soft bg-white p-4 shadow-e1">
                        <div class="flex min-w-0 flex-col gap-2" data-card="{{ $leave->id }}">
                            <button type="button" wire:click="{{ $rowClick($leave) }}" aria-haspopup="dialog" class="block min-h-11 w-full min-w-0 text-start">
                                <span class="block break-words font-semibold text-ink"><bdi>{{ $leave->leaveBalance?->leaveType?->name ?? __('hr_leave.my.na') }}</bdi></span>
                                <span class="block text-small text-ink-2"><bdi dir="ltr">{{ $date($leave, $leave->start_at) }}</bdi> {{ __('hr_leave.my.range') }} <bdi dir="ltr">{{ $date($leave, $leave->end_at) }}</bdi> · {{ $duration($leave) }}</span>
                            </button>
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <span class="flex min-w-0 flex-wrap items-center gap-2">
                                    @include('hr::pages.leave._my-request-status', ['leave' => $leave])
                                    @if ($leave->hr_approved)
                                        <span class="text-small text-ink-2">{{ __('hr_leave.my.table.seen') }}</span>
                                    @endif
                                </span>
                                <span class="ms-auto flex shrink-0 items-center gap-1">@include('hr::pages.leave._my-request-actions', ['leave' => $leave])</span>
                            </div>
                        </div>
                    </li>
                @endforeach
            </ul>
        @else
            <div class="rounded-surface border border-line-soft bg-white p-4">
                @include('hr::pages.leave._my-requests-empty')
            </div>
        @endif
    </div>

    <div tabindex="0" class="hidden overflow-x-auto overscroll-x-none rounded-surface border border-line-soft bg-card shadow-e1 md:block" wire:loading.class="opacity-60" wire:target="{{ $loadingTargets }}">
        <table class="relative w-full text-table">
            <caption class="sr-only">{{ __('hr_leave.titles.mine') }}</caption>
            <thead class="border-b border-line-soft">
                <tr class="group">
                    @foreach ($shown as $code)
                        <th scope="col" wire:key="head-{{ $code }}" class="bg-soft p-0 text-start text-ink-2">
                            @if (in_array($code, $sortable, true))
                                <a href="#" class="flex items-center gap-1 whitespace-nowrap px-3 py-2.5 text-th font-bold text-ink-2 hover:text-ink" wire:click.prevent="sort('{{ $code }}')" data-leave-sort="{{ $code }}">
                                    <span>{{ $labels[$code] }}</span>
                                    @if ($sortColumn === $code && $sortDirection === 'asc')
                                        <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" class="size-4" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M4.5 15.75l7.5-7.5 7.5 7.5" /></svg>
                                    @elseif ($sortColumn === $code)
                                        <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" class="size-4" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M19.5 8.25l-7.5 7.5-7.5-7.5" /></svg>
                                    @else
                                        <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" class="size-4 opacity-50" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M8.25 15 12 18.75 15.75 15m-7.5-6L12 5.25 15.75 9" /></svg>
                                    @endif
                                </a>
                            @else
                                <span class="flex whitespace-nowrap px-3 py-2.5 text-th font-bold text-ink-2">{{ $labels[$code] }}</span>
                            @endif
                        </th>
                    @endforeach
                </tr>
                <tr class="group">
                    @foreach ($shown as $code)
                        <th scope="col" wire:key="filter-{{ $code }}" class="bg-soft p-0 text-start text-ink-2">
                            @if (in_array($code, ['type', 'unit'], true))
                                @include('hr::pages.leave._my-requests-filter', ['code' => $code])
                            @endif
                        </th>
                    @endforeach
                </tr>
            </thead>
            <tbody>
                @forelse ($requests as $leave)
                    <tr class="group" wire:key="row-{{ $leave->id }}" data-leave-request="{{ $leave->id }}">
                        @foreach ($shown as $code)
                            <td wire:key="cell-{{ $leave->id }}-{{ $code }}" data-label="{{ $labels[$code] }}"
                                @class(['group/column relative border-t border-line-soft bg-card p-0 group-hover:bg-hover', 'cursor-pointer select-none' => $code !== 'actions'])
                                @if ($code !== 'actions') wire:click="{{ $rowClick($leave) }}" @endif>
                                @switch($code)
                                    @case('type')
                                        <div class="truncate px-3 py-3 text-table tabular-nums text-ink">{{ $leave->leaveBalance?->leaveType?->name }}</div>
                                        @break
                                    @case('unit')
                                        <div class="truncate px-3 py-3 text-table tabular-nums text-ink">{{ __('hr_leave.my.unit.'.($leave->type === 'hour' ? 'hour' : 'day')) }}</div>
                                        @break
                                    @case('duration')
                                        <div class="truncate px-3 py-3 text-table tabular-nums text-ink">{{ $duration($leave) }}</div>
                                        @break
                                    @case('status')
                                        <div class="truncate px-3 py-3 text-table tabular-nums text-ink">@include('hr::pages.leave._my-request-status', ['leave' => $leave])</div>
                                        @break
                                    @case('start')
                                        <div class="truncate px-3 py-3 text-table tabular-nums text-ink"><bdi dir="ltr">{{ $date($leave, $leave->start_at) }}</bdi></div>
                                        @break
                                    @case('end')
                                        <div class="truncate px-3 py-3 text-table tabular-nums text-ink"><bdi dir="ltr">{{ $date($leave, $leave->end_at) }}</bdi></div>
                                        @break
                                    @case('seen')
                                        {{-- Yes / no as an icon and a word (sr-only), not a coloured dot. --}}
                                        <div class="flex justify-center px-3 py-2 text-ink" data-leave-seen="{{ $leave->hr_approved ? 'yes' : 'no' }}">
                                            @if ($leave->hr_approved)
                                                <x-ic name="check" class="size-4" /><span class="sr-only">{{ __('hr_leave.my.table.yes') }}</span>
                                            @else
                                                <x-ic name="minus" class="size-4 text-ink-2" /><span class="sr-only">{{ __('hr_leave.my.table.no') }}</span>
                                            @endif
                                        </div>
                                        @break
                                    @default
                                        <div class="truncate px-3 py-3 text-table tabular-nums text-ink">@include('hr::pages.leave._my-request-actions', ['leave' => $leave])</div>
                                @endswitch
                            </td>
                        @endforeach
                    </tr>
                @empty
                    <tr class="group">
                        <td class="p-0" colspan="{{ max(1, count($shown)) }}">
                            <div class="sticky start-0 w-[min(100%,100vw)] bg-card p-4">@include('hr::pages.leave._my-requests-empty')</div>
                        </td>
                    </tr>
                @endforelse
            </tbody>
            <tfoot class="border-t border-line-soft">
                <tr class="group">
                    @foreach ($shown as $code)
                        <th scope="col" wire:key="foot-{{ $code }}" class="bg-soft p-0 text-start text-ink-2"></th>
                    @endforeach
                </tr>
            </tfoot>
        </table>
    </div>

    @if ($requests->hasPages())
        <x-ui.pager :paginator="$requests" scroll-to="#hr-my-leaves-heading" />
    @endif
</div>
