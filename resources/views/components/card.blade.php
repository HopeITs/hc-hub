{{--
    Card: hc-hr's x-card, and the hub's only card (phase 8 folded x-ui.panel into it).
    Card fill, 1px line-soft border, 12px radius, e1 shadow; the title is hc-hr's 18px extra-bold heading.

    Two bodies:
      - padded (hc-hr's default): the card pads itself and its body takes body text; slot `icon` sits at
        the title's end.
      - flush: the body is the bare slot (tables, lists and rows bring their own padding). The title row
        is its own head, with subtitle, count and slot `toolbar`; slot `footer` sits under a rule.
        A flush card is a <section> that clips its children unless :clip="false" (sticky children).
    loading-target: opt-in skeleton overlay while that Livewire target loads (recipe in x-ui.skeleton).
--}}
@props(['title' => null, 'subtitle' => null, 'count' => null, 'flush' => false, 'as' => null, 'clip' => null, 'loadingTarget' => null])

@php
    $clip ??= $flush;
    $tag = in_array($as, ['section', 'aside', 'article', 'div', 'ol', 'ul'], true) ? $as : ($flush ? 'section' : 'div');
@endphp

<{{ $tag }} data-panel {{ $attributes->class([
    'rounded-surface border border-line-soft bg-card shadow-e1',
    'flex flex-col justify-between p-5' => ! $flush,
    'overflow-hidden' => $clip,
    'relative' => $loadingTarget,
])->merge($loadingTarget ? ['wire:loading.delay.attr' => 'aria-busy', 'wire:target' => $loadingTarget] : []) }}>
    @if ($flush)
        @if ($title !== null || isset($toolbar))
            <div class="flex flex-wrap items-center justify-between gap-2 px-5 pt-5 pb-3" data-panel-head>
                <div class="min-w-0">
                    @if ($title !== null)
                        <div class="flex items-center gap-2">
                            <p class="truncate text-h4 font-extrabold text-ink" data-panel-title>{{ $title }}</p>
                            @if ($count !== null)
                                <span class="inline-flex min-w-6 items-center justify-center rounded-full bg-soft px-2 py-0.5 text-xs font-semibold tabular-nums text-ink-2">{{ $count }}</span>
                            @endif
                        </div>
                    @endif
                    @if ($subtitle !== null)
                        <p class="truncate text-xs text-ink-3">{{ $subtitle }}</p>
                    @endif
                </div>
                {{ $toolbar ?? '' }}
            </div>
        @endif

        {{ $slot }}

        @isset($footer)
            <div class="border-t border-line-soft px-4 pb-3">{{ $footer }}</div>
        @endisset
    @else
        @isset($title)
            <div class="mb-3 flex items-start justify-between gap-3">
                <h2 class="line-clamp-2 text-start text-h4 font-extrabold text-ink" data-panel-title>{{ $title }}</h2>
                {{ $icon ?? '' }}
            </div>
        @endisset
        <div class="text-body text-ink-2">
            {{ $slot }}
        </div>
    @endif

    @if ($loadingTarget)
        <div class="hidden" wire:loading.delay.class.remove="hidden" wire:target="{{ $loadingTarget }}" data-ui-panel-loading>
            <x-ui.skeleton variant="row" :count="3" class="absolute inset-0 z-10 overflow-hidden bg-card p-4" />
        </div>
    @endif
</{{ $tag }}>
