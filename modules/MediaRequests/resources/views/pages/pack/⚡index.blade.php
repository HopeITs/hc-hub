<?php

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Modules\Core\Models\Program;
use Modules\MediaRequests\Models\MediaRequest;
use Modules\MediaRequests\Support\HcPack;
use Modules\MediaRequests\Support\MediaRequestWorkflow;

/*
 * HC_PACK: logos and ready templates. Pick the files you need and ask for
 * them; the request records who asked and when, and any team member sends the
 * files. The pack index and the search come from HcPack; the request is
 * MediaRequestWorkflow::requestPack().
 */
new #[Layout('layouts::desk'), Title('media_requests_reports.pack.title')] class extends Component {
    #[Url(as: 'q', except: '')]
    public string $search = '';

    #[Url(except: '')]
    public string $group = '';

    /** @var list<string> */
    public array $selected = [];

    public string $note = '';

    #[Computed]
    public function searching(): bool
    {
        return trim($this->search) !== '' || $this->group !== '';
    }

    /**
     * The files matching the search and group; nothing until one is chosen.
     *
     * @return Collection<int, array<string, mixed>>
     */
    #[Computed]
    public function files(): Collection
    {
        if (! $this->searching) {
            return collect();
        }

        return app(HcPack::class)->search($this->search, $this->group !== '' ? $this->group : null, Program::query()->get(['id', 'code', 'slug']));
    }

    /**
     * The ticked files that are still in the pack.
     *
     * @return Collection<int, array<string, mixed>>
     */
    #[Computed]
    public function chosen(): Collection
    {
        return app(HcPack::class)->find($this->selected)->reject(fn (array $file): bool => $file['removed'])->values();
    }

    public function pick(string $group): void
    {
        $this->group = $this->group === $group ? '' : $group;
    }

    public function clearSelection(): void
    {
        $this->selected = [];
    }

    public function requestFiles(MediaRequestWorkflow $workflow): void
    {
        Gate::authorize('create', MediaRequest::class);

        $files = $this->chosen;

        if ($files->isEmpty()) {
            throw ValidationException::withMessages(['selected' => __('media_requests_reports.pack.pick_first')]);
        }

        $first = $files->first();
        $note = trim($this->note);

        $request = $workflow->requestPack(auth()->user(), [
            'title' => mb_substr($files->count() === 1 ? $first['name'] : $first['name'].' +'.($files->count() - 1), 0, 120),
            'description' => $note !== '' ? mb_substr($note, 0, 500) : null,
            'pack_files' => $files->pluck('path')->all(),
        ]);

        $this->redirectRoute('media-requests.show', $request, navigate: true);
    }
}; ?>

@php
    $groups = array_column(HcPack::GROUPS, 0);
    $counts = app(HcPack::class)->groupCounts();
    $files = $this->files;
    $size = fn (int $bytes): string => $bytes < 1048576 ? max(1, (int) round($bytes / 1024)).' KB' : number_format($bytes / 1048576, 1).' MB';
@endphp

<x-desk.register class="@container" heading-id="media-pack-heading" :title="__('media_requests_reports.pack.title')" :count="$this->searching ? $files->count() : array_sum($counts)">
    <x-slot:figures>{{ __('media_requests_reports.pack.lead') }}</x-slot:figures>

    <x-slot:search>
        <x-desk.register-search :label="__('media_requests_reports.pack.search')" :placeholder="__('media_requests_reports.pack.search_hint')" wire:model.live.debounce.300ms="search" />
    </x-slot:search>

    <x-slot:filters>
        <x-ui.header-filter-select id="media-pack-group" :label="__('media_requests_reports.pack.group')" wire:model.live="group" :value="$group">
            <option value="">{{ __('media_requests_reports.pack.all_groups') }}</option>
            @foreach ($groups as $key)
                <option value="{{ $key }}">{{ __('media_requests_reports.pack.groups.'.$key) }} ({{ $counts[$key] ?? 0 }})</option>
            @endforeach
        </x-ui.header-filter-select>
    </x-slot:filters>

    @if (! $this->searching)
        <div class="grid grid-cols-2 gap-3 @3xl:grid-cols-4 @5xl:grid-cols-6" data-test="pack-groups">
            @foreach ($groups as $key)
                <button type="button" wire:click="pick('{{ $key }}')" wire:key="group-{{ $key }}" class="rounded-xl border border-secondary-soft bg-white p-3.5 text-start shadow-card hover:bg-board-head focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-secondary-medium dark:border-transparent dark:bg-surface-1 dark:shadow-raised">
                    <span class="block text-sm font-semibold text-secondary-dark dark:text-ink">{{ __('media_requests_reports.pack.groups.'.$key) }}</span>
                    <span class="type-meta text-secondary-medium dark:text-ink-muted">{{ trans_choice('media_requests_reports.pack.files_count', $counts[$key] ?? 0, ['n' => $counts[$key] ?? 0]) }}</span>
                </button>
            @endforeach
        </div>
        <p class="type-meta text-secondary-medium dark:text-ink-muted">{{ __('media_requests_reports.pack.start') }}</p>
    @elseif ($files->isEmpty())
        <x-ui.empty-state icon="magnifying-glass" :heading="__('media_requests_reports.pack.none')" />
    @else
        <x-ui.panel :title="__('media_requests_reports.pack.pick')" :count="$files->count()">
            <ul class="divide-y divide-panel-border" data-test="pack-files">
                @foreach ($files as $file)
                    <li wire:key="pack-{{ md5($file['path']) }}">
                        <label class="flex cursor-pointer items-center gap-3 px-4 py-2.5 hover:bg-board-head">
                            <input type="checkbox" wire:model.live="selected" value="{{ $file['path'] }}" class="size-4 shrink-0 rounded border-secondary-light text-primary dark:border-field-line dark:bg-surface-2">
                            <span class="min-w-0 flex-1">
                                <span class="block truncate text-sm font-semibold text-secondary-dark dark:text-ink">{{ $file['name'] }}</span>
                                <span class="block truncate type-meta text-secondary-medium dark:text-ink-muted" dir="ltr">{{ $file['dir'] }}@if ($file['older'] > 0) · {{ trans_choice('media_requests_reports.pack.older', $file['older'], ['n' => $file['older']]) }}@endif</span>
                            </span>
                            <x-ui.tag>{{ strtoupper($file['ext']) }}</x-ui.tag>
                            <span class="shrink-0 type-meta tabular-nums text-secondary-medium dark:text-ink-muted">{{ $size($file['size']) }}</span>
                        </label>
                    </li>
                @endforeach
            </ul>
        </x-ui.panel>
    @endif

    @error('selected')
        <p class="type-meta text-status-critical" role="alert">{{ $message }}</p>
    @enderror

    @if ($this->chosen->isNotEmpty())
        <x-ui.panel class="sticky bottom-3" :clip="false" data-test="pack-request-bar">
            <form wire:submit="requestFiles" class="flex flex-wrap items-end gap-3 p-3">
                <p class="text-sm font-semibold text-secondary-dark dark:text-ink">{{ trans_choice('media_requests_reports.pack.selected', $this->chosen->count(), ['n' => $this->chosen->count()]) }}</p>
                <div class="min-w-48 flex-1">
                    <x-ui.input :label="__('media_requests_reports.pack.note')" wire:model="note" maxlength="500" />
                </div>
                <x-ui.button type="button" tone="ghost" wire:click="clearSelection">{{ __('media_requests_reports.pack.clear') }}</x-ui.button>
                <x-ui.button type="submit" tone="primary" icon="arrow-down-tray" data-test="pack-request-submit">{{ __('media_requests_reports.pack.request') }}</x-ui.button>
            </form>
        </x-ui.panel>
    @endif
</x-desk.register>
