<?php

use App\Support\Like;
use Flux\Flux;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Renderless;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use Modules\Hr\Models\Employee;
use Modules\Inventory\Actions\Audits\AddAuditItem;
use Modules\Inventory\Actions\Audits\CloseAudit;
use Modules\Inventory\Actions\Audits\RecordAuditItem;
use Modules\Inventory\Enums\AssetStatus;
use Modules\Inventory\Enums\AuditResult;
use Modules\Inventory\Exceptions\InvalidAssetState;
use Modules\Inventory\Models\Asset;
use Modules\Inventory\Models\Audit;
use Modules\Inventory\Models\AuditItem;
use Modules\Inventory\Support\AssetHolder;
use Modules\Inventory\Support\AuditSummary;

/*
 * One stock-take. Loaded only through Audit::visibleTo (another city's audit,
 * or a forged id, is a 404; `view` is then checked) and re-read on every
 * request: the id is locked.
 *
 * The checklist is built for a phone and 300 items. It is paged (50 rows, in
 * holder order, a group heading above each holder), and a row is saved by ONE
 * small request: `record()` is #[Renderless], so the answer carries a few
 * numbers and no HTML, and the 50 rows are neither queried nor drawn again.
 * Each row keeps its own state in the browser (Alpine), keyed by wire:key, so
 * a later render of the page (a search, a page change) leaves a row alone. The
 * progress bar is fed by the same answer. Nothing is bound with wire:model per
 * row, so the component snapshot stays tiny.
 *
 * Every write goes through the Actions of Audits\*, which authorize and lock;
 * a refusal (InvalidAssetState) is returned to the row, or shown in the
 * dialog, never a 500. A closed audit is read-only: no record buttons.
 */
new #[Layout('layouts::desk'), Title('inventory.audits.show.title')] class extends Component
{
    use WithPagination;

    private const PAGE_SIZE = 50;

    private const NOTE_LIMIT = 500;

    #[Locked]
    public int $auditId;

    #[Url(except: '')]
    public string $search = '';

    /** 'all' or 'pending' (items with no result yet). */
    #[Url(except: 'all')]
    public string $show = 'all';

    public bool $showAddModal = false;

    public string $addSearch = '';

    #[Locked]
    public ?int $addAssetId = null;

    public string $addNote = '';

    public bool $showCloseModal = false;

    public bool $markRestMissing = false;

    public function mount(int $audit): void
    {
        $record = Audit::query()->visibleTo(Auth::user())->findOrFail($audit);

        Gate::authorize('view', $record);

        $this->auditId = $record->id;
        $this->normaliseShow();
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedShow(): void
    {
        $this->normaliseShow();
        $this->resetPage();
    }

    #[Computed]
    public function audit(): Audit
    {
        return Audit::query()
            ->visibleTo(Auth::user())
            ->with(['city:id,name_en,name_ar', 'center:id,name_en,name_ar', 'startedBy:id', 'closedBy:id'])
            ->findOrFail($this->auditId);
    }

    /**
     * One page of the checklist, in holder order.
     *
     * @return LengthAwarePaginator<int, AuditItem>
     */
    #[Computed]
    public function items(): LengthAwarePaginator
    {
        $pattern = Like::contains($this->search);

        return AuditItem::query()
            ->select('inventory_audit_items.*')
            ->join('inventory_assets as asset', 'asset.id', '=', 'inventory_audit_items.asset_id')
            ->where('inventory_audit_items.audit_id', $this->auditId)
            ->when(trim($this->search) !== '', fn ($query) => $query->where(fn ($match) => $match
                ->whereLike('asset.asset_tag', $pattern)
                ->orWhereLike('asset.serial_number', $pattern)))
            ->when($this->show === 'pending', fn ($query) => $query->whereNull('inventory_audit_items.result'))
            ->orderBy('asset.holder_type')
            ->orderBy('asset.employee_id')
            ->orderBy('asset.department_id')
            ->orderBy('asset.center_id')
            ->orderBy('asset.asset_tag')
            ->orderBy('inventory_audit_items.id')
            ->with([
                'asset:id,asset_tag,serial_number,category_id,brand,model,status,city_id,center_id,holder_type,employee_id,department_id,holder_label',
                'asset.category:id,name_en,name_ar',
                'asset.center:id,name_en,name_ar',
                'asset.employee:'.implode(',', Employee::NameColumns),
                ...array_map(fn (string $relation): string => 'asset.'.$relation, AssetHolder::HolderRelations),
            ])
            ->paginate(self::PAGE_SIZE);
    }

    /**
     * The page's rows under their holder's name, in page order.
     *
     * @return Collection<string, Collection<int, AuditItem>>
     */
    #[Computed]
    public function groups(): Collection
    {
        return $this->items->getCollection()->groupBy(function (AuditItem $item): string {
            $holder = AssetHolder::name($item->asset);

            return $holder !== '' ? $holder : __('inventory.audits.show.no_holder');
        });
    }

    /**
     * @return array{recorded: int, total: int}
     */
    #[Computed]
    public function progress(): array
    {
        return AuditSummary::progress($this->auditId);
    }

    /**
     * The close summary and its discrepancy items, for a closed audit.
     *
     * @return array{summary: array<string, int>, discrepancies: Collection<int, AuditItem>}
     */
    #[Computed]
    public function closeSummary(): array
    {
        return [
            'summary' => AuditSummary::of($this->audit),
            'discrepancies' => AuditSummary::discrepancies($this->audit)
                ->with(['asset:id,asset_tag,category_id,brand,model,city_id,center_id', 'asset.category:id,name_en,name_ar', 'asset.city:id,name_en,name_ar', 'asset.center:id,name_en,name_ar'])
                ->limit(200)
                ->get(),
        ];
    }

    /**
     * Save one row: authorize, write through RecordAuditItem, answer a few
     * numbers. Renderless, so nothing is drawn again. The asset id is only a
     * claim: the Action refuses one that is not an item of THIS audit.
     *
     * @return array{ok: bool, message: string|null, recorded: int, total: int}
     */
    #[Renderless]
    public function record(int $assetId, string $result, string $note = ''): array
    {
        $audit = $this->loadAudit();
        $outcome = AuditResult::tryFrom($result);

        if ($outcome === null || mb_strlen($note) > self::NOTE_LIMIT) {
            return $this->answer($audit, false, __('inventory.audits.errors.invalid_row'));
        }

        try {
            app(RecordAuditItem::class)->handle($audit, $assetId, $outcome, $note);
        } catch (InvalidAssetState $refused) {
            return $this->answer($audit, false, $refused->getMessage());
        }

        return $this->answer($audit, true, null);
    }

    public function openAdd(): void
    {
        Gate::authorize('record', $this->loadAudit());

        $this->resetAdd();
        $this->showAddModal = true;
    }

    public function closeAdd(): void
    {
        $this->showAddModal = false;
        $this->resetAdd();
    }

    /**
     * Assets the viewer may see that are not on the list yet, found by tag or
     * serial (at least two characters). Offered only to someone who may record.
     *
     * @return Collection<int, Asset>
     */
    #[Computed]
    public function addResults(): Collection
    {
        if (! $this->showAddModal || mb_strlen(trim($this->addSearch)) < 2 || ! Auth::user()->can('record', $this->audit) || ! $this->audit->isOpen()) {
            return new Collection;
        }

        return Asset::query()
            ->visibleTo(Auth::user())
            ->search($this->addSearch)
            ->whereNotIn('status', $this->terminalStatuses())
            ->whereNotIn('id', AuditItem::query()->where('audit_id', $this->auditId)->select('asset_id'))
            ->with(['category:id,name_en,name_ar', 'city:id,name_en,name_ar', 'center:id,name_en,name_ar'])
            ->orderBy('asset_tag')
            ->limit(10)
            ->get(['id', 'asset_tag', 'serial_number', 'category_id', 'brand', 'model', 'city_id', 'center_id', 'status']);
    }

    /**
     * The asset chosen to add, read again through the viewer's scope.
     */
    #[Computed]
    public function chosenAsset(): ?Asset
    {
        if ($this->addAssetId === null) {
            return null;
        }

        return Asset::query()->visibleTo(Auth::user())->with('category:id,name_en,name_ar')->find($this->addAssetId, ['id', 'asset_tag', 'category_id', 'brand', 'model']);
    }

    /**
     * Pick one result of the search. An asset the viewer cannot see, or that
     * is sold or disposed, is refused here (and again by AddAuditItem).
     */
    public function chooseAsset(int $assetId): void
    {
        Gate::authorize('record', $this->loadAudit());

        $this->resetValidation('add');
        $asset = Asset::query()->visibleTo(Auth::user())->find($assetId, ['id', 'status']);

        if ($asset === null || $asset->status->isTerminal()) {
            $this->addAssetId = null;
            $this->addError('add', __('inventory.errors.audit_asset_unavailable'));

            return;
        }

        $this->addAssetId = $asset->id;
    }

    public function addAsset(): void
    {
        $audit = $this->loadAudit();

        Gate::authorize('record', $audit);

        $this->resetValidation();
        $this->validate(['addNote' => ['nullable', 'string', 'max:'.self::NOTE_LIMIT]], [], ['addNote' => __('inventory.audits.add.note')]);

        if ($this->addAssetId === null) {
            $this->addError('add', __('inventory.errors.audit_asset_unavailable'));

            return;
        }

        try {
            app(AddAuditItem::class)->handle($audit, $this->addAssetId, $this->addNote);
        } catch (InvalidAssetState $refused) {
            $this->addError('add', $refused->getMessage());

            return;
        }

        $this->closeAdd();
        Flux::toast(variant: 'success', text: __('inventory.audits.toasts.added'));
    }

    public function openClose(): void
    {
        $audit = $this->loadAudit();

        Gate::authorize('close', $audit);

        if (! $audit->isOpen()) {
            return;
        }

        $this->resetValidation();
        $this->markRestMissing = false;
        $this->showCloseModal = true;
    }

    public function dismissClose(): void
    {
        $this->showCloseModal = false;
        $this->markRestMissing = false;
        $this->resetValidation();
    }

    /**
     * Close through CloseAudit. Items without a result need the explicit
     * confirmation; the Action refuses without it too.
     */
    public function closeAudit(): void
    {
        $audit = $this->loadAudit();

        Gate::authorize('close', $audit);

        $this->resetValidation();

        $progress = AuditSummary::progress($audit->id);
        $unrecorded = $progress['total'] - $progress['recorded'];

        if ($unrecorded > 0 && ! $this->markRestMissing) {
            $this->addError('markRestMissing', InvalidAssetState::auditHasUnrecorded($unrecorded)->getMessage());

            return;
        }

        try {
            app(CloseAudit::class)->handle($audit, $this->markRestMissing);
        } catch (InvalidAssetState $refused) {
            $this->addError('close', $refused->getMessage());

            return;
        }

        $this->dismissClose();
        unset($this->audit, $this->closeSummary);

        Flux::toast(variant: 'success', text: __('inventory.audits.toasts.closed'));
    }

    /**
     * The audit as the viewer may see it, without the page's relations: what
     * every action starts from (a lean read for the renderless save).
     */
    protected function loadAudit(): Audit
    {
        return Audit::query()->visibleTo(Auth::user())->findOrFail($this->auditId);
    }

    /**
     * @return array{ok: bool, message: string|null, recorded: int, total: int}
     */
    protected function answer(Audit $audit, bool $ok, ?string $message): array
    {
        return ['ok' => $ok, 'message' => $message] + AuditSummary::progress($audit->id);
    }

    /**
     * @return list<string>
     */
    protected function terminalStatuses(): array
    {
        return array_values(array_map(
            fn (AssetStatus $status): string => $status->value,
            array_filter(AssetStatus::cases(), fn (AssetStatus $status): bool => $status->isTerminal()),
        ));
    }

    protected function resetAdd(): void
    {
        $this->resetValidation();
        $this->addSearch = '';
        $this->addNote = '';
        $this->addAssetId = null;
        unset($this->addResults, $this->chosenAsset);
    }

    protected function normaliseShow(): void
    {
        if (! in_array($this->show, ['all', 'pending'], true)) {
            $this->show = 'all';
        }
    }
};
?>

@use('App\Support\BackUrl')

@php
    $audit = $this->audit;
    $place = $audit->center?->name ?? $audit->city->name;
    $isOpen = $audit->isOpen();
    $canRecord = $isOpen && auth()->user()->can('record', $audit);
    $progress = $this->progress;
@endphp

<section class="@container/show flex flex-col gap-5" data-audit-show data-audit-open="{{ $isOpen ? '1' : '0' }}">
    <x-ui.detail-header
        :back="BackUrl::for(route('inventory.audits.index'))"
        :breadcrumbs="[
            ['label' => __('inventory.audits.title'), 'url' => route('inventory.audits.index')],
            ['label' => $place],
        ]"
        :title="$place"
        :subtitle="$audit->center !== null ? $audit->city->name : __('inventory.audits.whole_city')"
    >
        <x-slot:badge>
            @if ($isOpen)
                <x-tag tone="warn">{{ __('inventory.audits.status.open') }}</x-tag>
            @else
                <x-tag tone="good">{{ __('inventory.audits.status.closed') }}</x-tag>
            @endif
        </x-slot:badge>

        <x-slot:meta>
            <span data-test="header-started"><span class="font-medium">{{ __('inventory.audits.columns.started') }}:</span> <span dir="auto">{{ $audit->started_at->translatedFormat(__('formats.date')) }} · {{ $audit->startedBy?->name }}</span></span>
            @if (! $isOpen)
                <span data-test="header-closed"><span class="font-medium">{{ __('inventory.audits.columns.closed') }}:</span> <span dir="auto">{{ $audit->closed_at->translatedFormat(__('formats.date')) }} · {{ $audit->closedBy?->name }}</span></span>
            @endif
        </x-slot:meta>

        <x-slot:actions>
            <x-button variant="outline" icon="arrow-down-tray" :href="route('inventory.audits.export', $audit->id)" :wire:navigate="false" data-desk-native data-test="export-audit">{{ __('inventory.audits.export.button') }}</x-button>
            @if ($canRecord && auth()->user()->can('close', $audit))
                <x-button variant="primary" wire:click="openClose" data-test="close-audit">{{ __('inventory.audits.close.button') }}</x-button>
            @endif
        </x-slot:actions>
    </x-ui.detail-header>

    @unless ($isOpen)
        @include('inventory::pages.audits._show-summary', ['summary' => $this->closeSummary['summary'], 'discrepancies' => $this->closeSummary['discrepancies']])
    @endunless

    @include('inventory::pages.audits._show-checklist', ['audit' => $audit, 'canRecord' => $canRecord, 'progress' => $progress])

    @if ($canRecord)
        @include('inventory::pages.audits._show-modals', ['progress' => $progress])
    @endif
</section>
