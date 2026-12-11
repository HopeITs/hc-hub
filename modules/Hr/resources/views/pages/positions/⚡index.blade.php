<?php

use App\Support\XlsxExport;
use Flux\Flux;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use Modules\Core\Models\Center;
use Modules\Core\Models\City;
use Modules\Core\Models\Program;
use Modules\Hr\Actions\Positions\DeletePosition;
use Modules\Hr\Actions\Positions\TogglePosition;
use Modules\Hr\Livewire\Concerns\Positions\ManagesPositionForm;
use Modules\Hr\Models\Department;
use Modules\Hr\Models\Position;
use Modules\Hr\Support\Employees\HrAccess;
use Symfony\Component\HttpFoundation\StreamedResponse;

new #[Layout('layouts::desk'), Title('hr_positions.titles.index')] class extends Component {
    use ManagesPositionForm;
    use WithPagination;

    private const FILTERS = ['search', 'status', 'city', 'program', 'department', 'seats'];

    #[Url(except: '')]
    public string $search = '';

    #[Url(except: 'active')]
    public string $status = 'active';

    #[Url(except: '')]
    public string $city = '';

    #[Url(except: '')]
    public string $program = '';

    #[Url(except: '')]
    public string $department = '';

    /** '' every position, 'open' only positions with a free seat. */
    #[Url(except: '')]
    public string $seats = '';

    public bool $showConfirmModal = false;

    #[Locked]
    public string $confirming = '';

    #[Locked]
    public ?int $confirmingId = null;

    #[Locked]
    public string $confirmingName = '';

    public function mount(): void
    {
        Gate::authorize('viewAny', Position::class);
    }

    public function updated(string $property): void
    {
        if (in_array($property, self::FILTERS, true)) {
            $this->resetPage();
        }
    }

    public function clearFilters(): void
    {
        $this->reset(['search', 'city', 'program', 'department', 'seats']);
        $this->resetPage();
    }

    #[Computed]
    public function positions(): LengthAwarePaginator
    {
        return $this->positionsQuery()->paginate(25);
    }

    /** The positions behind the filters, every page of them, as an .xlsx workbook. */
    public function exportXlsx(): StreamedResponse
    {
        Gate::authorize('positions.export');

        return XlsxExport::download(
            'positions_'.now()->format('Y-m-d').'.xlsx',
            [
                __('hr_employees.fields.id'), __('hr_positions.fields.title_en'), __('hr_positions.fields.title_ar'), __('common.program'),
                __('hr_positions.fields.center_id'), __('hr_positions.fields.department_id'), __('hr_positions.fields.city_id'),
                __('hr_positions.fields.job_level_id'), __('hr_positions.fields.direct_manager_id'), __('hr_positions.fields.seats'),
                __('hr_positions.fields.filled_seats'), __('hr_positions.fields.is_active'), __('hr_positions.fields.is_critical'),
            ],
            $this->positionsQuery()->lazy(200)->map(fn (Position $position): array => [
                $position->id,
                $position->title_en,
                $position->title_ar,
                Program::nameOf($position->program_id),
                $position->center_id === null ? '' : Center::nameOf($position->center_id),
                Department::nameOf((int) $position->department_id),
                City::nameOf($position->city_id),
                $position->jobLevel?->name,
                $position->directManager?->title,
                (int) $position->max_emp,
                (int) $position->exist_emp,
                __($position->is_active ? 'common.yes' : 'common.no'),
                __($position->is_critical ? 'common.yes' : 'common.no'),
            ]),
            sheetName: __('hr_positions.titles.index'),
        );
    }

    /** @return Builder<Position> */
    private function positionsQuery(): Builder
    {
        $cities = HrAccess::cityIds(Auth::user());

        return Position::query()
            ->select(['id', 'title_en', 'title_ar', 'program_id', 'city_id', 'center_id', 'department_id', 'job_level_id', 'direct_manager_id', 'max_emp', 'exist_emp', 'is_active', 'is_critical'])
            ->with(['jobLevel:id,name_en,name_ar', 'directManager:id,title_en,title_ar'])
            ->when($cities !== null, fn ($query) => $query->inCity($cities))
            ->search($this->search)
            ->when($this->status !== 'all', fn ($query) => $query->where('positions.is_active', $this->status === 'active'))
            ->when($this->city !== '', fn ($query) => $query->inCity((int) $this->city))
            ->when($this->program !== '', fn ($query) => $query->where('positions.program_id', (int) $this->program))
            ->when($this->department !== '', fn ($query) => $query->where('positions.department_id', (int) $this->department))
            ->when($this->seats === 'open', fn ($query) => $query->whereColumn('positions.exist_emp', '<', 'positions.max_emp'))
            ->orderBy(app()->getLocale() === 'ar' ? 'title_ar' : 'title_en');
    }

    /**
     * @return array<int, string>
     */
    #[Computed]
    public function cityOptions(): array
    {
        $allowed = HrAccess::cityIds(Auth::user());

        return array_filter(City::options(), fn (int $id): bool => $allowed === null || in_array($id, $allowed, true), ARRAY_FILTER_USE_KEY);
    }

    public function confirm(string $action, int $positionId): void
    {
        abort_unless(in_array($action, ['delete', 'toggle'], true), 404);

        $position = Position::query()->select(['id', 'title_en', 'title_ar', 'city_id', 'center_id', 'is_active'])->findOrFail($positionId);
        Gate::authorize($action === 'delete' ? 'delete' : 'update', $position);

        $this->confirming = $action;
        $this->confirmingId = $position->id;
        $this->confirmingName = (string) $position->title;
        $this->showConfirmModal = true;
    }

    public function cancelConfirm(): void
    {
        $this->showConfirmModal = false;
        $this->confirming = '';
        $this->confirmingId = null;
    }

    public function runConfirmed(): void
    {
        $position = Position::query()->findOrFail((int) $this->confirmingId);

        if ($this->confirming === 'delete') {
            $deleted = app(DeletePosition::class)->handle($position, Auth::user());
            Flux::toast(variant: $deleted ? 'success' : 'danger', text: $deleted ? __('hr_positions.toasts.deleted') : __('hr_positions.toasts.delete_blocked'));
        } else {
            app(TogglePosition::class)->handle($position, Auth::user());
            Flux::toast(variant: 'success', text: __('hr_positions.toasts.status_changed'));
        }

        $this->cancelConfirm();
        unset($this->positions);
    }
};
?>

@php
    $positions = $this->positions;
    $hasFilters = $search !== '' || $city !== '' || $program !== '' || $department !== '' || $seats !== '';
@endphp

<x-desk.register class="admin-directory @container/directory" heading-id="hr-positions-heading" :title="__('hr_positions.titles.index')" :count="$positions->total()">
    <x-slot:search>
        <x-desk.register-search id="hr-position-search" :label="__('hr_positions.search')" :placeholder="__('hr_positions.search_placeholder')" wire:model.live.debounce.300ms="search" />
    </x-slot:search>

    <x-slot:filters>
        <x-ui.header-filter-select id="hr-position-status" :label="__('common.status')" wire:model.live="status" :value="$status">
            <option value="active">{{ __('hr_positions.status.active') }}</option>
            <option value="inactive">{{ __('hr_positions.status.inactive') }}</option>
            <option value="all">{{ __('hr_positions.status.all') }}</option>
        </x-ui.header-filter-select>
        <x-ui.header-filter-select id="hr-position-seats" :label="__('hr_positions.fields.seats')" wire:model.live="seats" :value="$seats">
            <option value="">{{ __('hr_positions.filters.any_seats') }}</option>
            <option value="open">{{ __('hr_positions.filters.open_seats') }}</option>
        </x-ui.header-filter-select>
        @if (count($this->cityOptions) > 1)
            <x-ui.header-filter-select id="hr-position-city" :label="__('common.city')" wire:model.live="city" :value="$city">
                <option value="">{{ __('hr_employees.filters.all_cities') }}</option>
                @foreach ($this->cityOptions as $cityId => $cityName)
                    <option value="{{ $cityId }}">{{ $cityName }}</option>
                @endforeach
            </x-ui.header-filter-select>
        @endif
        <x-ui.header-filter-select id="hr-position-program" :label="__('common.program')" wire:model.live="program" :value="$program">
            <option value="">{{ __('common.all_programs') }}</option>
            @foreach (Program::namesById() as $programId => $programName)
                <option value="{{ $programId }}">{{ $programName }}</option>
            @endforeach
        </x-ui.header-filter-select>
        <x-ui.header-filter-select id="hr-position-department" :label="__('hr_positions.fields.department_id')" wire:model.live="department" :value="$department">
            <option value="">{{ __('hr_employees.filters.all_departments') }}</option>
            @foreach (Department::options() as $departmentOption)
                <option value="{{ $departmentOption->id }}">{{ $departmentOption->name }}</option>
            @endforeach
        </x-ui.header-filter-select>
    </x-slot:filters>

    <x-slot:actions>
        @can('positions.view')
            <x-button variant="quiet" icon="users" :href="route('hr.positions.team')" wire:navigate>{{ __('hr_positions.titles.team') }}</x-button>
        @endcan
        @can('positions.view-replacements')
            <x-button variant="quiet" icon="exclamation-triangle" :href="route('hr.positions.critical')" wire:navigate data-test="critical-positions">{{ __('hr_positions.critical.title') }}</x-button>
        @endcan
        @can('positions.export')
            <x-ui.action-menu data-test="positions-more">
                <flux:menu.item icon="arrow-down-tray" wire:click="exportXlsx" data-test="export-positions">{{ __('common.export_excel') }}</flux:menu.item>
            </x-ui.action-menu>
        @endcan
        @can('create', \Modules\Hr\Models\Position::class)
            <x-button variant="primary" icon="plus" wire:click="openPosition" data-test="create-position" data-quick-create>{{ __('hr_positions.actions.add') }}</x-button>
        @endcan
    </x-slot:actions>

    @if ($positions->isEmpty())
        <x-center-empty-state icon="briefcase" :title="__('hr_positions.empty.heading')" :description="$hasFilters ? __('common.change_the_search_or_filters_and_try_again') : __('hr_positions.empty.body')">
            @if ($hasFilters)
                <x-slot:action>
                    <x-button variant="primary" icon="arrow-path" wire:click="clearFilters">{{ __('common.reset_filters') }}</x-button>
                </x-slot:action>
            @endif
        </x-center-empty-state>
    @else
        @php
            $muted = 'text-secondary-medium dark:text-ink-muted';
            $canUpdate = auth()->user()->can('positions.update');
            $canDelete = auth()->user()->can('positions.delete');
            $canSeeCritical = auth()->user()->can('positions.view-replacements');
            $canHire = \Modules\Hr\Support\Recruitment\Access::hasActivePermission(auth()->user(), 'recruitment-requests.view')
                && \Modules\Hr\Support\Recruitment\Access::hasActivePermission(auth()->user(), 'recruitment-requests.manage');
        @endphp
        <x-ui.data-table loading-target="search,status,seats,city,program,department,gotoPage,nextPage,previousPage,clearFilters" :caption="__('hr_positions.titles.index')">
            <x-slot:head>
                <th>{{ __('hr_positions.fields.title') }}</th>
                <th>{{ __('common.program') }}</th>
                <th>{{ __('hr_positions.fields.center_id') }}</th>
                <th class="w-40">{{ __('hr_positions.fields.job_level_id') }}</th>
                <th class="w-28">{{ __('hr_positions.fields.seats') }}</th>
                <th class="w-40"><span class="sr-only">{{ __('common.actions') }}</span></th>
            </x-slot:head>

            @foreach ($positions as $position)
                <tr wire:key="position-{{ $position->id }}" data-position="{{ $position->id }}" @class(['opacity-60' => ! $position->is_active])>
                    <td>
                        <span class="block font-semibold" dir="auto">{{ $position->title }}@if ($position->is_critical && $canSeeCritical) <span class="ms-1 text-xs font-semibold text-status-critical" data-critical-tag>{{ __('hr_positions.critical.critical') }}</span>@endif</span>
                        <span class="block text-xs {{ $muted }}">{{ Department::nameOf((int) $position->department_id) }}@if ($position->directManager) · {{ __('hr_positions.reports_to', ['title' => $position->directManager->title]) }}@endif</span>
                    </td>
                    <td>{{ Program::nameOf($position->program_id) }}</td>
                    <td>
                        <span class="block">{{ Center::nameOf($position->center_id) ?: '—' }}</span>
                        <span class="block text-xs {{ $muted }}">{{ City::nameOf($position->city_id) }}</span>
                    </td>
                    <td>{{ $position->jobLevel?->name ?? '—' }}</td>
                    <td class="tabular-nums">
                        <span @class(['font-semibold', 'text-status-critical' => $position->exist_emp >= $position->max_emp])>{{ (int) $position->exist_emp }} / {{ (int) $position->max_emp }}</span>
                    </td>
                    <td>
                        <span class="flex items-center justify-end gap-1">
                            @if ($canHire && $position->is_active && $position->exist_emp < $position->max_emp)
                                {{-- A position with a free seat: straight to the hiring request, position pre-filled. --}}
                                <x-button variant="ghost" size="sm" icon="user-plus" :href="route('hr.recruitment.requests.create', ['type' => \Modules\Hr\Enums\RecruitmentRequestType::FillVacancy->value, 'position_id' => $position->id])" wire:navigate :aria-label="__('hr_positions.actions.open_vacancy_name', ['name' => $position->title])" :title="__('hr_positions.actions.open_vacancy')" data-open-vacancy="{{ $position->id }}"  />
                            @endif
                            @if ($canUpdate)
                                <x-button variant="ghost" size="sm" icon="pencil-square" wire:click="openPosition({{ $position->id }})" :aria-label="__('common.edit_name', ['name' => $position->title])"  />
                                <x-button variant="ghost" size="sm" :icon="$position->is_active ? 'pause' : 'play'" wire:click="confirm('toggle', {{ $position->id }})" :aria-label="__('hr_positions.actions.toggle_name', ['name' => $position->title])"  />
                            @endif
                            @if ($canDelete)
                                <x-button variant="ghost" size="sm" icon="trash" wire:click="confirm('delete', {{ $position->id }})" :aria-label="__('common.delete_name', ['name' => $position->title])"  />
                            @endif
                        </span>
                    </td>
                </tr>
            @endforeach
        </x-ui.data-table>

        <div class="mt-3">
            <flux:pagination :paginator="$positions" scroll-to="#hr-positions-heading" />
        </div>
    @endif

    @include('hr::pages.positions._form-modal')

    <x-ui.confirm-modal
        wire:model="showConfirmModal"
        close="cancelConfirm"
        :tone="$confirming === 'delete' ? 'danger' : 'neutral'"
        :title="$confirming === 'delete' ? __('hr_positions.confirm.delete_title', ['name' => $confirmingName]) : __('hr_positions.confirm.toggle_title', ['name' => $confirmingName])"
        :message="$confirming === 'delete' ? __('hr_positions.confirm.delete_body') : __('hr_positions.confirm.toggle_body')"
        confirm="runConfirmed"
        :confirm-label="$confirming === 'delete' ? __('common.delete') : __('common.confirm')"
        confirm-test="confirm-position-action"
    />
</x-desk.register>
