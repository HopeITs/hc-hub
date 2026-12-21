<?php

use Flux\Flux;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Modules\Core\Models\Center;
use Modules\Core\Models\City;
use Modules\Core\Models\Program;
use Modules\Core\Models\User;
use Modules\Hr\Models\Employee;
use Modules\Inventory\Actions\Assets\CreateAsset;
use Modules\Inventory\Actions\Assets\UpdateAsset;
use Modules\Inventory\Enums\AssetCondition;
use Modules\Inventory\Exceptions\InvalidAssetState;
use Modules\Inventory\Models\Asset;
use Modules\Inventory\Models\Category;
use Modules\Inventory\Support\AssetAccess;
use Modules\Inventory\Support\AssetHolder;

/*
 * Create and edit an asset on one page (contracts §5, §7). Both write through
 * CreateAsset / UpdateAsset, the only writers. City and center are chosen on
 * create only; on edit they, the tag, the status and the holder are shown as
 * facts and never sent to the Action. The category drives two things, live:
 * whether a serial number is required and whether the specs block shows.
 * An asset outside the user's cities is a 404, a visible one they may not
 * manage a 403. The price fields are shown because everyone who can open this
 * page holds `inventory.manage` for the asset's city.
 */
new #[Layout('layouts::desk'), Title('inventory.assets.form.title')] class extends Component {
    private const SPEC_KEYS = ['cpu', 'gpu', 'ram', 'hdd', 'ssd'];

    #[Locked]
    public ?int $assetId = null;

    #[Locked]
    public string $submissionToken = '';

    /** The asset that already has the serial number just refused; the page links to it when the user can see it. */
    #[Locked]
    public ?int $duplicateAssetId = null;

    /** A refusal of the Action that belongs to no single field. */
    public ?string $refusal = null;

    /** @var array<string, mixed> */
    public array $form = [
        'category_id' => '',
        'brand' => '',
        'model' => '',
        'serial_number' => '',
        'condition' => '',
        'city_id' => '',
        'center_id' => '',
        'program_id' => '',
        'specs' => ['cpu' => '', 'gpu' => '', 'ram' => '', 'hdd' => '', 'ssd' => ''],
        'purchased_at' => '',
        'entered_at' => '',
        'invoice_number' => '',
        'purchase_price' => '',
        'currency' => '',
        'notes' => '',
    ];

    /**
     * Create (no id) or edit. An asset outside the user's cities is a 404, a
     * visible one they may not manage a 403.
     */
    public function mount(?int $asset = null): void
    {
        $user = Auth::user();
        $this->submissionToken = (string) Str::uuid();

        if ($asset === null) {
            Gate::authorize('create', Asset::class);

            $this->form['condition'] = AssetCondition::Good->value;
            $this->form['entered_at'] = now()->toDateString();

            if (count($this->cityOptions) === 1) {
                $this->form['city_id'] = (string) array_key_first($this->cityOptions);
            }

            return;
        }

        $record = Asset::query()->visibleTo($user)->findOrFail($asset);

        Gate::authorize('update', $record);

        $this->assetId = $record->id;
        $this->fillFromAsset($record, $user);
    }

    public function updatedFormCityId(): void
    {
        $this->form['center_id'] = '';
        unset($this->centerOptions);
    }

    /**
     * Validate, then write through the Action. A second submit of the same
     * form waits for the first and lands on what it saved.
     */
    public function save(): void
    {
        $user = Auth::user();
        $record = null;

        if ($this->assetId === null) {
            Gate::authorize('create', Asset::class);

            if (($cityId = $this->intOrNull($this->form['city_id'] ?? null)) !== null) {
                Gate::authorize('create', [Asset::class, $cityId]);
            }
        } else {
            $record = Asset::query()->visibleTo($user)->findOrFail($this->assetId);
            Gate::authorize('update', $record);
        }

        $this->duplicateAssetId = null;
        $this->refusal = null;

        $data = $this->validatedData($record);

        try {
            $savedId = Cache::lock($this->submissionKey().':lock', 30)->block(10, function () use ($record, $data): int {
                $alreadySaved = Cache::get($this->submissionKey());

                if ($alreadySaved !== null) {
                    return (int) $alreadySaved;
                }

                $saved = $record === null
                    ? app(CreateAsset::class)->handle($data)
                    : app(UpdateAsset::class)->handle($record, $data);

                Cache::put($this->submissionKey(), $saved->id, now()->addDay());

                return $saved->id;
            });
        } catch (LockTimeoutException) {
            Flux::toast(text: __('inventory.assets.form.toasts.save_in_progress'));

            return;
        } catch (InvalidAssetState $refused) {
            $this->showRefusal($refused);

            return;
        }

        Flux::toast(variant: 'success', text: __($record === null ? 'inventory.assets.form.toasts.created' : 'inventory.assets.form.toasts.updated'));

        $this->redirectRoute('inventory.assets.show', ['asset' => $savedId], navigate: true);
    }

    /**
     * Cities the user may register assets in (`inventory.manage`); null means every city.
     *
     * @return array<int, string>
     */
    #[Computed]
    public function cityOptions(): array
    {
        $cities = City::options(withNational: false);
        $allowed = app(AssetAccess::class)->cityIds(Auth::user(), 'inventory.manage');

        return $allowed === null
            ? $cities
            : array_filter($cities, fn (int $id): bool => in_array($id, $allowed, true), ARRAY_FILTER_USE_KEY);
    }

    /**
     * Centers of the chosen city.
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
     * On create only programs with a code (the tag needs it); on edit all.
     *
     * @return array<int, string>
     */
    #[Computed]
    public function programOptions(): array
    {
        $names = Program::namesById();

        if ($this->assetId !== null) {
            return $names;
        }

        $coded = Program::query()->whereNotNull('code')->where('code', '!=', '')->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();

        return array_filter($names, fn (int $id): bool => in_array($id, $coded, true), ARRAY_FILTER_USE_KEY);
    }

    /**
     * Active categories by sort, plus the asset's own category even if retired.
     *
     * @return array<int, string>
     */
    #[Computed]
    public function categoryOptions(): array
    {
        $current = $this->record?->category_id;

        return Category::query()
            ->where(fn ($query) => $query->where('is_active', true)->when($current !== null, fn ($query) => $query->orWhere('id', $current)))
            ->orderBy('sort')
            ->orderBy('id')
            ->get(['id', 'name_en', 'name_ar'])
            ->mapWithKeys(fn (Category $category): array => [$category->id => $category->name])
            ->all();
    }

    /**
     * The chosen category: it decides the serial rule and the specs block.
     */
    #[Computed]
    public function selectedCategory(): ?Category
    {
        $id = $this->intOrNull($this->form['category_id'] ?? null);

        return $id === null ? null : Category::query()->find($id);
    }

    /**
     * The asset being edited, with what the read-only facts need.
     */
    #[Computed]
    public function record(): ?Asset
    {
        if ($this->assetId === null) {
            return null;
        }

        return Asset::query()
            ->visibleTo(Auth::user())
            ->with(['city:id,name_en,name_ar', 'center:id,name_en,name_ar', 'employee:'.implode(',', Employee::NameColumns), ...AssetHolder::HolderRelations])
            ->findOrFail($this->assetId);
    }

    /**
     * The show-page URL of the asset that already has the serial number just
     * refused, only when the user may see that asset.
     */
    #[Computed]
    public function duplicateUrl(): ?string
    {
        if ($this->duplicateAssetId === null || ! Asset::query()->visibleTo(Auth::user())->whereKey($this->duplicateAssetId)->exists()) {
            return null;
        }

        return route('inventory.assets.show', $this->duplicateAssetId);
    }

    /**
     * @return list<string>
     */
    #[Computed]
    public function currencies(): array
    {
        return array_values(Asset::CURRENCIES);
    }

    protected function fillFromAsset(Asset $asset, User $user): void
    {
        $price = $asset->purchasePriceFor($user);
        $specs = is_array($asset->specs) ? $asset->specs : [];

        $this->form = [
            'category_id' => (string) $asset->category_id,
            'brand' => (string) $asset->brand,
            'model' => (string) $asset->model,
            'serial_number' => (string) $asset->serial_number,
            'condition' => $asset->condition->value,
            'city_id' => (string) $asset->city_id,
            'center_id' => (string) $asset->center_id,
            'program_id' => (string) $asset->program_id,
            'specs' => array_merge(
                array_fill_keys(self::SPEC_KEYS, ''),
                array_map(fn (mixed $value): string => (string) $value, array_intersect_key($specs, array_flip(self::SPEC_KEYS))),
            ),
            'purchased_at' => (string) $asset->purchased_at?->toDateString(),
            'entered_at' => (string) $asset->entered_at?->toDateString(),
            'invoice_number' => (string) $asset->invoice_number,
            'purchase_price' => (string) ($price['amount'] ?? ''),
            'currency' => (string) ($price['currency'] ?? ''),
            'notes' => (string) $asset->notes,
        ];
    }

    /**
     * Validate and return what the Action gets: blank strings are null, the
     * specs are kept only for a category that has them, and on edit city,
     * center, status, holder and tag are not part of it.
     *
     * @return array<string, mixed>
     */
    protected function validatedData(?Asset $record): array
    {
        $isCreate = $record === null;
        $category = $this->selectedCategory;
        $cityId = $this->intOrNull($this->form['city_id'] ?? null);
        $hasPrice = trim((string) ($this->form['purchase_price'] ?? '')) !== '';

        $rules = [
            'form.category_id' => ['required', 'integer', Rule::exists(Category::class, 'id')->where(
                fn ($query) => $query->where('is_active', true)->when($record !== null, fn ($query) => $query->orWhere('id', $record?->category_id)),
            )],
            'form.brand' => ['nullable', 'string', 'max:255'],
            'form.model' => ['nullable', 'string', 'max:255'],
            'form.serial_number' => [Rule::requiredIf($category?->requires_serial === true), 'nullable', 'string', 'max:255'],
            'form.condition' => ['required', Rule::enum(AssetCondition::class)],
            'form.specs' => ['nullable', 'array'],
            'form.specs.*' => ['nullable', 'string', 'max:255'],
            'form.purchased_at' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'form.entered_at' => ['nullable', 'date_format:Y-m-d'],
            'form.invoice_number' => ['nullable', 'string', 'max:255'],
            'form.purchase_price' => ['nullable', 'numeric', 'min:0', 'max:9999999999.99', 'decimal:0,2'],
            'form.currency' => [Rule::requiredIf($hasPrice), 'nullable', Rule::in(Asset::CURRENCIES)],
            'form.notes' => ['nullable', 'string', 'max:5000'],
            'form.program_id' => ['nullable', 'integer', $isCreate
                ? Rule::exists(Program::class, 'id')->where(fn ($query) => $query->whereNotNull('code')->where('code', '!=', ''))
                : Rule::exists(Program::class, 'id')],
        ];

        if ($isCreate) {
            $rules['form.city_id'] = ['required', 'integer', Rule::exists(City::class, 'id')];
            $rules['form.center_id'] = ['nullable', 'integer', Rule::exists(Center::class, 'id')->where('city_id', $cityId ?? 0)];
        }

        $validated = $this->validate($rules, [
            'form.serial_number.required' => __('inventory.assets.form.validation.serial_required'),
            'form.currency.required' => __('inventory.assets.form.validation.currency_required'),
            'form.center_id.exists' => __('inventory.assets.form.validation.center_outside_city'),
            'form.program_id.exists' => __('inventory.assets.form.validation.program_without_code'),
            'form.purchased_at.before_or_equal' => __('inventory.assets.form.validation.purchased_in_future'),
        ], $this->fieldLabels())['form'];

        $specs = $category?->has_specs === true
            ? array_filter(
                array_map(fn (mixed $value): ?string => $this->stringOrNull($value), array_intersect_key((array) ($validated['specs'] ?? []), array_flip(self::SPEC_KEYS))),
                fn (?string $value): bool => $value !== null,
            )
            : [];

        $data = [
            'category_id' => (int) $validated['category_id'],
            'brand' => $this->stringOrNull($validated['brand'] ?? null),
            'model' => $this->stringOrNull($validated['model'] ?? null),
            'serial_number' => $this->stringOrNull($validated['serial_number'] ?? null),
            'condition' => $validated['condition'],
            'program_id' => $this->intOrNull($validated['program_id'] ?? null),
            'specs' => $specs === [] ? null : $specs,
            'purchased_at' => $this->stringOrNull($validated['purchased_at'] ?? null),
            'entered_at' => $this->stringOrNull($validated['entered_at'] ?? null),
            'invoice_number' => $this->stringOrNull($validated['invoice_number'] ?? null),
            'purchase_price' => $hasPrice ? $this->stringOrNull($validated['purchase_price'] ?? null) : null,
            'currency' => $hasPrice ? $this->stringOrNull($validated['currency'] ?? null) : null,
            'notes' => $this->stringOrNull($validated['notes'] ?? null),
        ];

        if ($isCreate) {
            $data['city_id'] = (int) $validated['city_id'];
            $data['center_id'] = $this->intOrNull($validated['center_id'] ?? null);
        }

        return $data;
    }

    /**
     * A refusal of the Action: a duplicate serial sits under the serial input,
     * a program or center problem under its field, anything else above the form.
     */
    protected function showRefusal(InvalidAssetState $refused): void
    {
        $message = $refused->getMessage();

        if ($refused->existingAssetId !== null) {
            $this->duplicateAssetId = $refused->existingAssetId;
            $this->addError('form.serial_number', $message);
        } elseif ($message === InvalidAssetState::duplicateSerialHidden()->getMessage()) {
            // The other asset is out of this user's sight: the error, with no link and no id.
            $this->addError('form.serial_number', $message);
        } elseif ($message === InvalidAssetState::programWithoutCode()->getMessage()) {
            $this->addError('form.program_id', $message);
        } elseif ($message === InvalidAssetState::centerOutsideCity()->getMessage()) {
            $this->addError('form.center_id', $message);
        } else {
            $this->refusal = $message;
        }
    }

    /**
     * @return array<string, string>
     */
    protected function fieldLabels(): array
    {
        $labels = [];

        foreach (['category_id', 'brand', 'model', 'serial_number', 'condition', 'city_id', 'center_id', 'program_id', 'entered_at', 'purchased_at', 'invoice_number', 'purchase_price', 'currency', 'notes'] as $field) {
            $labels['form.'.$field] = __('inventory.assets.form.fields.'.$field);
        }

        foreach (self::SPEC_KEYS as $key) {
            $labels['form.specs.'.$key] = __('inventory.assets.form.fields.'.$key);
        }

        return $labels;
    }

    protected function submissionKey(): string
    {
        return 'inventory-asset-form:'.Auth::id().':'.sha1($this->submissionToken);
    }

    protected function stringOrNull(mixed $value): ?string
    {
        $value = is_scalar($value) ? trim((string) $value) : '';

        return $value === '' ? null : $value;
    }

    protected function intOrNull(mixed $value): ?int
    {
        $value = $this->stringOrNull($value);

        return $value !== null && ctype_digit($value) ? (int) $value : null;
    }
};
?>

@use('App\Support\BackUrl')

@php
    $isEdit = $assetId !== null;
    $title = __($isEdit ? 'inventory.assets.form.edit_title' : 'inventory.assets.form.create_title');
    $grid = 'grid gap-x-4 gap-y-3 @2xl/form:grid-cols-2 @5xl/form:grid-cols-3';
    $category = $this->selectedCategory;
    $record = $this->record;
@endphp

<section class="@container/form flex flex-col gap-5" data-asset-form>
    <x-ui.detail-header
        :back="BackUrl::for(route('inventory.assets.index'))"
        :breadcrumbs="[
            ['label' => __('inventory.assets.title'), 'url' => route('inventory.assets.index')],
            ['label' => $title],
        ]"
        :title="$title"
        :subtitle="$record?->asset_tag"
    />

    @if ($refusal !== null)
        <x-ui.alert tone="danger" :title="__('inventory.assets.form.refused')" data-test="asset-refusal">{{ $refusal }}</x-ui.alert>
    @endif

    <form wire:submit="save" novalidate class="flex flex-col gap-5">
        @include('inventory::pages.assets._form-identity', ['grid' => $grid, 'category' => $category])

        @include('inventory::pages.assets._form-location', ['grid' => $grid, 'isEdit' => $isEdit, 'record' => $record])

        @if ($category?->has_specs)
            @include('inventory::pages.assets._form-specs', ['grid' => $grid])
        @endif

        @include('inventory::pages.assets._form-purchase', ['grid' => $grid])

        <x-ui.save-bar :watch="['form']">
            <x-button variant="quiet" :href="BackUrl::for(route('inventory.assets.index'))" wire:navigate>{{ __('common.cancel') }}</x-button>
            <x-button type="submit" variant="primary" icon="check" target="save" data-test="save-asset">{{ __('inventory.assets.form.save') }}</x-button>
        </x-ui.save-bar>
    </form>
</section>
