@php
    $user = auth()->user();
    $destinations = app(\App\Support\Desk\Destinations::class);
    $current = $destinations->currentFor($user, request()->route()?->getName() ?? '')['route'] ?? null;
    $shortcuts = $destinations->phoneShortcutsFor($user);
    $newActions = array_values(app(\App\Support\Desk\Shortcuts::class)->actionsFor($user));
    $unread = (int) app(\App\Notifications\UnreadCounts::class)->for($user)['total'];
    $before = array_slice($shortcuts, 0, 2);
    $after = array_slice($shortcuts, 2, 2);
@endphp

{{--
    The phone's bottom bar (under 768px, task 7.8), as the old HR app's:

      [ place 1 ][ place 2 ]( + )[ place 3 ][ place 4 ]

    The four places are Destinations::phoneShortcutsFor (only what the viewer may open, the same check as the
    sidebar link). The raised + opens the New sheet: Shortcuts::actionsFor, only what the viewer may start;
    there is no + when they may start nothing. The whole menu is the top bar's menu button. Red marks the +, the
    current page and the unread count on Home. Grid columns follow the document direction, so the bar and the
    sheet mirror in Arabic. The bar sits behind dialogs (z 45 < 50) and steps aside while a field has focus
    (data-typing) and on pages with a sticky save bar (desk-shell.css). Above 768px it is hidden.
--}}
<nav class="dk-phonebar dk-scope" aria-label="{{ __('navigation.phone_bar') }}" data-phone-bar
     x-data="{
         typing: false,
         sheet: false,
         startY: null,
         isField: (el) => el?.matches?.('input:not([type=checkbox],[type=radio],[type=file],[type=button],[type=submit]), textarea, select, [contenteditable=true]'),
         close() { this.sheet = false; this.startY = null },
         swipeStart(event) { this.startY = event.touches[0].clientY },
         swipeEnd(event) { if (this.startY !== null && event.changedTouches[0].clientY - this.startY > 70) this.close(); this.startY = null },
     }"
     x-on:focusin.window="typing = ! sheet && isField($event.target)"
     x-on:focusout.window="typing = false"
     x-bind:data-typing="typing">
    @foreach ([$before, $after] as $side => $places)
        {{-- An empty place keeps the columns where they are when a viewer has fewer. --}}
        @for ($gap = count($places); $side === 0 && $gap < 2; $gap++)
            <span aria-hidden="true"></span>
        @endfor
        @foreach ($places as $item)
            @php
                $active = $item['route'] === $current;
                $showsCount = $item['route'] === 'dashboard' && $unread > 0;
            @endphp
            <a href="{{ route($item['route']) }}" wire:navigate @class(['dk-phonebar-a', 'dk-on' => $active]) @if ($active) aria-current="page" @endif data-phone-link="{{ $item['route'] }}">
                <span class="dk-phonebar-ico">
                    <flux:icon :name="$item['hero']" variant="outline" class="dk-phonebar-ic" />
                    @if ($showsCount)
                        <span class="dk-phonebar-badge" aria-hidden="true" data-phone-count>{{ $unread > 99 ? '99+' : $unread }}</span>
                    @endif
                </span>
                <span class="dk-phonebar-l">{{ $item['label'] }}</span>
                @if ($showsCount)
                    <span class="sr-only">{{ __('navigation.phone_unread', ['count' => $unread]) }}</span>
                @endif
            </a>
        @endforeach

        @if ($side === 0)
            @if ($newActions !== [])
                <span class="dk-phonebar-new">
                    <button type="button" class="dk-phonebar-plus" x-on:click="sheet = true" aria-haspopup="dialog" aria-controls="dk-phone-new" x-bind:aria-expanded="sheet.toString()" aria-label="{{ __('navigation.phone_new_label') }}" data-phone-new>
                        <x-desk.icon name="plus" />
                    </button>
                </span>
            @else
                <span aria-hidden="true"></span>
            @endif
        @endif
    @endforeach

    {{-- The New sheet: every "New ..." the viewer may start, for a thumb. --}}
    @if ($newActions !== [])
        <template x-teleport="body">
            <div x-show="sheet" x-cloak x-trap.inert.noscroll="sheet" x-on:keydown.escape.prevent.stop="close()" class="dk-phonesheet" data-phone-sheet-root>
                <div class="dk-phonesheet-scrim" x-on:click="close()" aria-hidden="true" x-show="sheet" x-transition.opacity></div>
                <div id="dk-phone-new" role="dialog" aria-modal="true" aria-labelledby="dk-phone-new-title" class="dk-phonesheet-card" data-phone-sheet
                     x-show="sheet"
                     x-transition:enter="dk-phonesheet-in" x-transition:enter-start="dk-phonesheet-from" x-transition:enter-end="dk-phonesheet-to"
                     x-transition:leave="dk-phonesheet-out" x-transition:leave-start="dk-phonesheet-to" x-transition:leave-end="dk-phonesheet-from">
                    <div class="dk-phonesheet-grab" x-on:touchstart.passive="swipeStart($event)" x-on:touchend="swipeEnd($event)" aria-hidden="true"><span></span></div>
                    <div class="dk-phonesheet-h">
                        <h2 id="dk-phone-new-title">{{ __('navigation.phone_new_title') }}</h2>
                        <button type="button" class="dk-iconbtn" x-on:click="close()" aria-label="{{ __('navigation.phone_close') }}"><x-desk.icon name="x" /></button>
                    </div>
                    <ul class="dk-phonesheet-list">
                        @foreach ($newActions as $action)
                            <li>
                                <a href="{{ $action['href'] }}" wire:navigate x-on:click="close()" data-phone-action="{{ $action['key'] }}">
                                    <span class="dk-phonesheet-ic" aria-hidden="true"><flux:icon :name="$action['icon']" variant="outline" /></span>
                                    <span>{{ $action['label'] }}</span>
                                </a>
                            </li>
                        @endforeach
                    </ul>
                </div>
            </div>
        </template>
    @endif
</nav>
