<?php

use App\Support\CsvExport;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use Modules\Core\Models\Center;
use Modules\Core\Models\City;
use Modules\Core\Models\Program;
use Modules\Hr\Models\Employee;
use Modules\Inventory\Enums\AssetStatus;
use Modules\Inventory\Enums\CategoryGroup;
use Modules\Inventory\Enums\HolderType;
use Modules\Inventory\Models\Asset;
use Modules\Inventory\Models\Category;
use Modules\Inventory\Support\AssetAccess;
use Modules\Inventory\Support\AssetHolder;
use Modules\Inventory\Support\Desk\InventoryQueues;
use Symfony\Component\HttpFoundation\StreamedResponse;

/*
 * The asset register: every asset the viewer may see (Asset::visibleTo), one
 * page of 25, narrowed by URL-bound filters and a search, with a CSV export of
 * exactly what is filtered. Retired (sold, disposed) assets stay out until
 * "show retired" is on. The price is never selected for the list; the export
 * adds it only for a manager, and only for assets in the cities they manage.
 */
new #[Layout('layouts::desk'), Title('inventory.assets.title')] class extends Component {
    use WithPagination;

    private const FILTERS = ['search', 'city', 'center', 'program', 'group', 'category', 'status', 'holder', 'retired', 'unconfirmed'];

    private const LIST_COLUMNS = [
        'inventory_assets.id', 'inventory_assets.asset_tag', 'inventory_assets.category_id', 'inventory_assets.brand',
        'inventory_assets.model', 'inventory_assets.serial_number', 'inventory_assets.status', 'inventory_assets.city_id',
        'inventory_assets.center_id', 'inventory_assets.holder_type', 'inventory_assets.employee_id',
        'inventory_assets.department_id', 'inventory_assets.holder_label', 'inventory_assets.last_verified_at',
    ];

    #[Url(except: '')]
    public string $search = '';

    #[Url(except: '')]
    public string $city = '';

    #[Url(except: '')]
    public string $center = '';

    #[Url(except: '')]
    public string $program = '';

    #[Url(except: '')]
    public string $group = '';

    #[Url(except: '')]
    public string $category = '';

    #[Url(except: '')]
    public string $status = '';

    #[Url(except: '')]
    public string $holder = '';

    #[Url(except: false)]
    public bool $retired = false;

    /** Only assets with a hand-over nobody has confirmed (the overview links here). */
    #[Url(except: false)]
    public bool $unconfirmed = false;

    /** The rows ticked for "Add to transfer"; never trusted, the transfers page checks them again. @var list<int|string> */
    public array $selected = [];

    public function mount(): void
    {
        Gate::authorize('viewAny', Asset::class);

        $this->normaliseFilters();
    }

    public function updated(string $property): void
    {
        if (in_array($property, self::FILTERS, true)) {
            $this->normaliseFilters();
            $this->selected = [];
            $this->resetPage();
        }
    }

    public function clearFilters(): void
    {
        $this->reset(self::FILTERS);
        $this->resetPage();
    }

    /**
     * @return LengthAwarePaginator<int, Asset>
     */
    #[Computed]
    public function assets(): LengthAwarePaginator
    {
        return $this->registerQuery()
            ->select(self::LIST_COLUMNS)
            ->with($this->relations())
            ->orderBy('inventory_assets.asset_tag')
            ->orderBy('inventory_assets.id')
            ->paginate(25);
    }

    /**
     * Every active city for a user with view-all, otherwise their own cities.
     *
     * @return array<int, string>
     */
    #[Computed]
    public function cityOptions(): array
    {
        $user = Auth::user();
        $cities = City::options(withNational: false);

        if ($user->can('inventory.view-all')) {
            return $cities;
        }

        $allowed = app(AssetAccess::class)->cityIds($user, 'inventory.view-city') ?? [];

        return array_filter($cities, fn (int $id): bool => in_array($id, $allowed, true), ARRAY_FILTER_USE_KEY);
    }

    /**
     * Centers of the chosen city (or of the one city a user has).
     *
     * @return array<int, string>
     */
    #[Computed]
    public function centerOptions(): array
    {
        $cityId = $this->effectiveCityId();

        return $cityId === null ? [] : Center::options($cityId);
    }

    /**
     * @return array<int, string>
     */
    #[Computed]
    public function programOptions(): array
    {
        return Program::namesById();
    }

    /**
     * Active categories by sort, narrowed to the chosen group.
     *
     * @return array<int, string>
     */
    #[Computed]
    public function categoryOptions(): array
    {
        return Category::query()
            ->where('is_active', true)
            ->when($this->group !== '', fn (Builder $query) => $query->where('group', $this->group))
            ->orderBy('sort')
            ->orderBy('id')
            ->get(['id', 'name_en', 'name_ar'])
            ->mapWithKeys(fn (Category $category): array => [$category->id => $category->name])
            ->all();
    }

    /**
     * The statuses the filter offers; the retired ones only while they are shown.
     *
     * @return list<AssetStatus>
     */
    #[Computed]
    public function statusOptions(): array
    {
        return array_values(array_filter(
            AssetStatus::cases(),
            fn (AssetStatus $status): bool => $this->retired || ! $status->isTerminal(),
        ));
    }

    /**
     * The cities where the user manages assets (the pencil shows there); null means every city.
     * Read once: asking the policy per row would query per row.
     *
     * @return list<int>|null
     */
    #[Computed]
    public function manageCities(): ?array
    {
        return app(AssetAccess::class)->cityIds(Auth::user(), 'inventory.manage');
    }

    /**
     * The cities where the user may transfer assets out (a checkbox shows there); null means every city.
     * Read once, like manageCities.
     *
     * @return list<int>|null
     */
    #[Computed]
    public function transferCities(): ?array
    {
        return app(AssetAccess::class)->cityIds(Auth::user(), 'inventory.transfer');
    }

    /**
     * Take the ticked rows to the transfers page, which opens "Add to transfer"
     * for them after checking every id again.
     */
    public function addToTransfer(): void
    {
        Gate::authorize('viewAny', Asset::class);

        $this->validate(['selected' => ['array', 'max:200'], 'selected.*' => ['integer', 'min:1']]);

        $ids = array_values(array_unique(array_map(intval(...), $this->selected)));

        if ($ids === []) {
            return;
        }

        $this->redirectRoute('inventory.transfers.index', ['add' => implode(',', $ids)], navigate: true);
    }

    public function exportCsv(): StreamedResponse
    {
        Gate::authorize('viewAny', Asset::class);

        $user = Auth::user();
        $withPrice = $user->can('create', Asset::class);

        $headings = [
            __('inventory.assets.columns.tag'), __('inventory.assets.columns.category'),
            __('inventory.assets.export_columns.brand'), __('inventory.assets.export_columns.model'),
            __('inventory.assets.columns.serial'), __('inventory.assets.columns.status'),
            __('inventory.assets.columns.holder'), __('inventory.assets.export_columns.city'),
            __('inventory.assets.export_columns.center'), __('inventory.assets.columns.last_verified'),
        ];

        if ($withPrice) {
            $headings[] = __('inventory.assets.export_columns.purchase_price');
            $headings[] = __('inventory.assets.export_columns.currency');
        }

        $rows = $this->registerQuery()
            ->select([...self::LIST_COLUMNS, ...($withPrice ? ['inventory_assets.purchase_price', 'inventory_assets.currency'] : [])])
            ->with($this->relations())
            ->orderBy('inventory_assets.asset_tag')
            ->orderBy('inventory_assets.id')
            ->lazy(200)
            ->map(function (Asset $asset) use ($user, $withPrice): array {
                $row = [
                    $asset->asset_tag,
                    $asset->category->name,
                    $asset->brand,
                    $asset->model,
                    $asset->serial_number,
                    $asset->status->label(),
                    AssetHolder::name($asset),
                    $asset->city->name,
                    $asset->center?->name,
                    $asset->last_verified_at,
                ];

                if ($withPrice) {
                    $price = $asset->purchasePriceFor($user);
                    $row[] = $price['amount'] ?? '';
                    $row[] = $price['currency'] ?? '';
                }

                return $row;
            });

        return CsvExport::download('assets_'.now()->format('Y-m-d').'.csv', $headings, $rows);
    }

    /**
     * @return Builder<Asset>
     */
    protected function registerQuery(): Builder
    {
        return Asset::query()
            ->visibleTo(Auth::user())
            ->when(! $this->retired, fn (Builder $query) => $query->whereNotIn(
                'inventory_assets.status',
                array_map(fn (AssetStatus $status): string => $status->value, array_filter(AssetStatus::cases(), fn (AssetStatus $status): bool => $status->isTerminal())),
            ))
            ->search($this->search)
            ->when($this->city !== '', fn (Builder $query) => $query->where('inventory_assets.city_id', (int) $this->city))
            ->when($this->center !== '', fn (Builder $query) => $query->where('inventory_assets.center_id', (int) $this->center))
            ->when($this->program !== '', fn (Builder $query) => $query->where('inventory_assets.program_id', (int) $this->program))
            ->when($this->group !== '', fn (Builder $query) => $query->whereIn(
                'inventory_assets.category_id',
                Category::query()->where('group', $this->group)->select('id'),
            ))
            ->when($this->category !== '', fn (Builder $query) => $query->where('inventory_assets.category_id', (int) $this->category))
            ->when($this->status !== '', fn (Builder $query) => $query->where('inventory_assets.status', $this->status))
            ->when($this->holder !== '', fn (Builder $query) => $query->where('inventory_assets.holder_type', $this->holder))
            ->when($this->unconfirmed, fn (Builder $query) => $query->whereIn(
                'inventory_assets.id',
                app(InventoryQueues::class)->visibleHandoverQuery(Auth::user())->select('inventory_custodies.asset_id'),
            ));
    }

    /**
     * @return list<string>
     */
    protected function relations(): array
    {
        return [
            'category:id,name_en,name_ar',
            'city:id,name_en,name_ar',
            'center:id,name_en,name_ar',
            'inTransitItem:id,asset_id,transfer_id',
            'inTransitItem.transfer:id,to_city_id',
            'inTransitItem.transfer.toCity:id,name_en,name_ar',
            'employee:'.implode(',', Employee::NameColumns),
            ...AssetHolder::HolderRelations,
        ];
    }

    /**
     * The chosen city, or the only city this user has.
     */
    protected function effectiveCityId(): ?int
    {
        if ($this->city !== '') {
            return (int) $this->city;
        }

        return count($this->cityOptions) === 1 ? array_key_first($this->cityOptions) : null;
    }

    /**
     * Blank every value that is not on offer: a forced query string, a center
     * of another city, a retired status while retired assets are hidden.
     */
    protected function normaliseFilters(): void
    {
        unset($this->cityOptions, $this->centerOptions, $this->categoryOptions, $this->statusOptions);

        if ($this->city !== '' && ! array_key_exists((int) $this->city, $this->cityOptions)) {
            $this->city = '';
        }

        if ($this->center !== '' && ! array_key_exists((int) $this->center, $this->centerOptions)) {
            $this->center = '';
        }

        if ($this->program !== '' && ! array_key_exists((int) $this->program, $this->programOptions)) {
            $this->program = '';
        }

        if ($this->group !== '' && CategoryGroup::tryFrom($this->group) === null) {
            $this->group = '';
        }

        unset($this->categoryOptions);

        if ($this->category !== '' && ! array_key_exists((int) $this->category, $this->categoryOptions)) {
            $this->category = '';
        }

        if ($this->status !== '' && ! in_array(AssetStatus::tryFrom($this->status), $this->statusOptions, true)) {
            $this->status = '';
        }

        if ($this->holder !== '' && HolderType::tryFrom($this->holder) === null) {
            $this->holder = '';
        }
    }
};
?>


@php
    $assets = $this->assets;
    $hasFilters = $search !== '' || $city !== '' || $center !== '' || $program !== '' || $group !== '' || $category !== '' || $status !== '' || $holder !== '' || $retired || $unconfirmed;
    $moreActive = count(array_filter([$center, $program, $group, $holder])) + ($retired ? 1 : 0) + ($unconfirmed ? 1 : 0);
@endphp

<x-desk.register class="@container/directory" heading-id="inventory-assets-heading" :title="__('inventory.assets.title')" :count="$assets->total()">
    <x-slot:filters>
        <x-ui.filter-bar
            :moreActive="$moreActive"
            :chips="[
                ['label' => __('inventory.assets.search'), 'value' => $search, 'clear' => 'search'],
                ['label' => __('common.city'), 'value' => $this->cityOptions[(int) $city] ?? '', 'clear' => 'city'],
                ['label' => __('common.status'), 'value' => AssetStatus::tryFrom($status)?->label() ?? '', 'clear' => 'status'],
                ['label' => __('inventory.assets.columns.category'), 'value' => $this->categoryOptions[(int) $category] ?? '', 'clear' => 'category'],
                ['label' => __('common.center'), 'value' => $this->centerOptions[(int) $center] ?? '', 'clear' => 'center'],
                ['label' => __('common.program'), 'value' => $this->programOptions[(int) $program] ?? '', 'clear' => 'program'],
                ['label' => __('inventory.assets.filters.category_group'), 'value' => CategoryGroup::tryFrom($group)?->label() ?? '', 'clear' => 'group'],
                ['label' => __('inventory.assets.filters.holder_type'), 'value' => HolderType::tryFrom($holder)?->label() ?? '', 'clear' => 'holder'],
            ]"
        >
            <x-slot:search>
                <x-desk.register-search id="inventory-asset-search" :label="__('inventory.assets.search')" :placeholder="__('inventory.assets.search_placeholder')" wire:model.live.debounce.300ms="search" />
            </x-slot:search>

            @if (count($this->cityOptions) > 1)
                <x-ui.header-filter-select id="inventory-asset-city" :label="__('common.city')" wire:model.live="city" :value="$city">
                    <option value="">{{ __('inventory.assets.filters.all_cities') }}</option>
                    @foreach ($this->cityOptions as $cityId => $cityName)
                        <option value="{{ $cityId }}">{{ $cityName }}</option>
                    @endforeach
                </x-ui.header-filter-select>
            @endif

            <x-ui.header-filter-select id="inventory-asset-status" :label="__('common.status')" wire:model.live="status" :value="$status">
                <option value="">{{ __('common.all_statuses') }}</option>
                @foreach ($this->statusOptions as $statusCase)
                    <option value="{{ $statusCase->value }}">{{ $statusCase->label() }}</option>
                @endforeach
            </x-ui.header-filter-select>

            <x-ui.header-filter-select id="inventory-asset-category" :label="__('inventory.assets.columns.category')" wire:model.live="category" :value="$category">
                <option value="">{{ __('inventory.assets.filters.all_categories') }}</option>
                @foreach ($this->categoryOptions as $categoryId => $categoryName)
                    <option value="{{ $categoryId }}">{{ $categoryName }}</option>
                @endforeach
            </x-ui.header-filter-select>

            <x-slot:more>
                @if ($this->centerOptions !== [])
                    <x-ui.header-filter-select id="inventory-asset-center" :label="__('common.center')" wire:model.live="center" :value="$center">
                        <option value="">{{ __('common.all_centers') }}</option>
                        @foreach ($this->centerOptions as $centerId => $centerName)
                            <option value="{{ $centerId }}">{{ $centerName }}</option>
                        @endforeach
                    </x-ui.header-filter-select>
                @endif

                <x-ui.header-filter-select id="inventory-asset-program" :label="__('common.program')" wire:model.live="program" :value="$program">
                    <option value="">{{ __('common.all_programs') }}</option>
                    @foreach ($this->programOptions as $programId => $programName)
                        <option value="{{ $programId }}">{{ $programName }}</option>
                    @endforeach
                </x-ui.header-filter-select>

                <x-ui.header-filter-select id="inventory-asset-group" :label="__('inventory.assets.filters.category_group')" wire:model.live="group" :value="$group">
                    <option value="">{{ __('inventory.assets.filters.all_groups') }}</option>
                    @foreach (CategoryGroup::cases() as $groupCase)
                        <option value="{{ $groupCase->value }}">{{ $groupCase->label() }}</option>
                    @endforeach
                </x-ui.header-filter-select>

                <x-ui.header-filter-select id="inventory-asset-holder" :label="__('inventory.assets.filters.holder_type')" wire:model.live="holder" :value="$holder">
                    <option value="">{{ __('inventory.assets.filters.all_holder_types') }}</option>
                    @foreach (HolderType::cases() as $holderCase)
                        <option value="{{ $holderCase->value }}">{{ $holderCase->label() }}</option>
                    @endforeach
                </x-ui.header-filter-select>

                <flux:checkbox wire:model.live="unconfirmed" :label="__('inventory.assets.filters.unconfirmed')" data-test="filter-unconfirmed" />

                <flux:checkbox wire:model.live="retired" :label="__('inventory.assets.filters.show_retired')" data-test="show-retired" />
            </x-slot:more>
        </x-ui.filter-bar>
    </x-slot:filters>

    <x-slot:actions>
        <x-button variant="outline" icon="arrow-down-tray" wire:click="exportCsv" target="exportCsv" data-test="export-assets">{{ __('inventory.assets.export') }}</x-button>
        @if ($selected !== [])
            <x-button variant="primary" icon="arrow-right-circle" wire:click="addToTransfer" data-test="add-to-transfer">{{ __('inventory.transfers.add_to_transfer') }} ({{ count($selected) }})</x-button>
        @endif
        @can('create', Asset::class)
            <x-button variant="primary" icon="plus" :href="route('inventory.assets.create')" wire:navigate data-test="create-asset" data-quick-create>{{ __('inventory.assets.add') }}</x-button>
        @endcan
    </x-slot:actions>

    @include('inventory::pages.assets._index-table', ['assets' => $assets, 'hasFilters' => $hasFilters, 'manageCities' => $this->manageCities, 'transferCities' => $this->transferCities])
</x-desk.register>
