<?php

use Flux\Flux;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Modules\Core\Models\Program;
use Modules\MediaRequests\Exceptions\InvalidMediaRequestTransition;
use Modules\MediaRequests\Models\MediaRequest;
use Modules\MediaRequests\Support\MediaCatalog;
use Modules\MediaRequests\Support\MediaLists;
use Modules\MediaRequests\Support\MediaRequestWorkflow;
use Modules\MediaRequests\Support\MediaTeam;

/*
 * The media team's board: every open request by stage, plus what was delivered
 * in the last 30 days. Only the team and the media manager open it. Requests
 * of the viewer's own field come first in each column. A card may be claimed
 * or started in place; both go through MediaRequestWorkflow, which authorises.
 */
new #[Layout('layouts::desk'), Title('media_requests_lists.board.title')] class extends Component {
    private const int Limit = 500;

    /** '' everyone, 'me', 'none' (not assigned) or an employee id. */
    #[Url(except: '')]
    public string $assignee = '';

    #[Url(except: '')]
    public string $service = '';

    #[Url(except: '')]
    public string $program = '';

    #[Url(except: '')]
    public string $priority = '';

    /** One field only (design, photo, video, montage). */
    #[Url(except: '')]
    public string $field = '';

    public function mount(): void
    {
        $team = app(MediaTeam::class);

        abort_unless($team->isMember(auth()->user()) || $team->canManage(auth()->user()), 403);

        $this->normaliseFilters();
    }

    public function updated(string $property): void
    {
        $this->normaliseFilters();
    }

    public function clearFilters(): void
    {
        $this->reset(['assignee', 'service', 'program', 'priority', 'field']);
    }

    public function claim(int $requestId): void
    {
        $this->take($requestId, 'claim', 'claimed');
    }

    public function start(int $requestId): void
    {
        $this->take($requestId, 'start', 'started');
    }

    /**
     * @return array<string, string> employee id => name
     */
    #[Computed]
    public function assigneeOptions(): array
    {
        return app(MediaTeam::class)->members()
            ->filter(fn ($member): bool => $member->employee_id !== null)
            ->mapWithKeys(fn ($member): array => [(string) $member->employee_id => $member->name])
            ->all();
    }

    /**
     * @return array<string, string> service code => label
     */
    #[Computed]
    public function serviceOptions(): array
    {
        $catalog = app(MediaCatalog::class);

        return collect($catalog->services())
            ->mapWithKeys(fn (mixed $service, string $code): array => [$code => __('media_requests.services.'.$catalog->serviceKey($code))])
            ->all();
    }

    /**
     * @return array<string, string> program id => name
     */
    #[Computed]
    public function programOptions(): array
    {
        return Program::query()
            ->whereIn('id', MediaRequest::query()->onBoard()->whereNotNull('program_id')->select('program_id'))
            ->get()
            ->sortBy('name')
            ->mapWithKeys(fn (Program $program): array => [(string) $program->id => $program->name])
            ->all();
    }

    /**
     * @return array<string, Collection<int, MediaRequest>> column => cards
     */
    #[Computed]
    public function columns(): array
    {
        $user = auth()->user();
        $team = app(MediaTeam::class);
        $lists = app(MediaLists::class);
        $skills = $team->skillsOf($user);

        $requests = MediaRequest::query()
            ->with(['requester', 'assignee', 'program'])
            ->onBoard()
            ->when($this->assignee === 'me', fn ($query) => $query->where('assignee_id', $user->employee_id))
            ->when($this->assignee === 'none', fn ($query) => $query->whereNull('assignee_id'))
            ->when(ctype_digit($this->assignee), fn ($query) => $query->where('assignee_id', (int) $this->assignee))
            ->when($this->service !== '', fn ($query) => $query->where('service', $this->service))
            ->when($this->program !== '', fn ($query) => $query->where('program_id', (int) $this->program))
            ->when($this->priority === 'normal', fn ($query) => $query->where(fn ($normal) => $normal->where('priority', 'normal')->orWhereNull('priority')))
            ->when(in_array($this->priority, ['high', 'low'], true), fn ($query) => $query->where('priority', $this->priority))
            ->orderBy('needed_by')
            ->orderBy('id')
            ->limit(self::Limit)
            ->get()
            ->filter(fn (MediaRequest $request): bool => $this->field === '' || $team->specialty($request->service, $request->type) === $this->field)
            ->sortBy(fn (MediaRequest $request): int => in_array($team->specialty($request->service, $request->type), $skills, true) ? 0 : 1)
            ->values();

        $columns = [];

        foreach (MediaLists::Columns as $column) {
            $columns[$column] = new Collection;
        }

        foreach ($requests as $request) {
            if (($column = $lists->columnOf($request)) !== null) {
                $columns[$column]->push($request);
            }
        }

        return $columns;
    }

    private function normaliseFilters(): void
    {
        $validAssignee = in_array($this->assignee, ['', 'me', 'none'], true) || array_key_exists($this->assignee, $this->assigneeOptions);

        $this->assignee = $validAssignee ? $this->assignee : '';
        $this->service = array_key_exists($this->service, $this->serviceOptions) ? $this->service : '';
        $this->program = array_key_exists($this->program, $this->programOptions) ? $this->program : '';
        $this->priority = in_array($this->priority, ['high', 'normal', 'low'], true) ? $this->priority : '';
        $this->field = array_key_exists($this->field, (array) config('media-requests.specialties')) ? $this->field : '';
    }

    private function take(int $requestId, string $step, string $done): void
    {
        $request = MediaRequest::query()->findOrFail($requestId);

        try {
            app(MediaRequestWorkflow::class)->{$step}($request, auth()->user());
            Flux::toast(variant: 'success', text: __('media_requests_lists.board.'.$done));
        } catch (InvalidMediaRequestTransition) {
            Flux::toast(variant: 'danger', text: __('media_requests_lists.board.stale'));
        } catch (AuthorizationException) {
            Flux::toast(variant: 'danger', text: __('media_requests_lists.board.forbidden'));
        }

        unset($this->columns);
    }
};
?>

@php
    $columns = $this->columns;
    $lists = app(\Modules\MediaRequests\Support\MediaLists::class);
    // Phase 7 (UI_SWITCH_MEDIA): status, tags and buttons on hc-hr's own <x-status>, <x-tag> and <x-button>.
    $hcLook = (bool) config('ui-switch.media');
    $team = app(\Modules\MediaRequests\Support\MediaTeam::class);
    $catalog = app(\Modules\MediaRequests\Support\MediaCatalog::class);
    $skills = $team->skillsOf(auth()->user());
    $total = collect($columns)->sum(fn ($cards): int => $cards->count());
    $hasFilters = $assignee !== '' || $service !== '' || $program !== '' || $priority !== '' || $field !== '';
    $date = fn (?\DateTimeInterface $value): string => $value?->translatedFormat(__('formats.date')) ?? '—';
    $priorityOptions = ['high' => __('media_requests.priorities.high'), 'normal' => __('media_requests.priorities.normal'), 'low' => __('media_requests.priorities.low')];
    $assigneeLabel = match (true) {
        $assignee === 'me' => __('media_requests_lists.board.filters.me'),
        $assignee === 'none' => __('media_requests_lists.board.filters.unassigned'),
        default => $this->assigneeOptions[$assignee] ?? '',
    };
@endphp

<x-desk.register heading-id="media-board-heading" :title="__('media_requests_lists.board.title')" :count="$total">
    <x-slot:filters>
        <x-ui.filter-bar
            :chips="[
                ['label' => __('media_requests_lists.board.filters.assignee'), 'value' => $assigneeLabel, 'clear' => 'assignee'],
                ['label' => __('media_requests_lists.board.filters.service'), 'value' => $this->serviceOptions[$service] ?? '', 'clear' => 'service'],
                ['label' => __('common.program'), 'value' => $this->programOptions[$program] ?? '', 'clear' => 'program'],
                ['label' => __('media_requests_lists.board.filters.priority'), 'value' => $priorityOptions[$priority] ?? '', 'clear' => 'priority'],
                ['label' => __('media_requests_lists.board.filters.field'), 'value' => $field === '' ? '' : __('media_requests_lists.board.fields.'.$field), 'clear' => 'field'],
            ]"
        >
            <x-ui.header-filter-select id="media-board-assignee" :label="__('media_requests_lists.board.filters.assignee')" wire:model.live="assignee" :value="$assignee">
                <option value="">{{ __('media_requests_lists.board.filters.all_assignees') }}</option>
                <option value="me">{{ __('media_requests_lists.board.filters.me') }}</option>
                <option value="none">{{ __('media_requests_lists.board.filters.unassigned') }}</option>
                @foreach ($this->assigneeOptions as $employeeId => $memberName)
                    <option value="{{ $employeeId }}">{{ $memberName }}</option>
                @endforeach
            </x-ui.header-filter-select>

            <x-ui.header-filter-select id="media-board-service" :label="__('media_requests_lists.board.filters.service')" wire:model.live="service" :value="$service">
                <option value="">{{ __('media_requests_lists.board.filters.all_services') }}</option>
                @foreach ($this->serviceOptions as $serviceCode => $serviceLabel)
                    <option value="{{ $serviceCode }}">{{ $serviceLabel }}</option>
                @endforeach
            </x-ui.header-filter-select>

            <x-ui.header-filter-select id="media-board-program" :label="__('common.program')" wire:model.live="program" :value="$program">
                <option value="">{{ __('common.all_programs') }}</option>
                @foreach ($this->programOptions as $programId => $programName)
                    <option value="{{ $programId }}">{{ $programName }}</option>
                @endforeach
            </x-ui.header-filter-select>

            <x-ui.header-filter-select id="media-board-priority" :label="__('media_requests_lists.board.filters.priority')" wire:model.live="priority" :value="$priority">
                <option value="">{{ __('media_requests_lists.board.filters.all_priorities') }}</option>
                @foreach ($priorityOptions as $priorityValue => $priorityLabel)
                    <option value="{{ $priorityValue }}">{{ $priorityLabel }}</option>
                @endforeach
            </x-ui.header-filter-select>

            <x-ui.header-filter-select id="media-board-field" :label="__('media_requests_lists.board.filters.field')" wire:model.live="field" :value="$field">
                <option value="">{{ __('media_requests_lists.board.filters.all_fields') }}</option>
                @foreach (array_keys((array) config('media-requests.specialties')) as $fieldKey)
                    <option value="{{ $fieldKey }}">{{ __('media_requests_lists.board.fields.'.$fieldKey) }}</option>
                @endforeach
            </x-ui.header-filter-select>
        </x-ui.filter-bar>
    </x-slot:filters>

    @if ($hasFilters && $total === 0)
        <x-ui.empty-state icon="inbox" :heading="__('desk.register.nothing_matches')" :body="__('common.change_the_search_or_filters_and_try_again')">
            <x-slot:action>
                <x-ui.button tone="primary" icon="arrow-path" wire:click="clearFilters">{{ __('common.reset_filters') }}</x-ui.button>
            </x-slot:action>
        </x-ui.empty-state>
    @else
        <x-desk.board data-test="media-board">
            @foreach ($columns as $columnKey => $cards)
                <x-desk.board-column :label="__('media_requests_lists.board.columns.'.$columnKey)" :count="$cards->count()" :key="$columnKey" wire:key="media-column-{{ $columnKey }}">
                    @foreach ($cards as $request)
                        @php
                            $specialty = $team->specialty($request->service, $request->type);
                            $holder = $request->isOpen() ? $lists->holderName($request) : null;
                        @endphp
                        <x-desk.board-card :class="$hcLook ? 'mreq-card min-w-0' : 'mreq-card'" wire:key="media-card-{{ $request->id }}" data-test="board-card-{{ $request->id }}">
                            <a href="{{ route('media-requests.show', $request) }}" wire:navigate class="block min-w-0">
                                <strong dir="auto">{{ $request->title }}</strong>
                                <span class="dk-is" dir="ltr">{{ $request->reference }}</span>
                            </a>
                            <span class="dk-is">{{ __('media_requests.services.'.$catalog->serviceKey($request->service)) }}@if ($request->needed_by) · {{ $date($request->needed_by) }}@endif</span>
                            <span @class(['flex flex-wrap items-center gap-1', 'min-w-0' => $hcLook])>
                                @if ($hcLook)
                                    <x-status :tone="$request->status->tone()" :label="$request->status->label($request->type)" />
                                    @if ($request->priority === 'high' || ($request->rush_reason && $request->isOpen()))
                                        <x-tag variant="rush" :label="__('media_requests_lists.board.rush')" />
                                    @endif
                                    @if ($lists->isLate($request))
                                        <x-tag variant="late" :label="__('media_requests_lists.board.late')" />
                                    @endif
                                    @if ($specialty !== null && in_array($specialty, $skills, true) && $request->isOpen())
                                        <x-tag :label="__('media_requests_lists.board.yours')" />
                                    @endif
                                @else
                                <x-ui.chip :tone="$lists->chipTone($request->status)">{{ $request->status->label($request->type) }}</x-ui.chip>
                                @if ($request->priority === 'high' || ($request->rush_reason && $request->isOpen()))
                                    <x-ui.chip tone="warn" icon="bolt">{{ __('media_requests_lists.board.rush') }}</x-ui.chip>
                                @endif
                                @if ($lists->isLate($request))
                                    <x-ui.chip tone="critical" icon="clock" class="mreq-late">{{ __('media_requests_lists.board.late') }}</x-ui.chip>
                                @endif
                                @if ($specialty !== null && in_array($specialty, $skills, true) && $request->isOpen())
                                    <x-ui.tag>{{ __('media_requests_lists.board.yours') }}</x-ui.tag>
                                @endif
                                @endif
                            </span>
                            @if ($holder !== null)
                                <span class="dk-is" dir="auto">{{ __('media_requests_lists.board.with', ['name' => $holder]) }}</span>
                            @endif
                            @can('claim', $request)
                                @if ($hcLook)
                                    <x-button size="sm" icon="user" wire:click="claim({{ $request->id }})" target="claim({{ $request->id }})" data-test="claim-{{ $request->id }}">{{ __('media_requests_lists.board.claim') }}</x-button>
                                @else
                                    <x-ui.button tone="action" size="sm" wire:click="claim({{ $request->id }})" wire:loading.attr="disabled" wire:target="claim({{ $request->id }})" data-test="claim-{{ $request->id }}">{{ __('media_requests_lists.board.claim') }}</x-ui.button>
                                @endif
                            @endcan
                            @can('start', $request)
                                @if ($hcLook)
                                    <x-button size="sm" icon="play" wire:click="start({{ $request->id }})" target="start({{ $request->id }})" data-test="start-{{ $request->id }}">{{ __('media_requests_lists.board.start') }}</x-button>
                                @else
                                    <x-ui.button tone="action" size="sm" wire:click="start({{ $request->id }})" wire:loading.attr="disabled" wire:target="start({{ $request->id }})" data-test="start-{{ $request->id }}">{{ __('media_requests_lists.board.start') }}</x-ui.button>
                                @endif
                            @endcan
                        </x-desk.board-card>
                    @endforeach
                </x-desk.board-column>
            @endforeach
        </x-desk.board>
    @endif
</x-desk.register>
