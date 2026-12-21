@props(['tabs' => [], 'active' => null, 'wireTarget' => 'tab'])

<div role="tablist" data-relation-tabs {{ $attributes->class('flex flex-wrap items-center gap-1 border-b border-secondary-soft dark:border-line') }}>
    @foreach ($tabs as $tab)
        @php $isActive = $tab['key'] === $active; @endphp
        <button
            type="button"
            role="tab"
            wire:key="relation-tab-{{ $tab['key'] }}"
            wire:click="$set('{{ $wireTarget }}', '{{ $tab['key'] }}')"
            aria-selected="{{ $isActive ? 'true' : 'false' }}"
            @if (! empty($tab['id'])) id="{{ $tab['id'] }}" @endif
            @if (! empty($tab['test'])) data-test="{{ $tab['test'] }}" @endif
            {{-- The look follows aria-selected, which a click sets before the server answers (instant-clicks.js). --}}
            class="inline-flex min-h-11 touch-manipulation items-center gap-1.5 border-b-2 border-transparent px-3 text-sm font-medium text-secondary-medium transition-colors hover:text-secondary-dark aria-selected:border-primary aria-selected:text-secondary-dark sm:min-h-10 dark:text-ink-muted dark:hover:text-ink dark:aria-selected:text-ink"
        >
            {{ $tab['label'] }}
            @if (($tab['count'] ?? null) !== null)
                <span class="inline-flex min-w-5 items-center justify-center rounded-md border border-secondary-light px-1 text-xs font-semibold tabular-nums">{{ $tab['count'] }}</span>
            @endif
            @if (! empty($tab['alert']))
                <span class="size-2 rounded-full bg-primary" title="{{ $tab['alert_label'] ?? '' }}" aria-hidden="true"></span>
                @if (! empty($tab['alert_label']))
                    <span class="sr-only">{{ $tab['alert_label'] }}</span>
                @endif
            @endif
        </button>
    @endforeach
</div>
