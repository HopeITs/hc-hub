{{--
    The team chart's pannable canvas: toolbar (density, zoom, fit, expand/collapse)
    and the tree. Behaviour lives in resources/js/team-chart.js (Alpine `teamChart`).
    Reads $chart, $positions, $openOnly, $canRequestHire from the page.
--}}
<div class="tc-canvas overflow-hidden rounded-xl border border-panel-border bg-white dark:bg-surface-1" x-data="teamChart" x-bind:class="compact ? 'tc-compact' : ''" wire:key="team-canvas-{{ $scope }}-{{ $city }}-{{ $program }}-{{ (int) $openOnly }}">
    <div class="flex flex-wrap items-center justify-between gap-2 border-b border-panel-border px-3 py-2" data-no-pan>
        <x-button variant="quiet" :loading="false" size="sm" type="button" x-on:click="compact = ! compact" x-bind:aria-pressed="compact.toString()">
            <span x-text="compact ? @js(__('hr_positions.team.comfortable_view')) : @js(__('hr_positions.team.compact_view'))">{{ __('hr_positions.team.compact_view') }}</span>
        </x-button>

        <div class="flex flex-wrap items-center gap-2">
            <div class="flex items-center overflow-hidden rounded-lg border border-panel-border" role="group" aria-label="{{ __('hr_positions.team.zoom') }}">
                <button type="button" class="size-9 text-lg font-bold hover:bg-secondary-soft dark:hover:bg-surface-2" x-on:click="zoomBy(-0.1)" aria-label="{{ __('hr_positions.team.zoom_out') }}" title="{{ __('hr_positions.team.zoom_out') }}">-</button>
                <span class="min-w-14 border-x border-panel-border px-2 text-center text-sm font-semibold tabular-nums" x-text="percent + '%'" aria-live="polite">100%</span>
                <button type="button" class="size-9 text-lg font-bold hover:bg-secondary-soft dark:hover:bg-surface-2" x-on:click="zoomBy(0.1)" aria-label="{{ __('hr_positions.team.zoom_in') }}" title="{{ __('hr_positions.team.zoom_in') }}">+</button>
            </div>
            <x-button variant="quiet" :loading="false" size="sm" type="button" x-on:click="fit()">{{ __('hr_positions.team.fit') }}</x-button>
            <x-button variant="quiet" :loading="false" size="sm" type="button" x-on:click="expandAll()">{{ __('hr_positions.team.expand_all') }}</x-button>
            <x-button variant="quiet" :loading="false" size="sm" type="button" x-on:click="collapseAll()">{{ __('hr_positions.team.collapse_all') }}</x-button>
        </div>
    </div>

    <div x-ref="viewport"
         class="tc-viewport relative h-[min(72vh,820px)] min-h-96 w-full overflow-hidden"
         x-bind:class="dragging ? 'cursor-grabbing' : 'cursor-grab'"
         x-on:pointerdown="onPointerDown($event)"
         x-on:pointermove="onPointerMove($event)"
         x-on:pointerup="onPointerUp($event)"
         x-on:pointercancel="onPointerUp($event)">
        <p class="pointer-events-none absolute bottom-3 start-3 z-10 max-w-[80%] rounded-lg border border-panel-border bg-white/90 px-2 py-1 text-xs font-medium text-secondary-medium dark:bg-surface-1/90 dark:text-ink-muted">{{ __('hr_positions.team.nav_hint') }}</p>

        {{-- Physical left on purpose, in both directions: the pan and zoom maths (transformStyle) counts from the top left corner. --}}
        <div x-ref="content" class="absolute [left:0] top-0 w-max origin-top-left will-change-transform" x-bind:style="transformStyle()">
            <ul class="tc-tree" role="tree" aria-label="{{ __('hr_positions.titles.team') }}" data-team-chart>
                @foreach ($chart['roots'] as $rootId)
                    @include('hr::pages.positions._team-node', ['nodeId' => $rootId, 'depth' => 0, 'isTop' => $loop->first])
                @endforeach
            </ul>
        </div>
    </div>
</div>
