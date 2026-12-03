<?php

use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Modules\MediaRequests\Support\MediaRequestStats;
use Modules\MediaRequests\Support\MediaTeam;

/*
 * Statistics for the media manager and the team: who is working, how many
 * requests and of what kind, and how deliveries went. The route is gated by
 * media-requests.work or media-requests.manage; every number comes from
 * MediaRequestStats (grouped queries).
 */
new #[Layout('layouts::desk'), Title('media_requests_reports.stats.title')] class extends Component {
    #[Url(as: 'days', except: 30)]
    public int $days = 30;

    public function mount(MediaTeam $team): void
    {
        $user = auth()->user();

        abort_unless($team->isMember($user) || $team->canManage($user), 403);
    }

    /**
     * The period actually shown: an unknown value in the URL falls back to 30 days.
     */
    #[Computed]
    public function period(): int
    {
        return in_array($this->days, MediaRequestStats::Periods, true) ? $this->days : 30;
    }

    /**
     * @return array<string, mixed>
     */
    #[Computed]
    public function s(): array
    {
        return app(MediaRequestStats::class)->for($this->period ?: null);
    }
}; ?>

@php
    $s = $this->s;
    $days = $this->period;
    $delivered = $s['requests']['delivered'];
    $timed = $delivered - $s['timing']['unknown'];
    $enough = $timed >= 5;
    $share = fn (int $n, int $of): int => $of > 0 ? (int) round($n * 100 / $of) : 0;
    $typeLabel = fn (array $row): string => __('media_requests.services.'.(config('media-requests.services.'.$row['service'].'.key') ?? 'design')).' · '.__('media_requests.types.'.$row['type']);
    $timingRows = [
        ['early', 'good', $s['timing']['early']],
        ['onTime', 'neutral', $s['timing']['onTime']],
        ['late', 'critical', $s['timing']['late']],
    ];
@endphp

<x-desk.register class="@container" heading-id="media-stats-heading" :title="__('media_requests_reports.stats.title')">
    <x-slot:figures>{{ __('media_requests_reports.stats.lead') }}</x-slot:figures>

    <x-slot:filters>
        <x-ui.header-filter-select id="media-stats-period" :label="__('media_requests_reports.stats.period')" wire:model.live="days" :value="(string) $days">
            @foreach (MediaRequestStats::Periods as $period)
                <option value="{{ $period }}">{{ $period === 0 ? __('media_requests_reports.stats.all_time') : trans_choice('media_requests_reports.stats.last_days', $period, ['n' => $period]) }}</option>
            @endforeach
        </x-ui.header-filter-select>
    </x-slot:filters>

    <div class="grid gap-6" wire:loading.class="opacity-60">
        <section class="grid gap-3" aria-labelledby="media-stats-team">
            <h2 id="media-stats-team" class="type-label text-secondary-medium dark:text-ink-muted">{{ __('media_requests_reports.stats.team_now') }}</h2>
            <div class="grid grid-cols-2 gap-4 @3xl:grid-cols-4">
                <x-ui.stat-tile :label="__('media_requests_reports.stats.members')" :value="number_format($s['team']['members'])" icon="users" data-metric="members" />
                <x-ui.stat-tile :label="__('media_requests_reports.stats.working')" :value="number_format($s['team']['working'])" icon="bolt" tone="good" data-metric="working" />
                <x-ui.stat-tile :label="__('media_requests_reports.stats.free')" :value="number_format($s['team']['members'] - $s['team']['holding'])" icon="check-circle" data-metric="free" />
                <x-ui.stat-tile :label="__('media_requests_reports.stats.open')" :value="number_format($s['requests']['open'])" icon="inbox" data-metric="open" />
            </div>
            <p class="type-meta text-secondary-medium dark:text-ink-muted">{{ __('media_requests_reports.stats.open_parts', ['claim' => $s['requests']['toClaim'], 'approval' => $s['requests']['waitingApproval']]) }}</p>
        </section>

        <section class="grid gap-3" aria-labelledby="media-stats-period-heading">
            <h2 id="media-stats-period-heading" class="type-label text-secondary-medium dark:text-ink-muted">{{ $days > 0 ? trans_choice('media_requests_reports.stats.in_last_days', $days, ['n' => $days]) : __('media_requests_reports.stats.all_time') }}</h2>
            <div class="grid grid-cols-2 gap-4 @3xl:grid-cols-5">
                <x-ui.stat-tile :label="__('media_requests_reports.stats.created')" :value="number_format($s['requests']['created'])" icon="inbox-arrow-down" data-metric="created" />
                <x-ui.stat-tile :label="__('media_requests_reports.stats.delivered')" :value="number_format($delivered)" icon="check-badge" tone="good" data-metric="delivered" />
                <x-ui.stat-tile :label="__('media_requests_reports.stats.on_time_rate')" :value="$enough ? $share($s['timing']['early'] + $s['timing']['onTime'], $timed).'%' : '—'" icon="clock" data-metric="on-time-rate" />
                <x-ui.stat-tile :label="__('media_requests_reports.stats.avg_days')" :value="$enough ? ($s['avgDays'] ?? '—') : '—'" icon="calendar-days" data-metric="avg-days" />
                <x-ui.stat-tile :label="__('media_requests_reports.stats.returned')" :value="number_format($s['returned'])" icon="arrow-uturn-left" tone="warn" data-metric="returned" />
            </div>
            <p class="type-meta text-secondary-medium dark:text-ink-muted">
                {{ $enough ? trans_choice('media_requests_reports.stats.of_timed', $timed, ['n' => $timed]) : trans_choice('media_requests_reports.stats.too_few', $timed, ['n' => $timed]) }}
            </p>
        </section>

        <div class="grid gap-4 @3xl:grid-cols-2">
            <x-ui.panel :title="__('media_requests_reports.stats.timing')">
                <div class="grid gap-3 p-4" data-panel-timing>
                    @if ($timed === 0)
                        <p class="type-meta text-secondary-medium dark:text-ink-muted">{{ __('media_requests_reports.stats.no_deliveries') }}</p>
                    @else
                        @foreach ($timingRows as [$key, $tone, $n])
                            <x-ui.progress-bar :label="__('media_requests_reports.stats.timing_'.$key).' · '.$n" :value="$share($n, $timed)" :tone="$tone" show-value wire:key="timing-{{ $key }}" />
                        @endforeach
                    @endif
                    @if ($s['timing']['unknown'] > 0)
                        <p class="type-meta text-secondary-medium dark:text-ink-muted">{{ __('media_requests_reports.stats.unknown_timing', ['n' => $s['timing']['unknown']]) }}</p>
                    @endif
                </div>
            </x-ui.panel>

            <x-ui.panel :title="__('media_requests_reports.stats.by_specialty')" :count="$s['requests']['created']">
                <div class="p-4" wire:key="specialty-{{ $days }}">
                    <x-ui.chart
                        type="bar"
                        horizontal
                        distributed
                        :label="__('media_requests_reports.stats.by_specialty')"
                        :series="[['name' => __('media_requests_reports.stats.created'), 'data' => array_column($s['bySpecialty'], 'count')]]"
                        :categories="array_map(fn (array $row): string => __('media_requests_reports.specialties.'.$row['key']), $s['bySpecialty'])"
                        :height="max(160, count($s['bySpecialty']) * 40)"
                        :empty="__('media_requests_reports.stats.none')"
                    />
                </div>
            </x-ui.panel>
        </div>

        <x-ui.panel :title="__('media_requests_reports.stats.by_type')" :count="count($s['byType'])">
            <div class="p-4" wire:key="types-{{ $days }}">
                <x-ui.chart
                    type="bar"
                    horizontal
                    distributed
                    :label="__('media_requests_reports.stats.by_type')"
                    :series="[['name' => __('media_requests_reports.stats.created'), 'data' => array_column($s['byType'], 'count')]]"
                    :categories="array_map($typeLabel, $s['byType'])"
                    :height="max(160, count($s['byType']) * 36)"
                    :empty="__('media_requests_reports.stats.none')"
                />
            </div>
        </x-ui.panel>

        <section class="grid gap-3" aria-labelledby="media-stats-people">
            <h2 id="media-stats-people" class="type-label text-secondary-medium dark:text-ink-muted">{{ __('media_requests_reports.stats.people') }}</h2>
            @if ($s['people'] === [])
                <x-ui.empty-state icon="users" :heading="__('media_requests_reports.stats.no_team')" />
            @else
                <x-ui.data-table :caption="__('media_requests_reports.stats.people')" data-test="media-stats-people">
                    <x-slot:head>
                        <th>{{ __('media_requests_reports.stats.col_person') }}</th>
                        <th>{{ __('media_requests_reports.stats.col_delivered') }}</th>
                        <th>{{ __('media_requests_reports.stats.col_on_time') }}</th>
                        <th>{{ __('media_requests_reports.stats.col_early') }}</th>
                        <th>{{ __('media_requests_reports.stats.col_returned') }}</th>
                        <th>{{ __('media_requests_reports.stats.col_working') }}</th>
                        <th>{{ __('media_requests_reports.stats.col_holding') }}</th>
                    </x-slot:head>
                    @foreach ($s['people'] as $person)
                        <tr wire:key="person-{{ $person['user']->id }}">
                            <x-ui.data-table.cell :label="__('media_requests_reports.stats.col_person')">
                                <span class="font-semibold">{{ $person['user']->name }}</span>
                                @if ($person['skills'] !== [])
                                    <span class="type-meta text-secondary-medium dark:text-ink-muted">· {{ collect($person['skills'])->map(fn (string $skill): string => __('media_requests_reports.specialties.'.$skill))->implode('، ') }}</span>
                                @endif
                            </x-ui.data-table.cell>
                            <x-ui.data-table.cell :label="__('media_requests_reports.stats.col_delivered')" numeric>{{ $person['delivered'] }}</x-ui.data-table.cell>
                            <x-ui.data-table.cell :label="__('media_requests_reports.stats.col_on_time')" numeric>{{ $person['timed'] > 0 ? $share($person['onTime'], $person['timed']).'%' : '—' }}</x-ui.data-table.cell>
                            <x-ui.data-table.cell :label="__('media_requests_reports.stats.col_early')" numeric>{{ $person['early'] }}</x-ui.data-table.cell>
                            <x-ui.data-table.cell :label="__('media_requests_reports.stats.col_returned')" numeric>{{ $person['returned'] }}</x-ui.data-table.cell>
                            <x-ui.data-table.cell :label="__('media_requests_reports.stats.col_working')" numeric>{{ $person['working'] }}</x-ui.data-table.cell>
                            <x-ui.data-table.cell :label="__('media_requests_reports.stats.col_holding')" numeric>{{ $person['holding'] }}</x-ui.data-table.cell>
                        </tr>
                    @endforeach
                </x-ui.data-table>
                <p class="type-meta text-secondary-medium dark:text-ink-muted">{{ __('media_requests_reports.stats.people_hint') }}</p>
            @endif
        </section>
    </div>
</x-desk.register>
