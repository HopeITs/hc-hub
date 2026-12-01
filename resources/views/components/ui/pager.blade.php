@props(['paginator', 'scrollTo' => null, 'showSizes' => false, 'sizes' => ['5', '10', '25'], 'perPage' => '5', 'property' => 'perPage'])

@php
    // The one pager (plan task 2.12): flux:pagination plus an OPTIONAL rows-per-page control.
    //   paginator  the LengthAwarePaginator / Paginator to page through
    //   scrollTo   CSS selector the page scrolls to after a page change
    //   showSizes  true shows the rows-per-page buttons (off by default)
    //   sizes      the size options, as strings
    //   perPage    the current size, as a string (marks the active button)
    //   property   the Livewire property the size buttons set (default perPage)
    // Hooks kept for tests and the tour: data-finance-pager on the root, data-test="per-page-{size}" per button.
@endphp

<div {{ $attributes->class('flex flex-wrap items-center justify-between gap-x-6 gap-y-3') }} data-finance-pager>
    @if ($showSizes)
        <div class="flex items-center gap-1" role="group" aria-label="{{ __('finance_tables.rows_per_page') }}">
            <span class="type-label me-1 text-secondary-medium dark:text-ink-faint">{{ __('finance_tables.rows_per_page') }}</span>
            @foreach ($sizes as $size)
                @php($size = (string) $size)
                <x-ui.button type="button" size="sm" :tone="(string) $perPage === $size ? 'inverse' : 'ghost'" wire:click="$set('{{ $property }}', '{{ $size }}')" aria-pressed="{{ (string) $perPage === $size ? 'true' : 'false' }}" data-test="per-page-{{ $size }}" class="min-w-9 rounded-full tabular-nums">{{ $size }}</x-ui.button>
            @endforeach
        </div>
    @endif

    <flux:pagination :paginator="$paginator" :scroll-to="$scrollTo" class="min-w-60 flex-1 text-secondary-medium! dark:text-ink-muted!" />
</div>
