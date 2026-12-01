@php
    $user = auth()->user();
    $destinations = app(\App\Support\Desk\Destinations::class);
    $current = $destinations->currentFor($user, request()->route()?->getName() ?? '')['route'] ?? null;
    $shortcuts = $destinations->phoneShortcutsFor($user);
@endphp

{{--
    The phone's bottom bar (under 640px, decision D5): up to four shortcuts (Destinations::PhoneShortcuts,
    filtered by what the viewer may open) and "More", which lays the full sidebar over the page.
    Above 640px it is hidden and the sidebar and top bar are unchanged.
--}}
<nav class="dk-phonebar dk-scope" aria-label="{{ __('navigation.phone_bar') }}" data-phone-bar>
    @foreach ($shortcuts as $item)
        <a href="{{ route($item['route']) }}" wire:navigate @class(['dk-phonebar-a', 'dk-on' => $item['route'] === $current]) @if ($item['route'] === $current) aria-current="page" @endif data-phone-link="{{ $item['route'] }}">
            <flux:icon :name="$item['hero']" variant="outline" class="dk-phonebar-ic" />
            <span class="dk-phonebar-l">{{ $item['label'] }}</span>
        </a>
    @endforeach
    <a href="#" role="button" class="dk-phonebar-a" x-data x-on:click.prevent="window.hcSideNavOpenMobile?.()" aria-haspopup="dialog" data-phone-more>
        <flux:icon.bars-3 variant="outline" class="dk-phonebar-ic" />
        <span class="dk-phonebar-l">{{ __('navigation.phone_more') }}</span>
    </a>
</nav>
