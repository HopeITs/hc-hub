<?php

use App\Support\CsvExport;
use Flux\Flux;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Renderless;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use Modules\Core\Models\City;
use Modules\Core\Models\Program;
use Modules\Hr\Models\Employee;
use Modules\Inventory\Actions\Licenses\RevealLicenseKey;
use Modules\Inventory\Actions\Licenses\SaveLicense;
use Modules\Inventory\Exceptions\InvalidLicenseData;
use Modules\Inventory\Models\Asset;
use Modules\Inventory\Models\License;
use Modules\Inventory\Support\AssetAccess;
use Symfony\Component\HttpFoundation\StreamedResponse;

/*
 * The software licences register: every licence the viewer may see
 * (License::visibleTo), one page of 25, narrowed by URL-bound filters and a
 * search, with a CSV export of exactly what is filtered. Licences are created
 * and edited in a modal and written only through SaveLicense. The licence key
 * is the one secret here (D3): no query on this page selects it, no public
 * property holds a stored key, the edit field is never pre-filled, and the
 * only way out is revealKey(), a renderless call that returns one key to the
 * browser on purpose (RevealLicenseKey authorises, rate-limits and logs it).
 */
new #[Layout('layouts::desk'), Title('inventory.licenses.title')] class extends Component
{
    use WithPagination;

    private const FILTERS = ['search', 'product', 'type', 'expiry', 'needed', 'program', 'city'];

    private const EXPIRY_WINDOWS = ['expired', 'soon', 'later', 'none'];

    private const HOLDER_KINDS = ['employee', 'label', 'none'];

    /** Days ahead that count as "soon". */
    private const SOON_DAYS = 30;

    #[Url(except: '')]
    public string $search = '';

    #[Url(except: '')]
    public string $product = '';

    #[Url(except: '')]
    public string $type = '';

    #[Url(except: '')]
    public string $expiry = '';

    #[Url(except: '')]
    public string $needed = '';

    #[Url(except: '')]
    public string $program = '';

    #[Url(except: '')]
    public string $city = '';

    public bool $showLicenseModal = false;

    #[Locked]
    public ?int $editingLicenseId = null;

    /** @var array<string, mixed> */
    public array $form = [];

    public function mount(): void
    {
        Gate::authorize('viewAny', License::class);

        $this->normaliseFilters();
        $this->resetLicenseForm();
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
     * @return LengthAwarePaginator<int, License>
     */
    #[Computed]
    public function licenses(): LengthAwarePaginator
    {
        return $this->registerQuery()
            ->with($this->relations())
            ->orderBy('inventory_licenses.expires_at')
            ->orderBy('inventory_licenses.id')
            ->paginate(25);
    }

    /**
     * Every product the viewer's licences have, for the filter.
     *
     * @return list<string>
     */
    #[Computed]
    public function productOptions(): array
    {
        return array_values(License::query()->visibleTo(Auth::user())->distinct()->orderBy('product')->pluck('product')->map(fn (mixed $value): string => (string) $value)->all());
    }

    /**
     * @return list<string>
     */
    #[Computed]
    public function typeOptions(): array
    {
        return array_values(License::query()->visibleTo(Auth::user())->whereNotNull('type')->distinct()->orderBy('type')->pluck('type')->map(fn (mixed $value): string => (string) $value)->all());
    }

    /**
     * @return array<int, string>
     */
    #[Computed]
    public function programOptions(): array
    {
        return Program::options()->pluck('name', 'id')->map(fn (mixed $name): string => (string) $name)->all();
    }

    /**
     * The cities the user manages licences in: every active city for an every-city user.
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
     * A user scoped to some cities must give every licence one of them.
     */
    #[Computed]
    public function cityRequired(): bool
    {
        return $this->scopeCityIds() !== null;
    }

    /**
     * Devices of the city chosen in the form (tag only), plus the one already
     * linked. The city comes from the browser, so one outside the viewer's
     * scope offers nothing, and the linked device is read from the stored row.
     *
     * @return array<int, string>
     */
    #[Computed]
    public function assetOptions(): array
    {
        $cityId = $this->intOrNull($this->form['city_id'] ?? null);
        $scope = $this->scopeCityIds();

        if ($cityId !== null && $scope !== null && ! in_array($cityId, $scope, true)) {
            $cityId = null;
        }

        $current = $this->editingLicenseId === null ? null : $this->findVisible($this->editingLicenseId)->asset_id;

        if ($cityId === null && $current === null) {
            return [];
        }

        return Asset::query()
            ->where(fn (Builder $query) => $query->where('city_id', $cityId)->when($current !== null, fn (Builder $query) => $query->orWhere('id', $current)))
            ->orderBy('asset_tag')
            ->limit(300)
            ->pluck('asset_tag', 'id')
            ->all();
    }

    public function openCreate(): void
    {
        Gate::authorize('create', License::class);

        $this->resetLicenseForm();

        if (count($this->cityOptions) === 1) {
            $this->form['city_id'] = (string) array_key_first($this->cityOptions);
        }

        $this->showLicenseModal = true;
    }

    public function openEdit(int $licenseId): void
    {
        $license = $this->findVisible($licenseId);

        Gate::authorize('update', $license);

        $this->resetLicenseForm();
        $this->editingLicenseId = $license->id;
        $this->form = [
            'product' => $license->product,
            'type' => (string) $license->type,
            'license_key' => '',
            'expires_at' => $license->expires_at?->toDateString() ?? '',
            'city_id' => (string) $license->city_id,
            'program_id' => (string) $license->program_id,
            'asset_id' => (string) $license->asset_id,
            'holder_kind' => $license->employee_id !== null ? 'employee' : ($license->holder_label !== null ? 'label' : 'none'),
            'employee_id' => (string) $license->employee_id,
            'holder_label' => (string) $license->holder_label,
            'is_needed' => $license->is_needed,
            'notes' => (string) $license->notes,
        ];
        $this->showLicenseModal = true;
    }

    public function closeLicense(): void
    {
        $this->showLicenseModal = false;
        $this->resetLicenseForm();
    }

    public function updatedFormCityId(): void
    {
        $this->form['asset_id'] = '';
        unset($this->assetOptions);
    }

    public function updatedFormHolderKind(): void
    {
        $this->form['employee_id'] = '';
        $this->form['holder_label'] = '';
    }

    /**
     * Authorize, validate the form, then write through SaveLicense. The typed
     * key is dropped from the form as soon as it is written.
     */
    public function saveLicense(): void
    {
        $user = Auth::user();
        $license = null;
        $cityId = $this->intOrNull($this->form['city_id'] ?? null);

        if ($this->editingLicenseId === null) {
            Gate::authorize('create', License::class);
        } else {
            $license = $this->findVisible($this->editingLicenseId);
            Gate::authorize('update', $license);
        }

        if ($cityId !== null && $cityId !== $license?->city_id) {
            Gate::authorize('create', [License::class, $cityId]);
        }

        $kind = $this->form['holder_kind'] ?? 'none';

        try {
            $this->validate([
                'form.product' => ['required', 'string', 'max:100'],
                'form.type' => ['nullable', 'string', 'max:50'],
                'form.license_key' => [Rule::requiredIf($license === null), 'nullable', 'string', 'max:2000'],
                'form.expires_at' => ['nullable', 'date'],
                'form.city_id' => [Rule::requiredIf($this->cityRequired), 'nullable', 'integer', Rule::exists(City::class, 'id')],
                'form.program_id' => ['nullable', 'integer', Rule::exists(Program::class, 'id')],
                'form.asset_id' => ['nullable', 'integer', Rule::exists(Asset::class, 'id')],
                'form.holder_kind' => ['required', Rule::in(self::HOLDER_KINDS)],
                'form.employee_id' => [Rule::requiredIf($kind === 'employee'), Rule::prohibitedIf($kind !== 'employee'), 'nullable', 'integer', Rule::exists(Employee::class, 'id')],
                'form.holder_label' => [Rule::requiredIf($kind === 'label'), Rule::prohibitedIf($kind !== 'label'), 'nullable', 'string', 'max:150'],
                'form.is_needed' => ['boolean'],
                'form.notes' => ['nullable', 'string', 'max:5000'],
            ], [
                'form.license_key.required' => __('inventory.licenses.errors.key_missing'),
                'form.license_key.max' => __('inventory.licenses.errors.key_missing'),
                'form.city_id.required' => __('inventory.licenses.form.validation.city_required'),
                'form.employee_id.required' => __('inventory.licenses.form.validation.employee_required'),
                'form.employee_id.prohibited' => __('inventory.licenses.errors.holder_both'),
                'form.holder_label.required' => __('inventory.licenses.form.validation.label_required'),
                'form.holder_label.prohibited' => __('inventory.licenses.errors.holder_both'),
            ]);
        } catch (ValidationException $invalid) {
            // A rejected key must not stay in the public component state: it is typed again.
            $this->form['license_key'] = '';

            throw $invalid;
        }

        try {
            app(SaveLicense::class)->handle($user, $this->form, $license);
        } catch (InvalidLicenseData $refused) {
            $this->form['license_key'] = '';
            $this->addError('form.'.($refused->field === 'holder' ? 'holder_kind' : $refused->field), $refused->getMessage());

            return;
        }

        Flux::toast(variant: 'success', text: __($license === null ? 'inventory.licenses.form.toasts.created' : 'inventory.licenses.form.toasts.updated'));

        $this->closeLicense();
    }

    /**
     * Show one licence's key, on purpose. Renderless: nothing is re-drawn and
     * the key is returned to the caller only, never stored on the component.
     * Returns an empty string (and a toast) when the user has shown too many.
     */
    #[Renderless]
    public function revealKey(int $licenseId): string
    {
        Gate::authorize('viewAny', License::class);

        $license = $this->findVisible($licenseId, withKey: true);

        try {
            return app(RevealLicenseKey::class)->handle(Auth::user(), $license);
        } catch (ValidationException $tooMany) {
            Flux::toast(variant: 'danger', text: (string) collect($tooMany->errors())->flatten()->first());

            return '';
        }
    }

    public function exportCsv(): StreamedResponse
    {
        Gate::authorize('viewAny', License::class);

        $headings = [
            __('inventory.licenses.columns.product'), __('inventory.licenses.columns.type'),
            __('inventory.licenses.columns.expires_at'), __('inventory.licenses.columns.holder'),
            __('inventory.licenses.export_columns.city'), __('inventory.licenses.export_columns.program'),
            __('inventory.licenses.export_columns.device'), __('inventory.licenses.export_columns.needed'),
            __('inventory.licenses.export_columns.notes'),
        ];
        $programs = Program::namesById();

        $rows = $this->registerQuery()
            ->with($this->relations())
            ->orderBy('inventory_licenses.expires_at')
            ->orderBy('inventory_licenses.id')
            ->lazy(200)
            ->map(fn (License $license): array => [
                $license->product,
                $license->type,
                $license->expires_at?->toDateString(),
                $license->holderName(),
                $license->city?->name,
                $license->program_id === null ? null : ($programs[$license->program_id] ?? null),
                $license->asset?->asset_tag,
                __($license->is_needed ? 'common.yes' : 'common.no'),
                $license->notes,
            ]);

        return CsvExport::download('licenses_'.now()->format('Y-m-d').'.csv', $headings, $rows);
    }

    /**
     * The register's rows: every column but the key.
     *
     * @return Builder<License>
     */
    protected function registerQuery(): Builder
    {
        $today = now()->startOfDay();

        return License::query()
            ->select(array_map(fn (string $column): string => 'inventory_licenses.'.$column, License::COLUMNS))
            ->visibleTo(Auth::user())
            ->search($this->search)
            ->when($this->product !== '', fn (Builder $query) => $query->where('inventory_licenses.product', $this->product))
            ->when($this->type !== '', fn (Builder $query) => $query->where('inventory_licenses.type', $this->type))
            ->when($this->program !== '', fn (Builder $query) => $query->where('inventory_licenses.program_id', (int) $this->program))
            ->when($this->city !== '', fn (Builder $query) => $query->where('inventory_licenses.city_id', (int) $this->city))
            ->when($this->needed !== '', fn (Builder $query) => $query->where('inventory_licenses.is_needed', $this->needed === 'yes'))
            ->when($this->expiry === 'expired', fn (Builder $query) => $query->where('inventory_licenses.expires_at', '<', $today->toDateString()))
            ->when($this->expiry === 'soon', fn (Builder $query) => $query->expiringWithin(self::SOON_DAYS))
            ->when($this->expiry === 'later', fn (Builder $query) => $query->where('inventory_licenses.expires_at', '>', $today->addDays(self::SOON_DAYS)->toDateString()))
            ->when($this->expiry === 'none', fn (Builder $query) => $query->whereNull('inventory_licenses.expires_at'));
    }

    /**
     * One licence the viewer may see, without its key unless $withKey.
     */
    protected function findVisible(int $licenseId, bool $withKey = false): License
    {
        $query = License::query()->visibleTo(Auth::user());

        if (! $withKey) {
            $query->select(array_map(fn (string $column): string => 'inventory_licenses.'.$column, License::COLUMNS));
        }

        return $query->findOrFail($licenseId);
    }

    /**
     * @return list<string>
     */
    protected function relations(): array
    {
        return [
            'city:id,name_en,name_ar',
            'asset:id,asset_tag',
            'employee:'.implode(',', Employee::NameColumns),
        ];
    }

    /**
     * The cities the user holds `inventory.licenses.manage` in; null means every city.
     *
     * @return list<int>|null
     */
    protected function scopeCityIds(): ?array
    {
        return app(AssetAccess::class)->cityIds(Auth::user(), 'inventory.licenses.manage');
    }

    protected function intOrNull(mixed $value): ?int
    {
        return $value === null || $value === '' ? null : (int) $value;
    }

    protected function resetLicenseForm(): void
    {
        $this->resetValidation();
        $this->editingLicenseId = null;
        $this->form = [
            'product' => '', 'type' => '', 'license_key' => '', 'expires_at' => '', 'city_id' => '', 'program_id' => '',
            'asset_id' => '', 'holder_kind' => 'none', 'employee_id' => '', 'holder_label' => '', 'is_needed' => true, 'notes' => '',
        ];
        unset($this->assetOptions);
    }

    /**
     * Blank every filter value that is not on offer (a forced query string).
     */
    protected function normaliseFilters(): void
    {
        unset($this->cityOptions, $this->productOptions, $this->typeOptions);

        if ($this->product !== '' && ! in_array($this->product, $this->productOptions, true)) {
            $this->product = '';
        }

        if ($this->type !== '' && ! in_array($this->type, $this->typeOptions, true)) {
            $this->type = '';
        }

        if ($this->expiry !== '' && ! in_array($this->expiry, self::EXPIRY_WINDOWS, true)) {
            $this->expiry = '';
        }

        if ($this->needed !== '' && ! in_array($this->needed, ['yes', 'no'], true)) {
            $this->needed = '';
        }

        if ($this->program !== '' && ! array_key_exists((int) $this->program, $this->programOptions)) {
            $this->program = '';
        }

        if ($this->city !== '' && ! array_key_exists((int) $this->city, $this->cityOptions)) {
            $this->city = '';
        }
    }
};
?>

@php
    $licenses = $this->licenses;
    $hasFilters = $search !== '' || $product !== '' || $type !== '' || $expiry !== '' || $needed !== '' || $program !== '' || $city !== '';
    $moreActive = count(array_filter([$type, $needed, $program]));
@endphp

<x-desk.register class="@container/directory" heading-id="inventory-licenses-heading" :title="__('inventory.licenses.title')" :count="$licenses->total()">
    <x-slot:filters>
        <x-ui.filter-bar
            :moreActive="$moreActive"
            :chips="[
                ['label' => __('inventory.licenses.search'), 'value' => $search, 'clear' => 'search'],
                ['label' => __('inventory.licenses.filters.product'), 'value' => $product, 'clear' => 'product'],
                ['label' => __('inventory.licenses.filters.expiry'), 'value' => $expiry === '' ? '' : __('inventory.licenses.expiry.'.$expiry), 'clear' => 'expiry'],
                ['label' => __('common.city'), 'value' => $this->cityOptions[(int) $city] ?? '', 'clear' => 'city'],
                ['label' => __('inventory.licenses.filters.type'), 'value' => $type, 'clear' => 'type'],
                ['label' => __('inventory.licenses.filters.needed'), 'value' => $needed === '' ? '' : __('inventory.licenses.needed.'.$needed), 'clear' => 'needed'],
                ['label' => __('inventory.licenses.export_columns.program'), 'value' => $this->programOptions[(int) $program] ?? '', 'clear' => 'program'],
            ]"
        >
            <x-slot:search>
                <x-desk.register-search id="inventory-license-search" :label="__('inventory.licenses.search')" :placeholder="__('inventory.licenses.search_placeholder')" wire:model.live.debounce.300ms="search" />
            </x-slot:search>

            <x-ui.header-filter-select id="inventory-license-product" :label="__('inventory.licenses.filters.product')" wire:model.live="product" :value="$product">
                <option value="">{{ __('inventory.licenses.filters.all_products') }}</option>
                @foreach ($this->productOptions as $productName)
                    <option value="{{ $productName }}">{{ $productName }}</option>
                @endforeach
            </x-ui.header-filter-select>

            <x-ui.header-filter-select id="inventory-license-expiry" :label="__('inventory.licenses.filters.expiry')" wire:model.live="expiry" :value="$expiry">
                <option value="">{{ __('inventory.licenses.filters.all_expiry') }}</option>
                @foreach (['expired', 'soon', 'later', 'none'] as $window)
                    <option value="{{ $window }}">{{ __('inventory.licenses.expiry.'.$window) }}</option>
                @endforeach
            </x-ui.header-filter-select>

            @if (count($this->cityOptions) > 1)
                <x-ui.header-filter-select id="inventory-license-city" :label="__('common.city')" wire:model.live="city" :value="$city">
                    <option value="">{{ __('inventory.licenses.filters.all_cities') }}</option>
                    @foreach ($this->cityOptions as $cityId => $cityName)
                        <option value="{{ $cityId }}">{{ $cityName }}</option>
                    @endforeach
                </x-ui.header-filter-select>
            @endif

            <x-slot:more>
                <x-ui.header-filter-select id="inventory-license-type" :label="__('inventory.licenses.filters.type')" wire:model.live="type" :value="$type">
                    <option value="">{{ __('inventory.licenses.filters.all_types') }}</option>
                    @foreach ($this->typeOptions as $typeName)
                        <option value="{{ $typeName }}">{{ $typeName }}</option>
                    @endforeach
                </x-ui.header-filter-select>

                <x-ui.header-filter-select id="inventory-license-needed" :label="__('inventory.licenses.filters.needed')" wire:model.live="needed" :value="$needed">
                    <option value="">{{ __('inventory.licenses.filters.all_needed') }}</option>
                    @foreach (['yes', 'no'] as $neededKind)
                        <option value="{{ $neededKind }}">{{ __('inventory.licenses.needed.'.$neededKind) }}</option>
                    @endforeach
                </x-ui.header-filter-select>

                <x-ui.header-filter-select id="inventory-license-program" :label="__('inventory.licenses.export_columns.program')" wire:model.live="program" :value="$program">
                    <option value="">{{ __('inventory.licenses.filters.all_programs') }}</option>
                    @foreach ($this->programOptions as $programId => $programName)
                        <option value="{{ $programId }}">{{ $programName }}</option>
                    @endforeach
                </x-ui.header-filter-select>
            </x-slot:more>
        </x-ui.filter-bar>
    </x-slot:filters>

    <x-slot:actions>
        <x-button variant="outline" icon="arrow-down-tray" wire:click="exportCsv" target="exportCsv" data-test="export-licenses">{{ __('inventory.licenses.export') }}</x-button>
        @can('create', License::class)
            <x-button variant="primary" icon="plus" wire:click="openCreate" data-test="create-license" data-quick-create>{{ __('inventory.licenses.add') }}</x-button>
        @endcan
    </x-slot:actions>

    @include('inventory::pages.licenses._index-table', ['licenses' => $licenses, 'hasFilters' => $hasFilters])

    @include('inventory::pages.licenses._index-license-modal')
</x-desk.register>
