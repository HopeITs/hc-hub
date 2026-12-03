<?php

use App\Models\Activity;
use App\Notifications\ActivityPresenter;
use App\Support\ActivitySearch;
use App\Support\CsvExport;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use Modules\MediaRequests\Models\MediaRequest;
use Symfony\Component\HttpFoundation\StreamedResponse;

/*
 * Everything everyone did on media requests, newest first: the hub's own
 * activity log narrowed to this module. The hub log page itself is for
 * administrators (activity-log.view); this one is for whoever holds
 * media-requests.view-log, and exports with media-requests.export.
 */
new #[Layout('layouts::desk'), Title('media_requests_reports.log.title')] class extends Component {
    use WithPagination;

    private const string EventPrefix = 'media_request.';

    #[Url(as: 'q', except: '')]
    public string $search = '';

    #[Url(except: '')]
    public string $event = '';

    #[Url(except: '')]
    public string $from = '';

    #[Url(except: '')]
    public string $to = '';

    public function updated(string $property): void
    {
        if (in_array($property, ['search', 'event', 'from', 'to'], true)) {
            $this->resetPage();
        }
    }

    public function resetFilters(): void
    {
        $this->reset('search', 'event', 'from', 'to');
        $this->resetPage();
    }

    public function hasFilters(): bool
    {
        return trim($this->search) !== '' || $this->event !== '' || $this->from !== '' || $this->to !== '';
    }

    /**
     * The same rows as the page, as a spreadsheet-ready CSV.
     */
    public function export(): StreamedResponse
    {
        Gate::authorize('export', MediaRequest::class);

        $presenter = app(ActivityPresenter::class);
        $rows = $this->filteredQuery()->with('actor:id,email,employee_id')->lazyByIdDesc(500)->map(fn (Activity $activity): array => [
            $activity->created_at?->format('Y-m-d H:i'),
            $activity->actor?->name ?? '',
            $presenter->sentence($activity),
            (string) ($activity->properties['reference'] ?? ''),
            (string) ($activity->properties['label'] ?? ''),
            $this->note($activity),
        ]);

        return CsvExport::download(
            'media-requests-log-'.now()->format('Y-m-d-His').'.csv',
            [
                __('media_requests_reports.log.col_when'),
                __('media_requests_reports.log.col_who'),
                __('media_requests_reports.log.col_what'),
                __('media_requests_reports.log.col_reference'),
                __('media_requests_reports.log.col_request'),
                __('media_requests_reports.log.col_note'),
            ],
            $rows,
        );
    }

    #[Computed]
    public function activities(): LengthAwarePaginator
    {
        return $this->filteredQuery()
            ->with('actor:id,email,employee_id')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(50);
    }

    /**
     * Ids of the requests on this page that still exist, so a deleted one is not linked.
     *
     * @return list<int>
     */
    #[Computed]
    public function existing(): array
    {
        $ids = collect($this->activities->items())->pluck('subject_id')->unique()->all();

        return array_values(MediaRequest::query()->whereKey($ids)->pluck('id')->map(fn (mixed $id): int => (int) $id)->all());
    }

    /**
     * The workflow steps that appear in the log, for the filter.
     *
     * @return list<string>
     */
    #[Computed]
    public function steps(): array
    {
        return array_values(Activity::query()
            ->where('module', 'media-requests')
            ->where('event', 'like', self::EventPrefix.'%')
            ->distinct()
            ->orderBy('event')
            ->pluck('event')
            ->map(fn (string $event): string => substr($event, strlen(self::EventPrefix)))
            ->all());
    }

    /**
     * The step's own words when it has them (a note, a link, a priority), for the details column.
     */
    public function note(Activity $activity): string
    {
        $properties = $activity->properties;

        return collect(['note', 'link', 'archive_name', 'priority'])
            ->map(fn (string $key): string => is_scalar($properties[$key] ?? null) ? (string) $properties[$key] : '')
            ->filter()
            ->implode(' · ');
    }

    /**
     * @return Builder<Activity>
     */
    private function filteredQuery(): Builder
    {
        $term = trim($this->search);
        $from = $this->parseDate($this->from);
        $to = $this->parseDate($this->to);

        return Activity::query()
            ->where('module', 'media-requests')
            ->when($this->event !== '', fn (Builder $query) => $query->where('event', self::EventPrefix.$this->event))
            ->when($term !== '', fn (Builder $query) => $query->where(ActivitySearch::matching($term)))
            ->when($from !== null, fn (Builder $query) => $query->where('created_at', '>=', $from->startOfDay()))
            ->when($to !== null, fn (Builder $query) => $query->where('created_at', '<=', $to->endOfDay()));
    }

    private function parseDate(string $value): ?CarbonImmutable
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return null;
        }

        $date = CarbonImmutable::createFromFormat('!Y-m-d', $value);

        return $date !== false && $date->toDateString() === $value ? $date : null;
    }
}; ?>

@php
    $presenter = app(ActivityPresenter::class);
    $activities = $this->activities;
@endphp

<x-desk.register class="@container" heading-id="media-log-heading" :title="__('media_requests_reports.log.title')" :count="$activities->total()">
    <x-slot:figures>{{ __('media_requests_reports.log.lead') }}</x-slot:figures>

    @can('export', \Modules\MediaRequests\Models\MediaRequest::class)
        <x-slot:actions>
            <x-ui.button tone="action" icon="arrow-down-tray" wire:click="export" data-test="media-log-export">{{ __('media_requests_reports.log.export') }}</x-ui.button>
        </x-slot:actions>
    @endcan

    <x-slot:search>
        <x-desk.register-search :label="__('media_requests_reports.log.search')" wire:model.live.debounce.300ms="search" />
    </x-slot:search>

    <x-slot:filters>
        <x-ui.header-filter-select id="media-log-event" :label="__('media_requests_reports.log.col_what')" wire:model.live="event" :value="$event">
            <option value="">{{ __('media_requests_reports.log.all_steps') }}</option>
            @foreach ($this->steps as $step)
                <option value="{{ $step }}">{{ __('media_requests_reports.log.steps.'.$step) }}</option>
            @endforeach
        </x-ui.header-filter-select>
        <x-ui.input type="date" :label="__('media_requests_reports.log.from')" wire:model.live="from" />
        <x-ui.input type="date" :label="__('media_requests_reports.log.to')" wire:model.live="to" />
        @if ($this->hasFilters())
            <x-ui.button tone="ghost" size="sm" icon="x-mark" wire:click="resetFilters" data-test="media-log-reset">{{ __('common.reset_filters') }}</x-ui.button>
        @endif
    </x-slot:filters>

    @if ($activities->isEmpty())
        <x-ui.empty-state icon="document-text" :heading="$this->hasFilters() ? __('media_requests_reports.log.empty_filtered') : __('media_requests_reports.log.empty')" />
    @else
        <x-ui.data-table :caption="__('media_requests_reports.log.title')" loading-target="search, event, from, to, resetFilters, previousPage, nextPage, gotoPage">
            <x-slot:head>
                <th>{{ __('media_requests_reports.log.col_when') }}</th>
                <th>{{ __('media_requests_reports.log.col_what') }}</th>
                <th>{{ __('media_requests_reports.log.col_request') }}</th>
                <th>{{ __('media_requests_reports.log.col_note') }}</th>
            </x-slot:head>
            @foreach ($activities as $activity)
                <tr wire:key="media-log-{{ $activity->id }}">
                    <x-ui.data-table.cell :label="__('media_requests_reports.log.col_when')" numeric>
                        <time datetime="{{ $activity->created_at?->toIso8601String() }}" class="whitespace-nowrap">{{ $activity->created_at?->translatedFormat(__('formats.date_short')) }} · {{ $activity->created_at?->format('H:i') }}</time>
                    </x-ui.data-table.cell>
                    <x-ui.data-table.cell :label="__('media_requests_reports.log.col_what')">
                        <span class="text-sm leading-snug">{{ $presenter->sentence($activity) }}</span>
                    </x-ui.data-table.cell>
                    <x-ui.data-table.cell :label="__('media_requests_reports.log.col_request')">
                        @if (in_array($activity->subject_id, $this->existing, true))
                            <a href="{{ route('media-requests.show', $activity->subject_id) }}" wire:navigate class="font-semibold text-status-critical hover:underline">{{ $activity->properties['reference'] ?? __('media_requests_reports.log.open') }}</a>
                        @else
                            <span class="text-secondary-medium dark:text-ink-muted">{{ $activity->properties['reference'] ?? '—' }}</span>
                        @endif
                    </x-ui.data-table.cell>
                    <x-ui.data-table.cell :label="__('media_requests_reports.log.col_note')">
                        <span class="type-meta text-secondary-medium dark:text-ink-muted" style="overflow-wrap:anywhere">{{ $this->note($activity) }}</span>
                    </x-ui.data-table.cell>
                </tr>
            @endforeach
        </x-ui.data-table>

        <x-ui.pager class="mt-3" :paginator="$activities" scroll-to="#media-log-heading" />
    @endif
</x-desk.register>
