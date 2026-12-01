{{--
    Below the plans list: the CEO summary for the General Manager (one row
    per approved plan: activities done and late, units held against the plan
    so far, people reached in the latest month, status per governorate); for
    everyone else, the grid of every centre's monthly updates and where each
    one stands (the MEAL manager's view), plus the open follow-up tasks.
--}}
@php
    $executions = $this->approvedExecutions;
    $today = \Carbon\CarbonImmutable::today();
    $isCeo = auth()->user()->hasRole('General Manager') && ! auth()->user()->hasRole('Super Admin');
    $cellTone = fn (?\Modules\Tracking\Models\PlanUpdate $update, \Carbon\CarbonImmutable $month): array => match (true) {
        $update === null || $update->status === \Modules\Tracking\Enums\PlanUpdateStatus::Draft => $today->gt(\Modules\Tracking\Support\PlanCalendar::dueDateOf($month)) ? ['critical', __('annual_plans.up.late')] : ($today->gte($month->addMonth()) ? ['warn', __('annual_plans.grid.due')] : ['neutral', '·']),
        $update->status === \Modules\Tracking\Enums\PlanUpdateStatus::Sent => ['warn', __('annual_plans.grid.officer')],
        $update->status === \Modules\Tracking\Enums\PlanUpdateStatus::OfficerApproved => ['warn', __('annual_plans.grid.meal')],
        $update->status === \Modules\Tracking\Enums\PlanUpdateStatus::Reviewed => ['active', __('annual_plans.grid.pm')],
        $update->status === \Modules\Tracking\Enums\PlanUpdateStatus::Seen => ['good', '✓'],
        $update->status === \Modules\Tracking\Enums\PlanUpdateStatus::Returned => ['critical', __('annual_plans.grid.returned')],
    };
@endphp

@if ($executions !== [])
    @if ($isCeo)
        <x-ui.panel data-ceo-summary>
            <div class="flex flex-col gap-4 p-5">
                <div>
                    <h2 class="text-lg font-bold">{{ __('annual_plans.grid.ceo_title') }}</h2>
                    <p class="text-sm text-desk-ink-2">{{ __('annual_plans.grid.ceo_intro') }}</p>
                </div>
                <x-ui.data-table :caption="__('annual_plans.grid.ceo_title')">
                    <x-slot:head>
                        <th>{{ __('annual_plans.wf.col_plan') }}</th>
                        <th>{{ __('annual_plans.grid.col_done') }}</th>
                        <th>{{ __('annual_plans.grid.col_late') }}</th>
                        <th>{{ __('annual_plans.grid.col_units') }}</th>
                        <th>{{ __('annual_plans.grid.col_people') }}</th>
                        <th>{{ __('annual_plans.grid.col_governorates') }}</th>
                    </x-slot:head>
                    @foreach ($executions as $execution)
                        @php
                            $plan = $execution->plan; $held = 0; $planned = 0; $people = 0; $late = 0; $byCity = [];
                            foreach ($plan->items as $item) {
                                $isLate = false;
                                foreach ($execution->projects() as $centre) {
                                    if (! in_array(\Modules\Tracking\Support\MealCoverage::cityIdOf($centre), $item->cityIds(), true)) { continue; }
                                    $held += $execution->held($centre, $item); $planned += $execution->plannedToDate($centre, $item);
                                    $key = $execution->status($centre, $item)['key'];
                                    $city = \Modules\Tracking\Support\MealCoverage::cityIdOf($centre);
                                    $byCity[$city] = max($byCity[$city] ?? 0, match ($key) { 'late', 'cancelled' => 2, 'suspended' => 1, default => 0 });
                                    $isLate = $isLate || $key === 'late';
                                }
                                $late += $isLate ? 1 : 0;
                            }
                            foreach ($execution->projects() as $centre) {
                                $latest = $execution->updates()->filter(fn ($u) => $u->project_id === $centre->id && $u->status->isOnThePlan())->sortByDesc('month')->first();
                                $people += (int) $latest?->males + (int) $latest?->females;
                            }
                            $cityNames = \Modules\Tracking\Support\ActivityPlanScope::cityNames(array_keys($byCity));
                        @endphp
                        <tr wire:key="ceo-{{ $plan->id }}">
                            <x-ui.data-table.cell :label="__('annual_plans.wf.col_plan')"><b dir="auto">{{ $plan->proposal->name }}</b><span class="block text-xs text-desk-ink-3">{{ $plan->program?->name }}</span></x-ui.data-table.cell>
                            <x-ui.data-table.cell :label="__('annual_plans.grid.col_done')" numeric>{{ $plan->items->filter(fn ($item) => $execution->isDoneEverywhere($item))->count() }} / {{ $plan->items->count() }}</x-ui.data-table.cell>
                            <x-ui.data-table.cell :label="__('annual_plans.grid.col_late')" numeric>{{ $late }}</x-ui.data-table.cell>
                            <x-ui.data-table.cell :label="__('annual_plans.grid.col_units')" numeric>{{ $planned > 0 ? round($held / $planned * 100).'%' : '—' }}</x-ui.data-table.cell>
                            <x-ui.data-table.cell :label="__('annual_plans.grid.col_people')" numeric>{{ $people }}</x-ui.data-table.cell>
                            <x-ui.data-table.cell :label="__('annual_plans.grid.col_governorates')">
                                <span class="flex flex-wrap gap-1">
                                    @foreach ($byCity as $city => $level)
                                        <x-ui.chip :tone="['good', 'warn', 'critical'][$level]">{{ $cityNames[$city] ?? $city }}: {{ [__('annual_plans.live.status_on_track'), __('annual_plans.live.status_suspended'), __('annual_plans.grid.late_word')][$level] }}</x-ui.chip>
                                    @endforeach
                                </span>
                            </x-ui.data-table.cell>
                        </tr>
                    @endforeach
                </x-ui.data-table>
            </div>
        </x-ui.panel>
    @else
        <x-ui.panel data-updates-grid>
            <div class="flex flex-col gap-4 p-5">
                <div>
                    <h2 class="text-lg font-bold">{{ __('annual_plans.grid.title') }}</h2>
                    <p class="text-sm text-desk-ink-2">{{ __('annual_plans.grid.intro') }}</p>
                </div>
                @foreach ($executions as $execution)
                    @php $months = $execution->calendar->months(); @endphp
                    <div class="flex flex-col gap-2" wire:key="grid-{{ $execution->plan->id }}">
                        <h3 class="type-label text-desk-ink-3" dir="auto">{{ $execution->plan->proposal->name }} · {{ $execution->plan->program?->name }}</h3>
                        <div class="overflow-x-auto rounded-lg border border-desk-line p-2.5">
                            {{-- The column count is the plan's number of months, so the template is data. --}}
                            <div class="grid min-w-160 items-center gap-1 text-xs" style="grid-template-columns: 190px repeat({{ count($months) }}, minmax(0, 1fr))">
                                <span class="p-1.5 text-start font-bold text-desk-ink-3">{{ __('annual_plans.up.col_centre') }}</span>
                                @foreach ($months as $month)<span class="p-1.5 text-center font-bold text-desk-ink-3">{{ $month->translatedFormat('M') }}</span>@endforeach
                                @foreach ($execution->projects() as $centre)
                                    <span class="p-1.5 text-start font-semibold text-desk-ink" dir="auto">{{ $centre->name }}</span>
                                    @foreach ($months as $month)
                                        @php $update = $execution->update($centre, $month); [$tone, $text] = $cellTone($update, $month); @endphp
                                        <span class="p-1.5 text-center">@if ($month->lte($today))<a href="{{ route('plan-updates.show', [$execution->plan, $centre, $month->format('Y-m')]) }}" wire:navigate><x-ui.chip :tone="$tone">{{ $text }}@if ($execution->calendar->isQuarterEnd($month)) · {{ __('annual_plans.grid.quarter_short') }}@endif</x-ui.chip></a>@endif</span>
                                    @endforeach
                                @endforeach
                            </div>
                        </div>
                    </div>
                @endforeach
                <p class="text-xs text-desk-ink-3">{{ __('annual_plans.grid.legend') }}</p>

                @php $tasks = $this->followUpTasks; @endphp
                @if ($tasks->isNotEmpty())
                    <div class="flex flex-col gap-2" data-follow-up-tasks>
                        <h3 class="type-label text-desk-ink-3">{{ __('annual_plans.grid.tasks_title') }}</h3>
                        @foreach ($tasks as $task)
                            <a class="flex flex-wrap items-center gap-3 rounded-lg border border-desk-line bg-paper p-3 hover:bg-tint" href="{{ route('tasks.show', $task) }}" wire:navigate wire:key="task-{{ $task->id }}">
                                <x-ui.chip :tone="$task->status === \Modules\Tracking\Enums\TaskStatus::Done ? 'good' : ($task->due_date?->isPast() ? 'critical' : 'warn')">{{ $task->status === \Modules\Tracking\Enums\TaskStatus::Done ? $task->status->label() : __('annual_plans.up.due_on', ['date' => $task->due_date?->translatedFormat('j M')]) }}</x-ui.chip>
                                <b class="min-w-0 flex-1" dir="auto">{{ $task->title }}</b>
                            </a>
                        @endforeach
                    </div>
                @endif
            </div>
        </x-ui.panel>
    @endif
@endif
