<?php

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
use Modules\Inventory\Actions\Transfers\AddTransferItems;
use Modules\Inventory\Actions\Transfers\CreateTransfer;
use Modules\Inventory\Enums\TransferStatus;
use Modules\Inventory\Exceptions\InvalidAssetState;
use Modules\Inventory\Models\Asset;
use Modules\Inventory\Models\Transfer;
use Modules\Inventory\Support\AssetAccess;
use Modules\Inventory\Support\Desk\InventoryQueues;

/*
 * The transfers register: every transfer the viewer may see (Transfer::visibleTo)
 * in three tabs, one page of 25 each. Incoming is in transit to one of their
 * cities, outgoing is a draft or in transit from one, done is received or
 * cancelled on either side.
 *
 * "Add to transfer" arrives as `?add=1,2,3` (or `add[]=`) from the asset
 * register and the asset page. The ids are never trusted: mount() reads them
 * once, loads the assets through Asset::visibleTo and the `transfer` ability,
 * and opens the modal only when every id is one the user may transfer and all
 * share one city. Anything else is a toast and an unchanged page. The modal
 * writes only through CreateTransfer / AddTransferItems, which check it all
 * again under lock.
 */
new #[Layout('layouts::desk'), Title('inventory.transfers.title')] class extends Component {
    use WithPagination;

    public const TABS = ['incoming', 'outgoing', 'done'];

    /** Most assets one "add" carries. */
    private const MAX_ADD = 200;

    #[Url(except: 'incoming')]
    public string $tab = 'incoming';

    public bool $showAddModal = false;

    /** The assets the modal adds, resolved in mount(). @var list<int> */
    #[Locked]
    public array $addIds = [];

    /** The one city they all stand in. */
    #[Locked]
    public ?int $addCityId = null;

    /** @var array{mode: string, transfer_id: string, to_city_id: string, to_center_id: string, from_center_id: string, notes: string} */
    public array $addForm = ['mode' => 'new', 'transfer_id' => '', 'to_city_id' => '', 'to_center_id' => '', 'from_center_id' => '', 'notes' => ''];

    public function mount(): void
    {
        Gate::authorize('viewAny', Transfer::class);

        $this->normaliseTab();

        $requested = request()->query('add');

        if ($requested !== null && $requested !== '' && $requested !== []) {
            $this->openAdd($requested);
        }
    }

    public function updatedTab(): void
    {
        $this->normaliseTab();
        $this->resetPage();
    }

    /**
     * @return LengthAwarePaginator<int, Transfer>
     */
    #[Computed]
    public function transfers(): LengthAwarePaginator
    {
        return $this->tabQuery($this->tab)
            ->with(['fromCity:id,name_en,name_ar', 'toCity:id,name_en,name_ar', 'fromCenter:id,name_en,name_ar', 'toCenter:id,name_en,name_ar'])
            ->withCount(['items', 'items as received_items_count' => fn (Builder $query) => $query->whereNotNull('received_at')])
            ->orderByDesc('inventory_transfers.created_at')
            ->orderByDesc('inventory_transfers.id')
            ->paginate(25);
    }

    /**
     * @return list<array{key: string, label: string, count: int, test: string}>
     */
    #[Computed]
    public function tabs(): array
    {
        return array_map(fn (string $key): array => [
            'key' => $key,
            'label' => __('inventory.transfers.tabs.'.$key),
            'count' => $this->tabQuery($key)->count(),
            'test' => 'transfer-tab-'.$key,
        ], self::TABS);
    }

    /**
     * Drafts of the assets' city the user may add to, for the modal.
     *
     * @return Collection<int, Transfer>
     */
    #[Computed]
    public function draftOptions(): Collection
    {
        if ($this->addCityId === null) {
            return new Collection;
        }

        return Transfer::query()->visibleTo(Auth::user())
            ->where('status', TransferStatus::Draft->value)
            ->where('from_city_id', $this->addCityId)
            ->with(['toCity:id,name_en,name_ar'])
            ->orderByDesc('id')
            ->limit(50)
            ->get()
            ->filter(fn (Transfer $draft): bool => Auth::user()->can('update', $draft))
            ->values();
    }

    /**
     * @return array<int, string>
     */
    #[Computed]
    public function cityOptions(): array
    {
        return City::options(withNational: false);
    }

    /**
     * Active centers of the destination city chosen in the modal.
     *
     * @return array<int, string>
     */
    #[Computed]
    public function toCenterOptions(): array
    {
        $cityId = $this->addForm['to_city_id'] === '' ? null : (int) $this->addForm['to_city_id'];

        return $cityId === null ? [] : Center::options($cityId);
    }

    /**
     * Active centers of the city the assets leave.
     *
     * @return array<int, string>
     */
    #[Computed]
    public function fromCenterOptions(): array
    {
        return $this->addCityId === null ? [] : Center::options($this->addCityId);
    }

    /**
     * The chosen assets, tag and category only, for the modal.
     *
     * @return Collection<int, Asset>
     */
    #[Computed]
    public function addAssets(): Collection
    {
        if ($this->addIds === []) {
            return new Collection;
        }

        return Asset::query()->visibleTo(Auth::user())->whereIn('id', $this->addIds)
            ->with('category:id,name_en,name_ar')->orderBy('asset_tag')->get(['id', 'asset_tag', 'category_id', 'city_id']);
    }

    public function updatedAddFormToCityId(): void
    {
        $this->addForm['to_center_id'] = '';
        unset($this->toCenterOptions);
    }

    public function closeAdd(): void
    {
        $this->showAddModal = false;
        $this->addIds = [];
        $this->addCityId = null;
        $this->resetAddForm();
    }

    /**
     * Put the chosen assets on a new draft or on an existing one, then open it.
     */
    public function submitAdd(): void
    {
        Gate::authorize('viewAny', Transfer::class);

        $assets = $this->resolveAssets($this->addIds);

        if ($assets === null) {
            $this->closeAdd();

            return;
        }

        $existing = $this->addForm['mode'] === 'existing';

        $this->validate($existing ? [
            'addForm.transfer_id' => ['required', 'integer'],
        ] : [
            'addForm.to_city_id' => ['required', 'integer', Rule::exists(City::class, 'id')],
            'addForm.to_center_id' => ['nullable', 'integer'],
            'addForm.from_center_id' => ['nullable', 'integer'],
            'addForm.notes' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            if ($existing) {
                $draft = $this->draftOptions->first(fn (Transfer $candidate): bool => $candidate->id === (int) $this->addForm['transfer_id']);

                if ($draft === null) {
                    $this->addError('add', __('inventory.transfers.add.errors.draft_unavailable'));

                    return;
                }

                $transfer = app(AddTransferItems::class)->handle($draft, $this->addIds);
            } else {
                $transfer = app(CreateTransfer::class)->handle([
                    'from_city_id' => $this->addCityId,
                    'from_center_id' => $this->addForm['from_center_id'],
                    'to_city_id' => $this->addForm['to_city_id'],
                    'to_center_id' => $this->addForm['to_center_id'],
                    'notes' => $this->addForm['notes'],
                ], $this->addIds);
            }
        } catch (InvalidAssetState $refused) {
            $this->addError('add', $refused->getMessage());

            return;
        }

        $this->redirectRoute('inventory.transfers.show', $transfer->id, navigate: true);
    }

    /**
     * Read `?add=` and open the modal, or toast and leave the page as it was.
     */
    protected function openAdd(mixed $requested): void
    {
        $raw = is_array($requested) ? $requested : explode(',', (string) $requested);
        $ids = [];

        foreach ($raw as $value) {
            $value = is_string($value) || is_int($value) ? trim((string) $value) : '';

            if ($value === '' || ! ctype_digit($value) || strlen($value) > 18) {
                Flux::toast(variant: 'danger', text: __('inventory.transfers.add.errors.unavailable'));

                return;
            }

            $ids[] = (int) $value;
        }

        $ids = array_values(array_unique($ids));

        if ($ids === [] || count($ids) > self::MAX_ADD) {
            Flux::toast(variant: 'danger', text: __('inventory.transfers.add.errors.unavailable'));

            return;
        }

        $assets = $this->resolveAssets($ids);

        if ($assets === null) {
            return;
        }

        sort($ids);
        $this->addIds = $ids;
        $this->addCityId = (int) $assets->first()->city_id;
        $this->resetAddForm();
        $this->showAddModal = true;
    }

    /**
     * The assets for these ids when the viewer may see and transfer every one
     * and all stand in one city; otherwise a toast and null.
     *
     * @param  list<int>  $ids
     * @return Collection<int, Asset>|null
     */
    protected function resolveAssets(array $ids): ?Collection
    {
        $user = Auth::user();
        $assets = $ids === [] ? new Collection : Asset::query()->visibleTo($user)->whereIn('id', $ids)->get(['id', 'asset_tag', 'city_id']);

        if ($assets->count() !== count($ids) || $assets->contains(fn (Asset $asset): bool => ! $user->can('transfer', $asset))) {
            Flux::toast(variant: 'danger', text: __('inventory.transfers.add.errors.unavailable'));

            return null;
        }

        if ($assets->pluck('city_id')->unique()->count() !== 1) {
            Flux::toast(variant: 'danger', text: __('inventory.transfers.add.errors.mixed_city'));

            return null;
        }

        return $assets;
    }

    /**
     * The viewer's transfers on one tab.
     *
     * @return Builder<Transfer>
     */
    protected function tabQuery(string $tab): Builder
    {
        // "Incoming" is the one definition the Desk and "Waiting on me" read too (InventoryQueues).
        if ($tab === 'incoming') {
            return app(InventoryQueues::class)->incomingTransferQuery(Auth::user());
        }

        $cities = app(AssetAccess::class)->cityIds(Auth::user(), 'inventory.transfer');
        $inTransit = TransferStatus::InTransit->value;

        return Transfer::query()->visibleTo(Auth::user())->where(function (Builder $query) use ($tab, $cities, $inTransit): void {
            match ($tab) {
                'outgoing' => $query->whereIn('inventory_transfers.status', [TransferStatus::Draft->value, $inTransit])
                    ->when($cities !== null, fn (Builder $query) => $query->whereIn('inventory_transfers.from_city_id', $cities)),
                // A cancelled draft was never sent, so only its source side lists it.
                default => $query->where('inventory_transfers.status', TransferStatus::Received->value)
                    ->orWhere(fn (Builder $query) => $query->where('inventory_transfers.status', TransferStatus::Cancelled->value)
                        ->when($cities !== null, fn (Builder $query) => $query->whereIn('inventory_transfers.from_city_id', $cities))),
            };
        });
    }

    protected function resetAddForm(): void
    {
        $this->resetValidation();
        $this->addForm = ['mode' => 'new', 'transfer_id' => '', 'to_city_id' => '', 'to_center_id' => '', 'from_center_id' => '', 'notes' => ''];
        unset($this->toCenterOptions, $this->draftOptions, $this->fromCenterOptions, $this->addAssets);
    }

    protected function normaliseTab(): void
    {
        if (! in_array($this->tab, self::TABS, true)) {
            $this->tab = 'incoming';
        }
    }
};
?>

@php
    $transfers = $this->transfers;
@endphp

<x-desk.register class="@container/directory" heading-id="inventory-transfers-heading" :title="__('inventory.transfers.title')" :count="$transfers->total()">
    <x-ui.relation-tabs :tabs="$this->tabs" :active="$tab" />

    @include('inventory::pages.transfers._index-table', ['transfers' => $transfers])

    @include('inventory::pages.transfers._index-add-modal')
</x-desk.register>
