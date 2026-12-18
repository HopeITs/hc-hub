<?php

use Flux\Flux;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;
use Modules\Core\Models\Center;
use Modules\Core\Models\City;
use Modules\Inventory\Actions\Audits\StartAudit;
use Modules\Inventory\Exceptions\InvalidAssetState;
use Modules\Inventory\Models\Audit;
use Modules\Inventory\Support\AssetAccess;

/*
 * The stock-take history: every audit of the cities the viewer audits
 * (Audit::visibleTo), open ones first, then closed, 15 to a page. The progress
 * column is two counts in the one query (withCount), never one query per row.
 * "Start audit" opens a modal (a city of the viewer's `inventory.audit` scope,
 * optionally one of its active centers) and writes only through StartAudit,
 * whose refusal (an audit already open) is shown in the dialog.
 */
new #[Layout('layouts::desk'), Title('inventory.audits.title')] class extends Component
{
    use WithPagination;

    public bool $showStartModal = false;

    /** @var array{city_id: string, center_id: string} */
    public array $startForm = ['city_id' => '', 'center_id' => ''];

    public function mount(): void
    {
        Gate::authorize('viewAny', Audit::class);
    }

    /**
     * @return LengthAwarePaginator<int, Audit>
     */
    #[Computed]
    public function audits(): LengthAwarePaginator
    {
        return Audit::query()
            ->visibleTo(Auth::user())
            ->with(['city:id,name_en,name_ar', 'center:id,name_en,name_ar', 'startedBy:id'])
            ->withCount(['items', 'items as recorded_count' => fn ($items) => $items->whereNotNull('result')])
            ->orderByRaw('closed_at IS NULL DESC')
            ->orderByDesc('started_at')
            ->orderByDesc('id')
            ->paginate(15);
    }

    /**
     * The cities the viewer may audit: every active city for an every-city user.
     *
     * @return array<int, string>
     */
    #[Computed]
    public function cityOptions(): array
    {
        $cities = City::options(withNational: false);
        $allowed = app(AssetAccess::class)->cityIds(Auth::user(), 'inventory.audit');

        return $allowed === null
            ? $cities
            : array_filter($cities, fn (int $id): bool => in_array($id, $allowed, true), ARRAY_FILTER_USE_KEY);
    }

    /**
     * The active centers of the chosen city (none while the city is not one on offer).
     *
     * @return array<int, string>
     */
    #[Computed]
    public function centerOptions(): array
    {
        $cityId = (int) $this->startForm['city_id'];

        return $cityId !== 0 && array_key_exists($cityId, $this->cityOptions) ? Center::options($cityId) : [];
    }

    public function openStart(): void
    {
        Gate::authorize('viewAny', Audit::class);

        $this->resetStartForm();

        if (count($this->cityOptions) === 1) {
            $this->startForm['city_id'] = (string) array_key_first($this->cityOptions);
        }

        $this->showStartModal = true;
    }

    public function closeStart(): void
    {
        $this->showStartModal = false;
        $this->resetStartForm();
    }

    /**
     * Another city clears the center chosen for the previous one.
     */
    public function updatedStartForm(mixed $value, string $key): void
    {
        if ($key === 'city_id') {
            $this->startForm['center_id'] = '';
            $this->resetValidation(['startForm.center_id', 'start']);
        }
    }

    public function startAudit(): void
    {
        Gate::authorize('viewAny', Audit::class);

        $this->validate([
            'startForm.city_id' => ['required', 'integer', Rule::in(array_keys($this->cityOptions))],
            'startForm.center_id' => ['nullable', 'integer', Rule::in(array_keys($this->centerOptions))],
        ], [], [
            'startForm.city_id' => __('inventory.audits.start.city'),
            'startForm.center_id' => __('inventory.audits.start.center'),
        ]);

        $city = City::query()->findOrFail((int) $this->startForm['city_id']);
        $center = $this->startForm['center_id'] === '' ? null : Center::query()->findOrFail((int) $this->startForm['center_id']);

        try {
            $audit = app(StartAudit::class)->handle($city, $center);
        } catch (InvalidAssetState $refused) {
            $this->addError('start', $refused->getMessage());

            return;
        }

        Flux::toast(variant: 'success', text: __('inventory.audits.toasts.started'));

        $this->redirectRoute('inventory.audits.show', ['audit' => $audit->id], navigate: true);
    }

    protected function resetStartForm(): void
    {
        $this->resetValidation();
        $this->startForm = ['city_id' => '', 'center_id' => ''];
        unset($this->centerOptions);
    }
};
?>

@php
    $audits = $this->audits;
@endphp

<x-desk.register class="@container/directory" heading-id="inventory-audits-heading" :title="__('inventory.audits.title')" :count="$audits->total()">
    <x-slot:actions>
        @if (count($this->cityOptions) > 0)
            <x-button variant="primary" icon="plus" wire:click="openStart" data-test="start-audit" data-quick-create>{{ __('inventory.audits.start.button') }}</x-button>
        @endif
    </x-slot:actions>

    @include('inventory::pages.audits._index-table', ['audits' => $audits])

    @include('inventory::pages.audits._index-start-modal')
</x-desk.register>
