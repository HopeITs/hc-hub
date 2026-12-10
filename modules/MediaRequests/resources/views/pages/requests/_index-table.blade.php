{{--
    The my-requests table. Included by ⚡index.blade.php; reads $requests (the
    paginator) and $hasFilters.
--}}
@use('Modules\MediaRequests\Support\MediaCatalog')
@use('Modules\MediaRequests\Support\MediaLists')

@php
    $catalog = app(MediaCatalog::class);
    $lists = app(MediaLists::class);
    $muted = 'text-secondary-medium dark:text-ink-muted';
    $date = fn (?\DateTimeInterface $value): string => $value?->translatedFormat(__('formats.date')) ?? '—';
    // Phase 7 (UI_SWITCH_MEDIA): status, rush and late on hc-hr's own <x-status> and <x-tag>.
    $hcLook = (bool) config('ui-switch.media');
@endphp

@if ($requests->isEmpty())
    <x-ui.empty-state icon="inbox" :heading="__('media_requests.empty.heading')" :body="$hasFilters ? __('common.change_the_search_or_filters_and_try_again') : __('media_requests.empty.body')">
        <x-slot:action>
            @if ($hasFilters)
                <x-ui.button tone="primary" icon="arrow-path" wire:click="clearFilters">{{ __('common.reset_filters') }}</x-ui.button>
            @else
                @can('create', \Modules\MediaRequests\Models\MediaRequest::class)
                    <x-ui.button tone="primary" icon="plus" :href="route('media-requests.create')" wire:navigate>{{ __('media_requests.actions.new') }}</x-ui.button>
                @endcan
            @endif
        </x-slot:action>
    </x-ui.empty-state>
@else
    <x-ui.data-table loading-target="search,stage,service,gotoPage,nextPage,previousPage,clearFilters" :caption="__('media_requests.title')">
        <x-slot:head>
            <th>{{ __('media_requests_lists.index.columns.request') }}</th>
            <th class="w-40">{{ __('media_requests_lists.index.columns.service') }}</th>
            <th class="w-52">{{ __('media_requests_lists.index.columns.status') }}</th>
            <th class="w-48">{{ __('media_requests_lists.index.columns.with') }}</th>
            <th class="w-36">{{ __('media_requests_lists.index.columns.needed_by') }}</th>
            <th class="w-16"><span class="sr-only">{{ __('common.actions') }}</span></th>
        </x-slot:head>

        @foreach ($requests as $request)
            @php
                $typeKey = 'media_requests.types.'.$request->type;
                $holder = $request->isOpen() ? $lists->holderName($request) : null;
            @endphp
            <tr wire:key="media-request-{{ $request->id }}" data-media-request="{{ $request->id }}">
                <td>
                    <span class="block min-w-0">
                        <span class="block truncate font-semibold" dir="auto">{{ $request->title }}</span>
                        <span class="block text-xs {{ $muted }}" dir="ltr">{{ $request->reference }}</span>
                    </span>
                    @if ($request->rush_reason && $request->isOpen())
                        @if ($hcLook)
                            <x-tag variant="rush" class="mt-1" :label="__('media_requests_lists.index.rush')" />
                        @else
                            <x-ui.chip tone="warn" icon="bolt" class="mt-1">{{ __('media_requests_lists.index.rush') }}</x-ui.chip>
                        @endif
                    @endif
                </td>
                <td>
                    {{ __('media_requests.services.'.$catalog->serviceKey($request->service)) }}
                    @if (! $request->isPack() && \Illuminate\Support\Facades\Lang::has($typeKey))
                        <span class="block text-xs {{ $muted }}">{{ __($typeKey) }}</span>
                    @endif
                </td>
                <td>
                    @if ($hcLook)
                        <span class="flex flex-wrap items-center gap-1">
                            <x-status :tone="$request->status->tone()" :label="$request->status->label($request->type)" data-test="request-status" />
                            @if ($lists->isLate($request))
                                <x-tag variant="late" :label="__('media_requests_lists.index.late')" />
                            @endif
                        </span>
                    @else
                        <x-ui.chip :tone="$lists->chipTone($request->status)" data-test="request-status">{{ $request->status->label($request->type) }}</x-ui.chip>
                        @if ($lists->isLate($request))
                            <x-ui.chip tone="critical" icon="clock" class="mreq-late ms-1">{{ __('media_requests_lists.index.late') }}</x-ui.chip>
                        @endif
                    @endif
                </td>
                <td>
                    @if ($holder !== null)
                        <span dir="auto">{{ $holder }}</span>
                    @else
                        <span class="{{ $muted }}">—</span>
                    @endif
                </td>
                <td>{{ $date($request->needed_by) }}</td>
                <td>
                    <span class="flex items-center justify-end gap-1">
                        <x-ui.button tone="ghost" size="sm" icon="eye" :href="route('media-requests.show', $request)" wire:navigate :aria-label="__('common.view_name', ['name' => $request->title])" />
                    </span>
                </td>
            </tr>
        @endforeach
    </x-ui.data-table>

    <x-ui.pager class="mt-3" :paginator="$requests" scroll-to="#media-requests-heading" />
@endif
