{{-- One page's row in the sidebar (components/desk/side-nav), in an area or in the Settings menu: icon, name, count, and its star or "+". --}}
@php
    $isHome = $item['route'] === 'dashboard';
    $count = $isHome ? $waiting : $countOf($item);
    $current = $isCurrent($item['route']);
@endphp
<li class="group/item relative w-full">
    <a
        href="{{ route($item['route']) }}"
        wire:navigate
        @class([$link, $current ? $linkOn : $linkOff, 'pe-10' => ! $isMine || $onDesk])
        @if ($current) aria-current="page" @endif
        title="{{ $item['label'] }}"
        data-label="{{ $item['label'] }}"
        data-side-link="{{ $item['route'] }}"
        @if ($item['module'] !== null) data-side-module="{{ implode(',', $modulesOf($item)) }}" @endif
        data-desk-route="{{ $item['route'] }}"
    >
        <span class="flex size-5 shrink-0 items-center justify-center"><flux:icon :name="$item['hero']" variant="outline" class="size-4" /></span>
        <span class="nav-fade ms-2 flex-1 whitespace-nowrap text-start text-body">{{ $item['label'] }}</span>
        @if ($count > 0)
            <span class="nav-badge side-count" @if ($isHome) aria-label="{{ trans_choice('navigation.waiting_count', $count, ['count' => $count]) }}" @endif data-side-badge>{{ $badge($count) }}</span>
        @endif
    </a>
    @if ($onDesk && $item['route'] !== 'dashboard')
        <x-desk.side-add :route="$item['route']" :label="$item['label']" />
    @elseif (! $isMine)
        <button
            type="button"
            class="nav-star absolute end-0 top-1/2 z-10 grid size-9 -translate-y-1/2 place-items-center rounded-control text-ink-3 hover:text-ink focus-visible:outline-2 focus-visible:outline-focus"
            x-on:click.prevent.stop="pin(@js($item['route']))"
            x-bind:class="{ 'text-ink': pins.includes(@js($item['route'])) }"
            x-bind:aria-pressed="pins.includes(@js($item['route'])).toString()"
            x-bind:aria-label="pins.includes(@js($item['route'])) ? @js(__('navigation.unpin_page', ['page' => $item['label']])) : @js(__('navigation.pin_page', ['page' => $item['label']]))"
            data-side-pin="{{ $item['route'] }}"
        >{!! $starIcon !!}</button>
    @endif
</li>
