<?php

use Flux\Flux;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Modules\Hr\Models\Employee;
use Modules\Inventory\Actions\Assets\ReportAssetCondition;
use Modules\Inventory\Actions\Custody\AcknowledgeCustody;
use Modules\Inventory\Enums\AssetStatus;
use Modules\Inventory\Exceptions\InvalidAssetState;
use Modules\Inventory\Models\Asset;
use Modules\Inventory\Models\Custody;
use Modules\Inventory\Support\CustodyOptions;
use Modules\Inventory\Support\Desk\InventoryQueues;

/*
 * "My equipment" (I08): what the organization handed to the signed-in
 * employee. The employee is read from the signed-in user on every request;
 * there is no employee, custody list or asset list in the URL or in a public
 * property. Every id the browser sends (confirmReceipt, openReport) is looked
 * up again through that employee's own rows, so another person's id is a 404.
 * Confirming goes through AcknowledgeCustody and reporting through
 * ReportAssetCondition (Broken or Missing only); the employee cannot return,
 * transfer or edit. The price, the invoice and every other person's name are
 * never selected for display here.
 */
new #[Layout('layouts::desk'), Title('inventory.mine.title')] class extends Component {
    public bool $showReportModal = false;

    #[Locked]
    public ?int $reportAssetId = null;

    /** @var array{target: string, note: string} */
    public array $reportForm = ['target' => '', 'note' => ''];

    /**
     * The employee behind the signed-in user (null when none is linked).
     */
    #[Computed]
    public function employee(): ?Employee
    {
        $employeeId = Auth::user()?->employee_id;

        return $employeeId === null ? null : Employee::query()->find($employeeId);
    }

    /**
     * What the employee holds now, by tag, with its open custody.
     *
     * @return Collection<int, Asset>
     */
    #[Computed]
    public function held(): Collection
    {
        if ($this->employee === null) {
            return new Collection;
        }

        return Asset::query()->heldBy($this->employee)->with(['category', 'openCustody'])->orderBy('asset_tag')->get();
    }

    /**
     * Held items whose receipt is not confirmed yet.
     *
     * @return Collection<int, Asset>
     */
    #[Computed]
    public function pending(): Collection
    {
        // The definition of "waiting for confirmation" is shared with the Desk and "Waiting on me" (InventoryQueues).
        $waiting = app(InventoryQueues::class)->handoverQuery(Auth::user())->pluck('inventory_custodies.asset_id')->map(fn (mixed $id): int => (int) $id)->all();

        return $this->held->filter(fn (Asset $asset): bool => in_array($asset->id, $waiting, true))->values();
    }

    /**
     * The other held items (an imported asset with no custody row is here).
     *
     * @return Collection<int, Asset>
     */
    #[Computed]
    public function confirmed(): Collection
    {
        return $this->held->diff($this->pending)->values();
    }

    /**
     * Closed custodies, newest first; the asset may be disposed since.
     *
     * @return Collection<int, Custody>
     */
    #[Computed]
    public function history(): Collection
    {
        if ($this->employee === null) {
            return new Collection;
        }

        return $this->employee->inventoryCustodies()
            ->whereNotNull('returned_at')
            ->with(['asset' => fn ($query) => $query->withTrashed()->with('category')])
            ->latest('returned_at')
            ->limit(50)
            ->get();
    }

    /**
     * The asset the report dialog is about, only while it is open.
     */
    #[Computed]
    public function reportAsset(): ?Asset
    {
        if (! $this->showReportModal || $this->reportAssetId === null || $this->employee === null) {
            return null;
        }

        return Asset::query()->heldBy($this->employee)->whereKey($this->reportAssetId)->first();
    }

    /**
     * The employee's own custody, confirmed through AcknowledgeCustody. A
     * second click changes nothing: the Action is idempotent.
     */
    public function confirmReceipt(int $custodyId): void
    {
        $custody = $this->ownEmployee()->inventoryCustodies()->whereKey($custodyId)->firstOrFail();

        $this->resetErrorBag();

        try {
            app(AcknowledgeCustody::class)->handle($custody);
        } catch (InvalidAssetState $refused) {
            $this->addError('confirm', __('inventory.mine.refused', ['reason' => $refused->getMessage()]));

            return;
        }

        unset($this->held, $this->pending, $this->confirmed);

        Flux::toast(variant: 'success', text: __('inventory.custody.toasts.acknowledged'));
    }

    /**
     * Open the report dialog for an asset the employee holds.
     */
    public function openReport(int $assetId): void
    {
        $asset = $this->ownAsset($assetId);

        Gate::authorize('report', $asset);

        $targets = CustodyOptions::problemTargets($asset->status);

        if ($targets === []) {
            return;
        }

        $this->resetValidation();
        $this->reportForm = ['target' => $targets[0]->value, 'note' => ''];
        $this->reportAssetId = $asset->id;
        $this->showReportModal = true;
    }

    public function closeReport(): void
    {
        $this->showReportModal = false;
        $this->reportAssetId = null;
        $this->reportForm = ['target' => '', 'note' => ''];
        $this->resetValidation();
    }

    /**
     * Report the chosen asset broken or missing. The custody stays open.
     */
    public function reportProblem(): void
    {
        abort_if($this->reportAssetId === null, 404);

        $asset = $this->ownAsset($this->reportAssetId);

        Gate::authorize('report', $asset);

        $allowed = array_map(fn (AssetStatus $target): string => $target->value, CustodyOptions::problemTargets($asset->status));

        $this->validate([
            'reportForm.target' => ['required', Rule::in($allowed)],
            'reportForm.note' => ['nullable', 'string', 'max:2000'],
        ], ['reportForm.target.in' => __('inventory.custody.validation.target')], [
            'reportForm.target' => __('inventory.custody.fields.target'),
            'reportForm.note' => __('inventory.custody.fields.note'),
        ]);

        try {
            app(ReportAssetCondition::class)->handle($asset, AssetStatus::from($this->reportForm['target']), $this->reportForm['note']);
        } catch (InvalidAssetState $refused) {
            $this->addError('report', $refused->getMessage());

            return;
        }

        $this->closeReport();
        unset($this->held, $this->pending, $this->confirmed);

        Flux::toast(variant: 'success', text: __('inventory.custody.toasts.reported'));
    }

    /**
     * The signed-in user's employee, or a 404 when none is linked.
     */
    private function ownEmployee(): Employee
    {
        return $this->employee ?? abort(404);
    }

    /**
     * One asset the employee holds, found through their own rows.
     */
    private function ownAsset(int $assetId): Asset
    {
        return Asset::query()->heldBy($this->ownEmployee())->whereKey($assetId)->firstOrFail();
    }
};
?>

<x-desk.register heading-id="mine-heading" :title="__('inventory.mine.title')" data-tour="inventory-mine">
    @if ($this->employee === null)
        <x-center-empty-state icon="user" :title="__('inventory.mine.no_employee.heading')" :description="__('inventory.mine.no_employee.body')" data-test="mine-no-employee" />
    @else
        @php
            $pending = $this->pending;
            $confirmed = $this->confirmed;
            $history = $this->history;
        @endphp

        {{-- The container the card grids measure themselves against (@2xl:grid-cols-2). --}}
        <div class="@container flex flex-col gap-8" data-tour="inventory-mine-lists">
            <p class="max-w-prose text-body text-secondary-medium dark:text-ink-muted">{{ __('inventory.mine.intro') }}</p>

            @error('confirm')
                <x-ui.alert tone="danger" data-test="confirm-refusal">{{ $message }}</x-ui.alert>
            @enderror

            @if ($pending->isEmpty() && $confirmed->isEmpty() && $history->isEmpty())
                <x-center-empty-state icon="inbox" :title="__('inventory.mine.empty.heading')" :description="__('inventory.mine.empty.body')" data-test="mine-empty" />
            @endif

            @if ($pending->isNotEmpty())
                <section class="flex flex-col gap-3" aria-labelledby="mine-pending-title" data-test="mine-pending" data-tour="inventory-mine-pending">
                    <div>
                        <h2 id="mine-pending-title" class="text-lg font-bold text-secondary-dark dark:text-ink">{{ __('inventory.mine.pending.title') }} <span class="dk-num text-secondary-medium dark:text-ink-muted">{{ $pending->count() }}</span></h2>
                        <p class="text-sm text-secondary-medium dark:text-ink-muted">{{ __('inventory.mine.pending.hint') }}</p>
                    </div>
                    <ul class="grid gap-3 @2xl:grid-cols-2" role="list">
                        @foreach ($pending as $asset)
                            <li wire:key="pending-{{ $asset->id }}">
                                @include('inventory::pages.mine._index-item', ['asset' => $asset, 'custody' => $asset->openCustody, 'mode' => 'pending'])
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endif

            @if ($confirmed->isNotEmpty())
                <section class="flex flex-col gap-3" aria-labelledby="mine-held-title" data-test="mine-held" data-tour="inventory-mine-held">
                    <div>
                        <h2 id="mine-held-title" class="text-lg font-bold text-secondary-dark dark:text-ink">{{ __('inventory.mine.held.title') }} <span class="dk-num text-secondary-medium dark:text-ink-muted">{{ $confirmed->count() }}</span></h2>
                        <p class="text-sm text-secondary-medium dark:text-ink-muted">{{ __('inventory.mine.held.hint') }}</p>
                    </div>
                    <ul class="grid gap-3 @2xl:grid-cols-2" role="list">
                        @foreach ($confirmed as $asset)
                            <li wire:key="held-{{ $asset->id }}">
                                @include('inventory::pages.mine._index-item', ['asset' => $asset, 'custody' => $asset->openCustody, 'mode' => 'held'])
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endif

            @if ($history->isNotEmpty())
                <details class="group flex flex-col gap-3" data-test="mine-returned" data-tour="inventory-mine-returned" wire:ignore.self>
                    <summary class="flex cursor-pointer list-none items-center justify-between gap-3 rounded-surface border border-line-soft bg-card px-4 py-3 shadow-e1 [&::-webkit-details-marker]:hidden">
                        <span>
                            <span class="block text-lg font-bold text-secondary-dark dark:text-ink">{{ __('inventory.mine.returned.title') }} <span class="dk-num text-secondary-medium dark:text-ink-muted">{{ $history->count() }}</span></span>
                            <span class="block text-sm text-secondary-medium dark:text-ink-muted">{{ __('inventory.mine.returned.hint') }}</span>
                        </span>
                        <flux:icon.chevron-down class="size-5 shrink-0 text-secondary-medium transition-transform group-open:rotate-180 dark:text-ink-muted" />
                    </summary>
                    <ul class="mt-3 grid gap-3 @2xl:grid-cols-2" role="list">
                        @foreach ($history as $custody)
                            <li wire:key="returned-{{ $custody->id }}">
                                @include('inventory::pages.mine._index-item', ['asset' => $custody->asset, 'custody' => $custody, 'mode' => 'returned'])
                            </li>
                        @endforeach
                    </ul>
                </details>
            @endif
        </div>

        @include('inventory::pages.mine._index-report')
    @endif
</x-desk.register>
