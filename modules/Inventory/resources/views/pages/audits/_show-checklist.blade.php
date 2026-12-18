{{--
    The checklist of the audit show page. Included by ⚡show.blade.php with
    $audit, $canRecord and $progress. One page of rows under their holder's
    name. While the audit is open each row holds its own state in Alpine and is
    saved by a single renderless request (persist() -> $wire.record()); the
    progress bar follows the answer through the `audit-progress` event, and its
    wire:key changes with the server's counts so a real re-render replaces it.
    A closed audit draws the same rows with the result as a word and no buttons.
--}}
@use('Modules\Inventory\Enums\AuditResult')
@php
    $muted = 'text-secondary-medium dark:text-ink-muted';
    $items = $this->items;
    $groups = $this->groups;
    $hasFilters = trim($search) !== '' || $show !== 'all';
    $total = $progress['total'];
    $recorded = $progress['recorded'];
@endphp

<div
    class="flex flex-col gap-4"
    data-audit-checklist
    @if ($canRecord)
        x-data="{
            failed: @js(__('inventory.audits.errors.not_saved')),
            async persist(assetId, result, note) {
                try {
                    const outcome = await $wire.record(assetId, result, note)
                    if (outcome && outcome.ok) {
                        window.dispatchEvent(new CustomEvent('audit-progress', { detail: { recorded: outcome.recorded, total: outcome.total } }))
                    }
                    return outcome ?? { ok: false, message: this.failed }
                } catch (error) {
                    return { ok: false, message: this.failed }
                }
            },
        }"
    @endif
>
    <div
        wire:key="audit-progress-{{ $recorded }}-{{ $total }}"
        x-data="{ recorded: {{ $recorded }}, total: {{ $total }}, get percent() { return this.total === 0 ? 0 : Math.round(this.recorded / this.total * 100) } }"
        x-on:audit-progress.window="recorded = $event.detail.recorded; total = $event.detail.total"
        class="flex flex-col gap-1"
        data-test="audit-progress"
    >
        <p class="type-label tabular-nums" dir="auto" x-text="@js(__('inventory.audits.progress_of', ['recorded' => ':recorded', 'total' => ':total'])).replace(':recorded', recorded).replace(':total', total)">{{ __('inventory.audits.progress_of', ['recorded' => $recorded, 'total' => $total]) }}</p>
        <div class="h-2 w-full overflow-hidden rounded-full bg-secondary-soft dark:bg-surface-2" role="progressbar" aria-valuemin="0" aria-valuemax="100" x-bind:aria-valuenow="percent" aria-label="{{ __('inventory.audits.columns.progress') }}">
            <div class="h-full rounded-full bg-status-good transition-[width] duration-200 motion-reduce:transition-none" x-bind:style="'width: ' + percent + '%'" style="width: {{ $total === 0 ? 0 : round($recorded / $total * 100) }}%"></div>
        </div>
    </div>

    <div class="flex flex-col gap-3 @2xl/show:flex-row @2xl/show:items-end">
        <x-ui.form-input variant="search" wire:model.live.debounce.300ms="search" :label="__('inventory.audits.show.search')" :placeholder="__('inventory.audits.show.search_placeholder')" maxlength="100" autocomplete="off" class="@2xl/show:flex-1" data-test="audit-search" />
        <x-ui.form-segmented
            wire:model.live="show"
            :label="__('inventory.audits.show.show')"
            :options="[
                ['value' => 'all', 'label' => __('inventory.audits.show.all'), 'test' => 'show-all'],
                ['value' => 'pending', 'label' => __('inventory.audits.show.pending'), 'test' => 'show-pending'],
            ]"
        />
        @if ($canRecord)
            <x-button variant="outline" wire:click="openAdd" data-test="add-found">{{ __('inventory.audits.add.button') }}</x-button>
        @endif
    </div>

    @if ($items->isEmpty())
        @if ($hasFilters)
            <x-center-empty-state variant="filtered" icon="magnifying-glass" :title="__('inventory.audits.show.no_matches')" :description="__('common.change_the_search_or_filters_and_try_again')" />
        @else
            <x-center-empty-state icon="inbox" :title="__('inventory.audits.show.empty')" />
        @endif
    @else
        @foreach ($groups as $holder => $rows)
            <section wire:key="audit-group-{{ $loop->index }}-{{ md5($holder) }}" class="flex flex-col gap-2" aria-label="{{ $holder }}" data-audit-group>
                <h2 class="type-label border-b border-secondary-soft pb-1 dark:border-line" dir="auto">{{ $holder }} <span class="tabular-nums {{ $muted }}">({{ $rows->count() }})</span></h2>

                <ul class="flex flex-col gap-2">
                    @foreach ($rows as $item)
                        @php
                            $asset = $item->asset;
                            $brandModel = trim($asset->brand.' '.$asset->model);
                        @endphp
                        <li
                            wire:key="audit-item-{{ $item->id }}"
                            data-item="{{ $item->asset_id }}"
                            class="flex flex-col gap-3 rounded-xl border border-secondary-soft bg-white p-3 dark:border-line dark:bg-surface-1"
                            @if ($canRecord)
                                x-data="{
                                    result: @js($item->result?->value),
                                    note: @js((string) $item->note),
                                    busy: false,
                                    error: '',
                                    async save(result) {
                                        if (this.busy) { return }
                                        this.busy = true
                                        this.error = ''
                                        const outcome = await persist({{ $item->asset_id }}, result, this.note)
                                        if (outcome.ok) { this.result = result } else { this.error = outcome.message }
                                        this.busy = false
                                    },
                                    saveNote() { if (this.result) { this.save(this.result) } },
                                }"
                            @endif
                        >
                            <div class="flex items-start justify-between gap-3">
                                <div class="min-w-0">
                                    <p class="font-semibold" dir="ltr">{{ $asset->asset_tag }}</p>
                                    <p class="text-sm {{ $muted }}" dir="auto">{{ $asset->category->name }}@if ($brandModel !== '') · {{ $brandModel }}@endif</p>
                                    @if ($asset->serial_number !== null)
                                        <p class="break-all text-xs {{ $muted }}" dir="ltr">{{ $asset->serial_number }}</p>
                                    @endif
                                </div>
                                @if ($item->is_added)
                                    <x-tag tone="warn" data-test="added-tag">{{ __('inventory.audits.show.added') }}</x-tag>
                                @endif
                            </div>

                            @if ($canRecord)
                                <div class="grid grid-cols-3 gap-2" role="group" aria-label="{{ __('inventory.audits.show.result_for', ['tag' => $asset->asset_tag]) }}">
                                    @foreach (['found' => 'good', 'missing' => 'critical', 'damaged' => 'warn'] as $result => $tone)
                                        <x-button
                                            variant="outline"
                                            size="lg"
                                            :loading="false"
                                            x-on:click="save('{{ $result }}')"
                                            x-bind:disabled="busy"
                                            x-bind:aria-pressed="result === '{{ $result }}' ? 'true' : 'false'"
                                            x-bind:class="result === '{{ $result }}' && 'ring-2 ring-offset-1 ring-status-{{ $tone }} font-bold'"
                                            data-test="record-{{ $result }}"
                                        >{{ AuditResult::from($result)->label() }}</x-button>
                                    @endforeach
                                </div>
                                <flux:input x-model="note" x-on:change="saveNote()" maxlength="500" :placeholder="__('inventory.audits.show.note_placeholder')" :aria-label="__('inventory.audits.show.note')" data-test="audit-note" />
                                <p class="text-sm" aria-live="polite">
                                    <span x-show="busy" x-cloak class="{{ $muted }}">{{ __('inventory.audits.show.saving') }}</span>
                                    <span x-show="! busy && ! error && result" x-cloak class="text-status-good">{{ __('inventory.audits.show.recorded') }}</span>
                                    <span x-show="error" x-cloak x-text="error" class="text-status-critical" role="alert" data-test="row-error"></span>
                                </p>
                            @else
                                <div class="flex flex-wrap items-center gap-2" data-test="item-result">
                                    @if ($item->result !== null)
                                        <x-tag :tone="match ($item->result) { \Modules\Inventory\Enums\AuditResult::Found => 'good', \Modules\Inventory\Enums\AuditResult::Missing => 'critical', default => 'warn' }">{{ $item->result->label() }}</x-tag>
                                    @else
                                        <span class="{{ $muted }}">{{ __('inventory.audits.export.not_checked') }}</span>
                                    @endif
                                    @if ($item->note !== null)
                                        <span class="text-sm" dir="auto">{{ $item->note }}</span>
                                    @endif
                                </div>
                            @endif
                        </li>
                    @endforeach
                </ul>
            </section>
        @endforeach

        <x-ui.pager :paginator="$items" scroll-to="[data-audit-checklist]" />
    @endif
</div>
