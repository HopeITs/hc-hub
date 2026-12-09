@props(['title', 'icon', 'tab' => null, 'active' => false, 'disabled' => false, 'href' => null])

{{-- One row of x-hr::tab.list (hc-hr components/tab/item): an icon and a bold title. A wire:navigate link with `href`, a locked row when `disabled`, otherwise a button that sets the Livewire `activeTab` to `tab`. Other attributes (data-test) land on the control. --}}
<li>
    @if ($disabled)
        <span {{ $attributes->class('hr-tab-item') }} aria-disabled="true">
            <x-hr::icon :name="$icon" />
            <span class="font-semibold">{{ $title }}</span>
        </span>
    @elseif ($href !== null)
        <a href="{{ $href }}" wire:navigate {{ $attributes->class('hr-tab-item') }}>
            <x-hr::icon :name="$icon" />
            <span class="font-semibold">{{ $title }}</span>
        </a>
    @else
        <button type="button" wire:click="$set('activeTab', '{{ $tab }}')" {{ $attributes->class('hr-tab-item') }} @if ($active) aria-current="true" @endif>
            <x-hr::icon :name="$icon" />
            <span class="font-semibold">{{ $title }}</span>
        </button>
    @endif
</li>
