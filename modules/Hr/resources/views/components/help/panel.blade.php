{{--
    Page-context help (hc-hr D3, ported 2026-12-12). Rendered once per full
    page by the app layout; behaviour in resources/js/help-panel.js.

      - Topics for this page come from Modules\Hr\Support\HelpTopics, resolved
        here during the full page render, in the page's language. Opening,
        searching and reading never call the server, so a form behind the
        panel keeps everything typed into it.
      - Opened by the window event 'help-open' (the Help menu's "Help for this
        page"); Escape, the close button and a backdrop click close it.
      - A drawer on the inline-end side: right in English, left in Arabic.
--}}
@php
    $help = \Modules\Hr\Support\HelpTopics::forRequest(request(), auth()->user());
    $resultLabels = array_map(
        fn (int $n): string => trans_choice('help.panel.results', $n, ['count' => $n]),
        range(0, count($help['topics'])),
    );
    $topicButton = 'block w-full rounded-lg border border-secondary-soft px-3 py-2.5 text-start hover:bg-secondary-soft/40 dark:border-line';
@endphp

<div x-data="helpPanel(@js($help))"
     x-init="resultLabels = @js($resultLabels)"
     x-on:help-open.window="openAt($event.detail?.topic, $event.target)"
     x-on:keydown.escape.prevent.stop="close()"
     x-show="open"
     data-help-panel
     class="fixed inset-0 z-[1100]"
     style="display: none;">

    <div x-show="open" x-transition.opacity.duration.200ms x-on:click="close()" aria-hidden="true" class="absolute inset-0 bg-black/30"></div>

    <section x-show="open"
             x-ref="panel"
             tabindex="-1"
             x-trap.inert.noscroll.noautofocus="open"
             x-transition:enter="transition duration-300 motion-reduce:transition-none"
             x-transition:enter-start="ltr:translate-x-full rtl:-translate-x-full"
             x-transition:enter-end="translate-x-0"
             x-transition:leave="transition duration-200 motion-reduce:transition-none"
             x-transition:leave-start="translate-x-0"
             x-transition:leave-end="ltr:translate-x-full rtl:-translate-x-full"
             role="dialog"
             aria-modal="true"
             aria-labelledby="help-panel-title"
             data-test="help-panel"
             class="absolute inset-y-0 end-0 flex w-full flex-col bg-white shadow-xl focus:outline-none dark:bg-surface-1 sm:w-[28rem] sm:max-w-[calc(100vw-2rem)]">

        <header class="flex items-center justify-between gap-3 border-b border-secondary-soft px-4 pb-3 pt-3 dark:border-line">
            <h2 id="help-panel-title" class="text-lg font-semibold">{{ __('help.panel.title') }}</h2>
            <button type="button" x-on:click="close()" aria-label="{{ __('help.panel.close') }}" class="-me-2 grid size-11 place-items-center rounded-full hover:bg-secondary-soft/50">
                <flux:icon.x-mark class="size-5" />
            </button>
        </header>

        <div class="border-b border-secondary-soft px-4 py-3 dark:border-line">
            <label for="help-panel-search" class="sr-only">{{ __('help.panel.search-label') }}</label>
            <input id="help-panel-search" x-ref="search" x-model="query" x-on:input="active = null" type="search" autocomplete="off" enterkeyhint="search"
                   placeholder="{{ __('help.panel.search-placeholder') }}" class="hc-field block w-full">
            <p class="sr-only" aria-live="polite" aria-atomic="true" x-text="searching ? resultLabels[results.length] : ''"></p>
        </div>

        <div x-ref="body" class="flex-1 overflow-y-auto overscroll-contain px-4 py-4">
            <div x-show="!active">
                <template x-if="!searching">
                    <div class="space-y-5">
                        <template x-if="pageTopics.length">
                            <section aria-labelledby="help-panel-page-heading">
                                <h3 id="help-panel-page-heading" class="type-label mb-2 uppercase text-secondary-medium dark:text-ink-muted">{{ __('help.panel.on-this-page') }}</h3>
                                <ul class="space-y-2">
                                    <template x-for="item in pageTopics" :key="item.key">
                                        <li><button type="button" x-on:click="show(item.key)" :data-help-topic-link="item.key" class="{{ $topicButton }}"><span class="block font-semibold" x-text="item.title"></span><span class="mt-0.5 block text-sm text-secondary-medium dark:text-ink-muted" x-text="item.summary"></span></button></li>
                                    </template>
                                </ul>
                            </section>
                        </template>

                        <template x-if="otherTopics.length">
                            <section aria-labelledby="help-panel-other-heading">
                                <h3 id="help-panel-other-heading" class="type-label mb-2 uppercase text-secondary-medium dark:text-ink-muted"
                                    x-text="pageTopics.length ? @js(__('help.panel.other-topics')) : @js(__('help.panel.all-topics'))"></h3>
                                <ul class="space-y-2">
                                    <template x-for="item in otherTopics" :key="item.key">
                                        <li><button type="button" x-on:click="show(item.key)" :data-help-topic-link="item.key" class="{{ $topicButton }}"><span class="block font-semibold" x-text="item.title"></span><span class="mt-0.5 block text-sm text-secondary-medium dark:text-ink-muted" x-text="item.summary"></span></button></li>
                                    </template>
                                </ul>
                            </section>
                        </template>
                    </div>
                </template>

                <template x-if="searching">
                    <div>
                        <ul class="space-y-2" x-show="results.length">
                            <template x-for="item in results" :key="item.key">
                                <li><button type="button" x-on:click="show(item.key)" :data-help-topic-link="item.key" class="{{ $topicButton }}"><span class="block font-semibold" x-text="item.title"></span><span class="mt-0.5 block text-sm text-secondary-medium dark:text-ink-muted" x-text="item.summary"></span></button></li>
                            </template>
                        </ul>
                        <p x-show="!results.length" class="rounded-lg bg-secondary-soft/40 px-3 py-4"
                           x-text="@js(__('help.panel.no-results', ['query' => '__Q__'])).replace('__Q__', query.trim())"></p>
                    </div>
                </template>
            </div>

            <article x-show="active" aria-labelledby="help-panel-topic-title">
                <button type="button" x-on:click="back()" class="-ms-2 mb-3 inline-flex min-h-11 items-center gap-1.5 rounded-lg px-2 text-sm font-semibold hover:bg-secondary-soft/40">
                    <flux:icon.chevron-left class="size-4 rtl:rotate-180" />
                    {{ __('help.panel.back') }}
                </button>
                <h3 id="help-panel-topic-title" x-ref="heading" tabindex="-1" class="text-lg font-bold focus:outline-none" x-text="topic?.title"></h3>
                <p class="mt-1.5 text-secondary-medium dark:text-ink-muted" x-text="topic?.summary"></p>
                <ul class="mt-4 list-disc space-y-3 ps-5">
                    <template x-for="(point, i) in (topic?.points ?? [])" :key="i">
                        <li class="leading-relaxed" x-text="point"></li>
                    </template>
                </ul>
            </article>
        </div>

        <p class="border-t border-secondary-soft px-4 py-3 text-sm text-secondary-medium dark:border-line dark:text-ink-muted">{{ __('help.panel.stays-open') }}</p>
    </section>
</div>
