@props([
    'caption' => null,
    'loadingTarget' => null,
])

{{-- Row actions: at most 2 visible icon buttons (view, edit) plus <x-ui.action-menu icon-only> for the rest; delete is always last inside the menu (`danger` slot). Reference: modules/Hr employees/_index-table. --}}

<div data-data-table {{ $attributes->class('@container overflow-x-auto rounded-surface border border-board-line bg-board shadow-card dark:shadow-raised dark:border-transparent') }}>
    <table class="w-full border-collapse text-start text-table">
        @if ($caption)
            <caption class="sr-only">{{ $caption }}</caption>
        @endif
        <thead class="@max-3xl:hidden border-b border-board-line bg-ground" data-ui-table-head>
            <tr class="[&>th]:text-th [&>th]:font-bold [&>th]:whitespace-nowrap [&>th]:px-3 [&>th]:py-2.5 [&>th]:text-start [&>th]:text-secondary-medium [&>th]:dark:text-ink-faint">
                {{ $head }}
            </tr>
        </thead>
        {{-- While the page waits on the server for more than a moment (filter, sort, next page) the rows dim, so stale rows never look final. --}}
        <tbody wire:loading.class.delay="opacity-60" class="transition-opacity duration-150 motion-reduce:transition-none divide-y divide-board-line [&>tr]:@max-3xl:flex [&>tr]:@max-3xl:flex-col [&>tr]:@max-3xl:gap-1.5 [&>tr]:@max-3xl:p-3 [&>tr:hover]:bg-ground [&>tr]:transition-colors">
            {{ $slot }}
            @if ($loadingTarget)
                {{-- Opt-in skeleton (see x-ui.skeleton for the recipe): shown after the delay while the named Livewire action runs. --}}
                <tr class="hidden" wire:loading.delay.class.remove="hidden" wire:target="{{ $loadingTarget }}" data-data-table-loading>
                    <td colspan="99" class="px-3.5 py-2"><x-ui.skeleton variant="row" :count="3" /></td>
                </tr>
            @endif
        </tbody>
    </table>
</div>
