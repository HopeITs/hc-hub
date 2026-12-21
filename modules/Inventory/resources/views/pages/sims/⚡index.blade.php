<?php

use App\Support\CsvExport;
use Flux\Flux;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use Modules\Core\Models\Center;
use Modules\Core\Models\City;
use Modules\Hr\Models\Employee;
use Modules\Inventory\Actions\Sims\SaveSimLine;
use Modules\Inventory\Actions\Sims\SaveSimPlan;
use Modules\Inventory\Enums\SimStatus;
use Modules\Inventory\Exceptions\InvalidSimData;
use Modules\Inventory\Models\SimLine;
use Modules\Inventory\Models\SimPlan;
use Modules\Inventory\Support\AssetAccess;
use Modules\Inventory\Support\SimNumber;
use Symfony\Component\HttpFoundation\StreamedResponse;

/*
 * The SIM lines register: every line the viewer may see (SimLine::visibleTo),
 * one page of 25, narrowed by URL-bound filters and a search, with a CSV
 * export of exactly what is filtered. Lines are created and edited in a modal
 * and the plan catalogue in a second one; both write only through SaveSimLine
 * / SaveSimPlan. The number is normalised (SimNumber) and the operator derived
 * from it. Everyone who opens the page holds `inventory.sims.manage`, so money
 * cells are plain numbers.
 */
new #[Layout('layouts::desk'), Title('inventory.sims.title')] class extends Component {
    use WithPagination;

    private const FILTERS = ['search', 'status', 'operator', 'plan', 'holder', 'city'];

    private const HOLDER_KINDS = ['employee', 'label', 'none'];

    #[Url(except: '')]
    public string $search = '';

    #[Url(except: '')]
    public string $status = '';

    #[Url(except: '')]
    public string $operator = '';

    #[Url(except: '')]
    public string $plan = '';

    #[Url(except: '')]
    public string $holder = '';

    #[Url(except: '')]
    public string $city = '';

    public bool $showLineModal = false;

    #[Locked]
    public ?int $editingLineId = null;

    /** @var array<string, string> */
    public array $form = [];

    public bool $showPlansModal = false;

    #[Locked]
    public ?int $editingPlanId = null;

    /** @var array<string, mixed> */
    public array $planForm = [];

    public function mount(): void
    {
        Gate::authorize('viewAny', SimLine::class);

        $this->normaliseFilters();
        $this->resetLineForm();
        $this->resetPlanForm();
    }

    public function updated(string $property): void
    {
        if (in_array($property, self::FILTERS, true)) {
            $this->normaliseFilters();
            $this->resetPage();
        }
    }

    public function clearFilters(): void
    {
        $this->reset(self::FILTERS);
        $this->resetPage();
    }

    /**
     * @return LengthAwarePaginator<int, SimLine>
     */
    #[Computed]
    public function lines(): LengthAwarePaginator
    {
        return $this->registerQuery()
            ->with($this->relations())
            ->orderBy('inventory_sim_lines.number')
            ->paginate(25);
    }

    /**
     * The cities the user manages lines in: every active city for an every-city user.
     *
     * @return array<int, string>
     */
    #[Computed]
    public function cityOptions(): array
    {
        $cities = City::options(withNational: false);
        $allowed = $this->scopeCityIds();

        return $allowed === null
            ? $cities
            : array_filter($cities, fn (int $id): bool => in_array($id, $allowed, true), ARRAY_FILTER_USE_KEY);
    }

    /**
     * A user scoped to some cities must give every line one of them.
     */
    #[Computed]
    public function cityRequired(): bool
    {
        return $this->scopeCityIds() !== null;
    }

    /**
     * Centers of the city chosen in the line form.
     *
     * @return array<int, string>
     */
    #[Computed]
    public function centerOptions(): array
    {
        $cityId = $this->intOrNull($this->form['city_id'] ?? null);

        return $cityId === null ? [] : Center::options($cityId);
    }

    /**
     * Every plan, for the filter: "Operator · name".
     *
     * @return array<int, string>
     */
    #[Computed]
    public function planFilterOptions(): array
    {
        return SimPlan::query()->orderBy('operator')->orderBy('name')->get(['id', 'operator', 'name'])
            ->mapWithKeys(fn (SimPlan $plan): array => [$plan->id => __('inventory.sims.operators.'.$plan->operator).' · '.$plan->name])
            ->all();
    }

    /**
     * The operator of the number typed in the line form, or null.
     */
    #[Computed]
    public function formOperator(): ?string
    {
        $number = SimNumber::normalise((string) ($this->form['number'] ?? ''));

        return $number === null ? null : SimNumber::operatorOf($number);
    }

    /**
     * Active plans of that operator, plus the plan the line already has.
     *
     * @return array<int, string>
     */
    #[Computed]
    public function formPlanOptions(): array
    {
        $operator = $this->formOperator;

        if ($operator === null) {
            return [];
        }

        $current = $this->intOrNull($this->form['plan_id'] ?? null);

        return SimPlan::query()
            ->where('operator', $operator)
            ->where(fn (Builder $query) => $query->where('is_active', true)->when($current !== null, fn (Builder $query) => $query->orWhere('id', $current)))
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();
    }

    /**
     * The catalogue, for the plans modal; not read while it is closed.
     *
     * @return Collection<int, SimPlan>
     */
    #[Computed]
    public function plans(): Collection
    {
        if (! $this->showPlansModal) {
            return new Collection;
        }

        return SimPlan::query()->withCount('lines')->orderBy('operator')->orderBy('name')->get();
    }

    public function openCreate(): void
    {
        Gate::authorize('create', SimLine::class);

        $this->resetLineForm();

        if (count($this->cityOptions) === 1) {
            $this->form['city_id'] = (string) array_key_first($this->cityOptions);
        }

        $this->showLineModal = true;
    }

    public function openEdit(int $lineId): void
    {
        $line = SimLine::query()->visibleTo(Auth::user())->findOrFail($lineId);

        Gate::authorize('update', $line);

        $this->resetLineForm();
        $this->editingLineId = $line->id;
        $this->form = [
            'number' => $line->number,
            'status' => $line->status->value,
            'account_name' => (string) $line->account_name,
            'plan_id' => (string) $line->plan_id,
            'city_id' => (string) $line->city_id,
            'center_id' => (string) $line->center_id,
            'holder_kind' => $line->employee_id !== null ? 'employee' : ($line->holder_label !== null ? 'label' : 'none'),
            'employee_id' => (string) $line->employee_id,
            'holder_label' => (string) $line->holder_label,
            'credit_limit' => (string) $line->credit_limit,
            'balance' => (string) $line->balance,
            'notes' => (string) $line->notes,
        ];
        $this->showLineModal = true;
    }

    public function closeLine(): void
    {
        $this->showLineModal = false;
        $this->resetLineForm();
    }

    public function updatedFormNumber(): void
    {
        $planId = $this->intOrNull($this->form['plan_id'] ?? null);

        if ($planId !== null && SimPlan::query()->whereKey($planId)->value('operator') !== $this->formOperator) {
            $this->form['plan_id'] = '';
        }

        unset($this->formOperator, $this->formPlanOptions);
    }

    public function updatedFormCityId(): void
    {
        $this->form['center_id'] = '';
        unset($this->centerOptions);
    }

    public function updatedFormHolderKind(): void
    {
        $this->form['employee_id'] = '';
        $this->form['holder_label'] = '';
    }

    /**
     * Authorize, validate the form, then write through SaveSimLine.
     */
    public function saveLine(): void
    {
        $user = Auth::user();
        $line = null;
        $cityId = $this->intOrNull($this->form['city_id'] ?? null);

        if ($this->editingLineId === null) {
            Gate::authorize('create', SimLine::class);
        } else {
            $line = SimLine::query()->visibleTo($user)->findOrFail($this->editingLineId);
            Gate::authorize('update', $line);
        }

        if ($cityId !== null && $cityId !== $line?->city_id) {
            Gate::authorize('create', [SimLine::class, $cityId]);
        }

        $number = SimNumber::normalise((string) ($this->form['number'] ?? ''));

        if ($number === null || SimNumber::operatorOf($number) === null) {
            $this->addError('form.number', __('inventory.sims.errors.not_a_mobile_number'));

            return;
        }

        $this->form['number'] = $number;
        $kind = $this->form['holder_kind'] ?? 'none';

        $this->validate([
            'form.number' => ['required', 'string', 'max:20', Rule::unique(SimLine::class, 'number')->ignore($this->editingLineId)],
            'form.status' => ['required', Rule::enum(SimStatus::class)],
            'form.account_name' => ['nullable', 'string', 'max:150'],
            'form.plan_id' => ['nullable', 'integer', Rule::exists(SimPlan::class, 'id')],
            'form.city_id' => [Rule::requiredIf($this->cityRequired), 'nullable', 'integer', Rule::exists(City::class, 'id')],
            'form.center_id' => ['nullable', 'integer', Rule::exists(Center::class, 'id')],
            'form.holder_kind' => ['required', Rule::in(self::HOLDER_KINDS)],
            'form.employee_id' => [Rule::requiredIf($kind === 'employee'), Rule::prohibitedIf($kind !== 'employee'), 'nullable', 'integer', Rule::exists(Employee::class, 'id')],
            'form.holder_label' => [Rule::requiredIf($kind === 'label'), Rule::prohibitedIf($kind !== 'label'), 'nullable', 'string', 'max:150'],
            'form.credit_limit' => ['nullable', 'numeric', 'min:0', 'max:99999999.99'],
            'form.balance' => ['nullable', 'numeric', 'between:-99999999.99,99999999.99'],
            'form.notes' => ['nullable', 'string', 'max:5000'],
        ], [
            'form.number.unique' => __('inventory.sims.errors.duplicate_number'),
            'form.city_id.required' => __('inventory.sims.form.validation.city_required'),
            'form.employee_id.required' => __('inventory.sims.form.validation.employee_required'),
            'form.employee_id.prohibited' => __('inventory.sims.errors.holder_both'),
            'form.holder_label.required' => __('inventory.sims.form.validation.label_required'),
            'form.holder_label.prohibited' => __('inventory.sims.errors.holder_both'),
        ]);

        try {
            app(SaveSimLine::class)->handle($user, $this->form, $line);
        } catch (InvalidSimData $refused) {
            $this->addError('form.'.($refused->field === 'holder' ? 'holder_kind' : $refused->field), $refused->getMessage());

            return;
        }

        Flux::toast(variant: 'success', text: __($line === null ? 'inventory.sims.form.toasts.created' : 'inventory.sims.form.toasts.updated'));

        $this->closeLine();
    }

    public function openPlans(): void
    {
        Gate::authorize('managePlans', SimLine::class);

        $this->resetPlanForm();
        $this->showPlansModal = true;
    }

    public function closePlans(): void
    {
        $this->showPlansModal = false;
        $this->resetPlanForm();
    }

    public function newPlan(): void
    {
        Gate::authorize('managePlans', SimLine::class);

        $this->resetPlanForm();
    }

    public function editPlan(int $planId): void
    {
        Gate::authorize('managePlans', SimLine::class);

        $plan = SimPlan::query()->findOrFail($planId);

        $this->resetPlanForm();
        $this->editingPlanId = $plan->id;
        $this->planForm = [
            'operator' => $plan->operator,
            'name' => $plan->name,
            'price' => (string) $plan->price,
            'data' => (string) $plan->data,
            'sms' => (string) $plan->sms,
            'minutes' => (string) $plan->minutes,
            'is_active' => $plan->is_active,
        ];
    }

    public function savePlan(): void
    {
        Gate::authorize('managePlans', SimLine::class);

        $this->planForm['name'] = trim((string) ($this->planForm['name'] ?? ''));
        $operator = (string) ($this->planForm['operator'] ?? '');

        $this->validate([
            'planForm.operator' => ['required', Rule::in(SimLine::OPERATORS)],
            'planForm.name' => ['required', 'string', 'max:100', Rule::unique(SimPlan::class, 'name')->where('operator', $operator)->ignore($this->editingPlanId)],
            'planForm.price' => ['nullable', 'numeric', 'min:0', 'max:99999999.99'],
            'planForm.data' => ['nullable', 'string', 'max:30'],
            'planForm.sms' => ['nullable', 'string', 'max:30'],
            'planForm.minutes' => ['nullable', 'string', 'max:30'],
            'planForm.is_active' => ['boolean'],
        ], [
            'planForm.name.unique' => __('inventory.sims.errors.duplicate_plan'),
        ]);

        $plan = $this->editingPlanId === null ? null : SimPlan::query()->findOrFail($this->editingPlanId);

        try {
            app(SaveSimPlan::class)->handle(Auth::user(), $this->planForm, $plan);
        } catch (InvalidSimData $refused) {
            $this->addError('planForm.'.$refused->field, $refused->getMessage());

            return;
        }

        Flux::toast(variant: 'success', text: __($plan === null ? 'inventory.sims.plans_modal.toasts.created' : 'inventory.sims.plans_modal.toasts.updated'));

        $this->resetPlanForm();
    }

    /**
     * Retire a plan, or bring it back: a plan is never deleted.
     */
    public function togglePlan(int $planId): void
    {
        Gate::authorize('managePlans', SimLine::class);

        $plan = SimPlan::query()->findOrFail($planId);
        $retire = $plan->is_active;

        try {
            app(SaveSimPlan::class)->handle(Auth::user(), ['is_active' => ! $retire], $plan);
        } catch (InvalidSimData $refused) {
            $this->addError('planForm.'.$refused->field, $refused->getMessage());

            return;
        }

        Flux::toast(variant: 'success', text: __($retire ? 'inventory.sims.plans_modal.toasts.retired' : 'inventory.sims.plans_modal.toasts.activated'));
    }

    public function exportCsv(): StreamedResponse
    {
        Gate::authorize('viewAny', SimLine::class);

        $headings = [
            __('inventory.sims.columns.number'), __('inventory.sims.columns.operator'),
            __('inventory.sims.columns.account_name'), __('inventory.sims.columns.status'),
            __('inventory.sims.columns.plan'), __('inventory.sims.export_columns.city'),
            __('inventory.sims.export_columns.center'), __('inventory.sims.columns.holder'),
            __('inventory.sims.columns.credit_limit'), __('inventory.sims.columns.balance'),
            __('inventory.sims.export_columns.notes'),
        ];

        $rows = $this->registerQuery()
            ->with($this->relations())
            ->orderBy('inventory_sim_lines.number')
            ->lazy(200)
            ->map(fn (SimLine $line): array => [
                $line->number,
                __('inventory.sims.operators.'.$line->operator),
                $line->account_name,
                $line->status->label(),
                $line->plan?->name,
                $line->city?->name,
                $line->center?->name,
                $line->holderName(),
                $line->credit_limit,
                $line->balance,
                $line->notes,
            ]);

        return CsvExport::download('sim_lines_'.now()->format('Y-m-d').'.csv', $headings, $rows);
    }

    /**
     * @return Builder<SimLine>
     */
    protected function registerQuery(): Builder
    {
        return SimLine::query()
            ->visibleTo(Auth::user())
            ->search($this->search)
            ->when($this->status !== '', fn (Builder $query) => $query->where('inventory_sim_lines.status', $this->status))
            ->when($this->operator !== '', fn (Builder $query) => $query->where('inventory_sim_lines.operator', $this->operator))
            ->when($this->plan !== '', fn (Builder $query) => $query->where('inventory_sim_lines.plan_id', (int) $this->plan))
            ->when($this->city !== '', fn (Builder $query) => $query->where('inventory_sim_lines.city_id', (int) $this->city))
            ->when($this->holder === 'employee', fn (Builder $query) => $query->whereNotNull('inventory_sim_lines.employee_id'))
            ->when($this->holder === 'label', fn (Builder $query) => $query->whereNull('inventory_sim_lines.employee_id')->whereNotNull('inventory_sim_lines.holder_label'))
            ->when($this->holder === 'none', fn (Builder $query) => $query->whereNull('inventory_sim_lines.employee_id')->whereNull('inventory_sim_lines.holder_label'));
    }

    /**
     * @return list<string>
     */
    protected function relations(): array
    {
        return [
            'plan:id,name',
            'city:id,name_en,name_ar',
            'center:id,name_en,name_ar',
            'employee:'.implode(',', Employee::NameColumns),
        ];
    }

    /**
     * The cities the user holds `inventory.sims.manage` in; null means every city.
     *
     * @return list<int>|null
     */
    protected function scopeCityIds(): ?array
    {
        return app(AssetAccess::class)->cityIds(Auth::user(), 'inventory.sims.manage');
    }

    protected function intOrNull(mixed $value): ?int
    {
        return $value === null || $value === '' ? null : (int) $value;
    }

    protected function resetLineForm(): void
    {
        $this->resetValidation();
        $this->editingLineId = null;
        $this->form = [
            'number' => '', 'status' => SimStatus::Active->value, 'account_name' => '', 'plan_id' => '',
            'city_id' => '', 'center_id' => '', 'holder_kind' => 'none', 'employee_id' => '', 'holder_label' => '',
            'credit_limit' => '', 'balance' => '', 'notes' => '',
        ];
        unset($this->formOperator, $this->formPlanOptions, $this->centerOptions);
    }

    protected function resetPlanForm(): void
    {
        $this->resetValidation();
        $this->editingPlanId = null;
        $this->planForm = ['operator' => SimLine::OPERATORS[0], 'name' => '', 'price' => '', 'data' => '', 'sms' => '', 'minutes' => '', 'is_active' => true];
    }

    /**
     * Blank every filter value that is not on offer (a forced query string).
     */
    protected function normaliseFilters(): void
    {
        unset($this->cityOptions, $this->planFilterOptions);

        if ($this->status !== '' && SimStatus::tryFrom($this->status) === null) {
            $this->status = '';
        }

        if ($this->operator !== '' && ! in_array($this->operator, SimLine::OPERATORS, true)) {
            $this->operator = '';
        }

        if ($this->plan !== '' && ! array_key_exists((int) $this->plan, $this->planFilterOptions)) {
            $this->plan = '';
        }

        if ($this->holder !== '' && ! in_array($this->holder, self::HOLDER_KINDS, true)) {
            $this->holder = '';
        }

        if ($this->city !== '' && ! array_key_exists((int) $this->city, $this->cityOptions)) {
            $this->city = '';
        }
    }
};
?>

@php
    $lines = $this->lines;
    $hasFilters = $search !== '' || $status !== '' || $operator !== '' || $plan !== '' || $holder !== '' || $city !== '';
    $moreActive = count(array_filter([$plan, $holder]));
@endphp

<x-desk.register class="@container/directory" heading-id="inventory-sims-heading" :title="__('inventory.sims.title')" :count="$lines->total()">
    <x-slot:filters>
        <x-ui.filter-bar
            :moreActive="$moreActive"
            :chips="[
                ['label' => __('inventory.sims.search'), 'value' => $search, 'clear' => 'search'],
                ['label' => __('common.status'), 'value' => SimStatus::tryFrom($status)?->label() ?? '', 'clear' => 'status'],
                ['label' => __('inventory.sims.columns.operator'), 'value' => $operator === '' ? '' : __('inventory.sims.operators.'.$operator), 'clear' => 'operator'],
                ['label' => __('common.city'), 'value' => $this->cityOptions[(int) $city] ?? '', 'clear' => 'city'],
                ['label' => __('inventory.sims.columns.plan'), 'value' => $this->planFilterOptions[(int) $plan] ?? '', 'clear' => 'plan'],
                ['label' => __('inventory.sims.filters.holder_kind'), 'value' => $holder === '' ? '' : __('inventory.sims.holder.'.$holder), 'clear' => 'holder'],
            ]"
        >
            <x-slot:search>
                <x-desk.register-search id="inventory-sim-search" :label="__('inventory.sims.search')" :placeholder="__('inventory.sims.search_placeholder')" wire:model.live.debounce.300ms="search" />
            </x-slot:search>

            <x-ui.header-filter-select id="inventory-sim-status" :label="__('common.status')" wire:model.live="status" :value="$status">
                <option value="">{{ __('common.all_statuses') }}</option>
                @foreach (SimStatus::cases() as $statusCase)
                    <option value="{{ $statusCase->value }}">{{ $statusCase->label() }}</option>
                @endforeach
            </x-ui.header-filter-select>

            <x-ui.header-filter-select id="inventory-sim-operator" :label="__('inventory.sims.columns.operator')" wire:model.live="operator" :value="$operator">
                <option value="">{{ __('inventory.sims.filters.all_operators') }}</option>
                @foreach (SimLine::OPERATORS as $operatorKey)
                    <option value="{{ $operatorKey }}">{{ __('inventory.sims.operators.'.$operatorKey) }}</option>
                @endforeach
            </x-ui.header-filter-select>

            @if (count($this->cityOptions) > 1)
                <x-ui.header-filter-select id="inventory-sim-city" :label="__('common.city')" wire:model.live="city" :value="$city">
                    <option value="">{{ __('inventory.sims.filters.all_cities') }}</option>
                    @foreach ($this->cityOptions as $cityId => $cityName)
                        <option value="{{ $cityId }}">{{ $cityName }}</option>
                    @endforeach
                </x-ui.header-filter-select>
            @endif

            <x-slot:more>
                <x-ui.header-filter-select id="inventory-sim-plan" :label="__('inventory.sims.columns.plan')" wire:model.live="plan" :value="$plan">
                    <option value="">{{ __('inventory.sims.filters.all_plans') }}</option>
                    @foreach ($this->planFilterOptions as $planId => $planName)
                        <option value="{{ $planId }}">{{ $planName }}</option>
                    @endforeach
                </x-ui.header-filter-select>

                <x-ui.header-filter-select id="inventory-sim-holder" :label="__('inventory.sims.filters.holder_kind')" wire:model.live="holder" :value="$holder">
                    <option value="">{{ __('inventory.sims.filters.all_holders') }}</option>
                    @foreach (['employee', 'label', 'none'] as $holderKind)
                        <option value="{{ $holderKind }}">{{ __('inventory.sims.holder.'.$holderKind) }}</option>
                    @endforeach
                </x-ui.header-filter-select>
            </x-slot:more>
        </x-ui.filter-bar>
    </x-slot:filters>

    <x-slot:actions>
        @can('managePlans', SimLine::class)
            <x-button variant="outline" icon="tag" wire:click="openPlans" data-test="open-plans">{{ __('inventory.sims.plans') }}</x-button>
        @endcan
        <x-button variant="outline" icon="arrow-down-tray" wire:click="exportCsv" target="exportCsv" data-test="export-sims">{{ __('inventory.sims.export') }}</x-button>
        @can('create', SimLine::class)
            <x-button variant="primary" icon="plus" wire:click="openCreate" data-test="create-line" data-quick-create>{{ __('inventory.sims.add') }}</x-button>
        @endcan
    </x-slot:actions>

    @include('inventory::pages.sims._index-table', ['lines' => $lines, 'hasFilters' => $hasFilters])

    @include('inventory::pages.sims._index-line-modal')

    @include('inventory::pages.sims._index-plans-modal')
</x-desk.register>
