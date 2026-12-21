<?php

use App\Enums\FileType;
use App\Enums\MediaCollection;
use App\Models\Media;
use App\Rules\SecureUpload;
use Flux\Flux;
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
use Livewire\WithFileUploads;
use Modules\Hr\Models\Employee;
use Modules\Inventory\Actions\Assets\ReportAssetCondition;
use Modules\Inventory\Actions\Custody\AcknowledgeCustody;
use Modules\Inventory\Actions\Custody\AssignAsset;
use Modules\Inventory\Actions\Custody\ReturnAsset;
use Modules\Inventory\Enums\AssetCondition;
use Modules\Inventory\Enums\AssetStatus;
use Modules\Inventory\Enums\HolderType;
use Modules\Inventory\Exceptions\InvalidAssetState;
use Modules\Inventory\Models\Asset;
use Modules\Inventory\Models\Custody;
use Modules\Inventory\Models\Disposal;
use Modules\Inventory\Support\AssetFiles;
use Modules\Inventory\Support\CustodyHistory;
use Modules\Inventory\Support\CustodyOptions;

/*
 * One page per asset: what it is, where it is, who holds it, plus notes, files
 * and its activity. Loaded only through Asset::visibleTo, so an asset outside
 * the user's scope (or a foreign id) is a 404; a visible one they may not view
 * is a 403. The id is locked and every request reads the record again, so a
 * holder who hands the device back loses the page at once. Only the active
 * tab's body renders. Photos are shown to anyone who may view the asset;
 * documents (the invoice shows the price) and the upload / remove controls
 * need `update`.
 *
 * Custody (I07): the header menu hands the asset over, takes it back and
 * reports it broken / missing / back, each behind its own ability and the
 * asset's state; the dialogs validate here and write only through the
 * Actions, and every method re-reads the asset through visibleTo() and
 * authorizes first. The open custody is always resolved on the server from
 * the locked asset id. A refusal of the register (InvalidAssetState) is an
 * error on the dialog, never a 500.
 */
new #[Layout('layouts::desk'), Title('inventory.assets.show.title')] class extends Component {
    use WithFileUploads;

    public const TABS = ['details', 'custody', 'notes', 'files', 'activity'];

    #[Locked]
    public int $assetId;

    #[Url(except: 'details')]
    public string $tab = 'details';

    /** The file chosen in the files tab (a Livewire temporary upload). */
    public $upload = null;

    /** 'photo' or 'document'. */
    public string $uploadKind = 'photo';

    public bool $showAssignModal = false;

    /** @var array{holder_type: string, holder_id: string, condition: string, notes: string} */
    public array $assignForm = ['holder_type' => 'employee', 'holder_id' => '', 'condition' => '', 'notes' => ''];

    /** The employee picker's search, answered on the server (employeeResults). */
    public string $holderSearch = '';

    public bool $showReturnModal = false;

    /** @var array{condition: string, mark_broken: bool, notes: string} */
    public array $returnForm = ['condition' => '', 'mark_broken' => false, 'notes' => ''];

    public bool $showReportModal = false;

    /** @var array{target: string, note: string} */
    public array $reportForm = ['target' => '', 'note' => ''];

    public function mount(int $asset): void
    {
        $record = Asset::query()->visibleTo(Auth::user())->findOrFail($asset);

        Gate::authorize('view', $record);

        $this->assetId = $record->id;
        $this->normaliseTab();
    }

    public function updatedTab(): void
    {
        $this->normaliseTab();
    }

    /**
     * Store the chosen file on the asset, as a photo or a document.
     */
    public function uploadFile(): void
    {
        $record = $this->loadRecord();

        Gate::authorize('update', $record);

        $this->validate(['uploadKind' => ['required', Rule::in(['photo', 'document'])]]);

        $isPhoto = $this->uploadKind === 'photo';
        $types = implode(',', $isPhoto ? [FileType::Jpg->value, FileType::Png->value] : FileType::values());

        $this->validate(
            ['upload' => ['required', 'bail', 'file', 'max:5120', 'mimes:'.$types, 'extensions:'.$types, new SecureUpload]],
            ['upload.required' => __('inventory.assets.files.validation.required')],
            ['upload' => __('inventory.assets.files.file')],
        );

        app(AssetFiles::class)->attach($record, Auth::user(), $isPhoto ? MediaCollection::Photo : MediaCollection::Other, $this->upload);

        $this->reset('upload');
        unset($this->files);

        Flux::toast(variant: 'success', text: __('inventory.assets.files.toasts.uploaded'));
    }

    /**
     * Remove one file of this asset; a media id of another record is a 404.
     */
    public function removeFile(int $mediaId): void
    {
        $record = $this->loadRecord();

        Gate::authorize('update', $record);

        app(AssetFiles::class)->remove($record, Auth::user(), $mediaId);

        unset($this->files);

        Flux::toast(variant: 'success', text: __('inventory.assets.files.toasts.removed'));
    }

    public function openAssign(): void
    {
        $record = $this->loadRecord();

        Gate::authorize('assign', $record);

        $this->resetAssign();
        $this->assignForm['condition'] = $record->condition->value;
        $this->showAssignModal = true;
    }

    public function closeAssign(): void
    {
        $this->showAssignModal = false;
        $this->resetAssign();
    }

    /**
     * A new holder type clears the holder picked for the previous one.
     */
    public function updatedAssignForm(mixed $value, string $key): void
    {
        if ($key === 'holder_type') {
            $this->assignForm['holder_id'] = '';
            $this->holderSearch = '';
            $this->resetValidation('assignForm.holder_id');
        }
    }

    /**
     * Pick one employee from the search results; only one the actor may
     * hand this asset to.
     */
    public function chooseEmployee(int $employeeId): void
    {
        $record = $this->loadRecord();

        Gate::authorize('assign', $record);

        if (CustodyOptions::employeeName($record, Auth::user(), $employeeId) === null) {
            $this->addError('assignForm.holder_id', __('inventory.custody.validation.holder'));

            return;
        }

        $this->assignForm['holder_type'] = HolderType::Employee->value;
        $this->assignForm['holder_id'] = (string) $employeeId;
        $this->resetValidation('assignForm.holder_id');
    }

    /**
     * Hand the asset over through AssignAsset.
     */
    public function assignAsset(): void
    {
        $record = $this->loadRecord();

        Gate::authorize('assign', $record);

        $user = Auth::user();
        $type = HolderType::tryFrom($this->assignForm['holder_type']);

        $this->validate([
            'assignForm.holder_type' => ['required', Rule::in(array_map(fn (HolderType $holderType): string => $holderType->value, CustodyOptions::HolderTypes))],
            'assignForm.holder_id' => ['required', 'integer', function (string $attribute, mixed $value, \Closure $fail) use ($record, $user, $type): void {
                if ($type === null || ! CustodyOptions::offersHolder($record, $user, $type, (int) $value)) {
                    $fail(__('inventory.custody.validation.holder'));
                }
            }],
            'assignForm.condition' => ['required', Rule::enum(AssetCondition::class)],
            'assignForm.notes' => ['nullable', 'string', 'max:2000'],
        ], [], [
            'assignForm.holder_type' => __('inventory.custody.fields.holder_type'),
            'assignForm.holder_id' => __('inventory.custody.fields.holder'),
            'assignForm.condition' => __('inventory.custody.fields.condition'),
            'assignForm.notes' => __('inventory.custody.fields.notes'),
        ]);

        try {
            app(AssignAsset::class)->handle($record, HolderType::from($this->assignForm['holder_type']), (int) $this->assignForm['holder_id'], AssetCondition::from($this->assignForm['condition']), $this->assignForm['notes']);
        } catch (InvalidAssetState $refused) {
            $this->addError('assign', $refused->getMessage());

            return;
        }

        $this->closeAssign();
        $this->refreshCustody();

        Flux::toast(variant: 'success', text: __('inventory.custody.toasts.assigned'));
    }

    public function openReturn(): void
    {
        $record = $this->loadRecord();

        Gate::authorize('return', $record);

        $this->resetReturn();
        $this->returnForm['condition'] = $record->condition->value;
        $this->showReturnModal = true;
    }

    public function closeReturn(): void
    {
        $this->showReturnModal = false;
        $this->resetReturn();
    }

    /**
     * "Mark as broken" belongs to a poor condition only (D7): another
     * condition clears it.
     */
    public function updatedReturnForm(mixed $value, string $key): void
    {
        if ($key === 'condition' && $value !== AssetCondition::Poor->value) {
            $this->returnForm['mark_broken'] = false;
        }
    }

    /**
     * Take the asset back through ReturnAsset; the open custody is the
     * asset's own, found here, never one the browser names.
     */
    public function returnAsset(): void
    {
        $record = $this->loadRecord();

        Gate::authorize('return', $record);

        $this->validate([
            'returnForm.condition' => ['required', Rule::enum(AssetCondition::class)],
            'returnForm.mark_broken' => ['boolean', function (string $attribute, mixed $value, \Closure $fail): void {
                if ((bool) $value && $this->returnForm['condition'] !== AssetCondition::Poor->value) {
                    $fail(__('inventory.errors.mark_broken_needs_poor'));
                }
            }],
            'returnForm.notes' => ['nullable', 'string', 'max:2000'],
        ], [], [
            'returnForm.condition' => __('inventory.custody.fields.condition_in'),
            'returnForm.mark_broken' => __('inventory.custody.return.mark_broken'),
            'returnForm.notes' => __('inventory.custody.fields.notes'),
        ]);

        $custody = $record->openCustody()->first();

        try {
            if ($custody === null) {
                throw InvalidAssetState::custodyClosed();
            }

            app(ReturnAsset::class)->handle($custody, AssetCondition::from($this->returnForm['condition']), $this->returnForm['notes'], (bool) $this->returnForm['mark_broken']);
        } catch (InvalidAssetState $refused) {
            $this->addError('return', $refused->getMessage());

            return;
        }

        $this->closeReturn();
        $this->refreshCustody();

        Flux::toast(variant: 'success', text: __('inventory.custody.toasts.returned'));
    }

    /**
     * Open the report dialog on $target, one of the statuses on offer.
     */
    public function openReport(string $target): void
    {
        $record = $this->loadRecord();

        Gate::authorize('report', $record);

        $status = AssetStatus::tryFrom($target);

        if ($status === null || ! in_array($status, CustodyOptions::reportTargets($record, Auth::user()), true)) {
            return;
        }

        $this->resetValidation();
        $this->reportForm = ['target' => $status->value, 'note' => ''];
        $this->showReportModal = true;
    }

    public function closeReport(): void
    {
        $this->showReportModal = false;
        $this->reportForm = ['target' => '', 'note' => ''];
        $this->resetValidation();
    }

    /**
     * Report the asset broken / missing, or put it back, through
     * ReportAssetCondition.
     */
    public function reportCondition(): void
    {
        $record = $this->loadRecord();

        Gate::authorize('report', $record);

        $targets = array_map(fn (AssetStatus $status): string => $status->value, CustodyOptions::reportTargets($record, Auth::user()));

        $this->validate([
            'reportForm.target' => ['required', Rule::in($targets)],
            'reportForm.note' => ['nullable', 'string', 'max:2000'],
        ], ['reportForm.target.in' => __('inventory.custody.validation.target')], [
            'reportForm.target' => __('inventory.custody.fields.target'),
            'reportForm.note' => __('inventory.custody.fields.note'),
        ]);

        try {
            app(ReportAssetCondition::class)->handle($record, AssetStatus::from($this->reportForm['target']), $this->reportForm['note']);
        } catch (InvalidAssetState $refused) {
            $this->addError('report', $refused->getMessage());

            return;
        }

        $this->closeReport();
        $this->refreshCustody();

        Flux::toast(variant: 'success', text: __('inventory.custody.toasts.reported'));
    }

    /**
     * Confirm receipt of the asset's open custody (CustodyPolicy::acknowledge).
     */
    public function acknowledgeReceipt(): void
    {
        $record = $this->loadRecord();
        $custody = $record->openCustody()->first();

        if ($custody === null) {
            Gate::authorize('view', $record);
            $this->addError('acknowledge', InvalidAssetState::custodyClosed()->getMessage());

            return;
        }

        Gate::authorize('acknowledge', $custody);

        try {
            app(AcknowledgeCustody::class)->handle($custody);
        } catch (InvalidAssetState $refused) {
            $this->addError('acknowledge', $refused->getMessage());

            return;
        }

        $this->refreshCustody();

        Flux::toast(variant: 'success', text: __('inventory.custody.toasts.acknowledged'));
    }

    /**
     * The asset with what the header and the details tab print.
     */
    #[Computed]
    public function record(): Asset
    {
        return $this->loadRecord(['category:id,name_en,name_ar,has_specs', 'city:id,name_en,name_ar', 'center:id,name_en,name_ar', 'employee:'.implode(',', Employee::NameColumns), 'openCustody', 'openCustody.center:id,name_en,name_ar', 'inTransitItem.transfer.toCity:id,name_en,name_ar']);
    }

    /**
     * The custody tab's history, newest first, in a fixed number of queries.
     *
     * @return array{custodies: \Illuminate\Database\Eloquent\Collection<int, Custody>, users: array<int, string>}
     */
    #[Computed]
    public function custodyHistory(): array
    {
        return CustodyHistory::of($this->record);
    }

    /**
     * The statuses the user may report this asset in.
     *
     * @return list<AssetStatus>
     */
    #[Computed]
    public function reportTargets(): array
    {
        return CustodyOptions::reportTargets($this->record, Auth::user());
    }

    /**
     * Employees matching the picker's search: id => name, at most
     * CustodyOptions::SearchLimit, only while the assign dialog asks for one.
     *
     * @return array<int, string>
     */
    #[Computed]
    public function employeeResults(): array
    {
        if (! $this->showAssignModal || $this->assignForm['holder_type'] !== HolderType::Employee->value || ! $this->mayAssign()) {
            return [];
        }

        return CustodyOptions::searchEmployees($this->record, Auth::user(), $this->holderSearch);
    }

    /**
     * The picked employee's name, for the line under the search.
     */
    #[Computed]
    public function chosenEmployeeName(): ?string
    {
        $employeeId = (int) $this->assignForm['holder_id'];

        if ($this->assignForm['holder_type'] !== HolderType::Employee->value || $employeeId === 0 || ! $this->mayAssign()) {
            return null;
        }

        return CustodyOptions::employeeName($this->record, Auth::user(), $employeeId);
    }

    /**
     * Centers or departments for the assign dialog's picker: id => name.
     *
     * @return array<int, string>
     */
    #[Computed]
    public function holderOptions(): array
    {
        if (! $this->mayAssign()) {
            return [];
        }

        return match (HolderType::tryFrom($this->assignForm['holder_type'])) {
            HolderType::Center => CustodyOptions::centers($this->record, Auth::user()),
            HolderType::Department => CustodyOptions::departments(),
            default => [],
        };
    }

    /**
     * The files tab's rows in one query: photos for anyone who may view the
     * asset, documents only for someone who may update it.
     *
     * @return array{photos: Collection<int, Media>, documents: Collection<int, Media>}
     */
    #[Computed]
    public function files(): array
    {
        $collections = [MediaCollection::Photo->value];

        if (Auth::user()->can('update', $this->record)) {
            $collections[] = MediaCollection::Other->value;
        }

        $files = $this->record->files()->whereIn('collection', $collections)->get();

        return [
            'photos' => $files->filter(fn ($media): bool => $media->collection === MediaCollection::Photo)->values(),
            'documents' => $files->filter(fn ($media): bool => $media->collection === MediaCollection::Other)->values(),
        ];
    }

    /**
     * @return list<array{key: string, label: string, test: string}>
     */
    #[Computed]
    public function tabs(): array
    {
        return array_map(
            fn (string $key): array => ['key' => $key, 'label' => __('inventory.assets.show.tabs.'.$key), 'test' => 'asset-tab-'.$key],
            self::TABS,
        );
    }

    /**
     * @param  list<string>  $with
     */
    protected function loadRecord(array $with = []): Asset
    {
        return Asset::query()->visibleTo(Auth::user())->with($with)->findOrFail($this->assetId);
    }

    /**
     * The assign dialog's pickers answer only someone who may hand this asset
     * over: its flag, search and form are public state a browser can set
     * without going through openAssign().
     */
    protected function mayAssign(): bool
    {
        return Auth::user()->can('assign', $this->record);
    }

    protected function resetAssign(): void
    {
        $this->assignForm = ['holder_type' => HolderType::Employee->value, 'holder_id' => '', 'condition' => '', 'notes' => ''];
        $this->holderSearch = '';
        $this->resetValidation();
    }

    protected function resetReturn(): void
    {
        $this->returnForm = ['condition' => '', 'mark_broken' => false, 'notes' => ''];
        $this->resetValidation();
    }

    /**
     * Read the asset, its menu and its history again after a custody write.
     */
    protected function refreshCustody(): void
    {
        unset($this->record, $this->custodyHistory, $this->reportTargets);
    }

    protected function normaliseTab(): void
    {
        if (! in_array($this->tab, self::TABS, true)) {
            $this->tab = 'details';
        }
    }
};
?>

@use('App\Support\BackUrl')
@use('Illuminate\Support\HtmlString')
@use('Modules\Inventory\Support\AssetHolder')

@php
    $record = $this->record;
    $holder = AssetHolder::name($record);
    $location = trim($record->city->name.($record->center !== null ? ' · '.$record->center->name : ''), ' ·');
    $brandModel = trim($record->brand.' '.$record->model);
    $subtitle = $record->category->name.($brandModel !== '' ? ' · '.$brandModel : '');
    $title = new HtmlString('<span dir="ltr">'.e($record->asset_tag).'</span>');

    /* Each custody entry needs its ability and the asset's state; nothing is offered for a sold or disposed asset. */
    $user = auth()->user();
    $openCustody = $record->openCustody;
    $canAssign = $openCustody === null && $record->status->isAssignable() && $record->inTransitItem === null && $user->can('assign', $record);
    $canReturn = $openCustody !== null && $user->can('return', $record);
    $reportTargets = $this->reportTargets;
    $problemTarget = collect($reportTargets)->first(fn (AssetStatus $target): bool => $target !== AssetStatus::InStock);
    $canRestore = in_array(AssetStatus::InStock, $reportTargets, true);
    $canTransfer = $record->status === AssetStatus::InStock && $record->inTransitItem === null && $user->can('transfer', $record);
    $canRequestDisposal = in_array($record->status, Disposal::REQUESTABLE_STATUSES, true) && $user->can('requestDisposal', $record) && ! $record->isOnOpenTransfer();
@endphp

<section class="@container/show flex flex-col gap-5" data-asset-show>
    <x-ui.detail-header
        :back="BackUrl::for(route('inventory.assets.index'))"
        :breadcrumbs="[
            ['label' => __('inventory.assets.title'), 'url' => route('inventory.assets.index')],
            ['label' => $record->asset_tag],
        ]"
        :title="$title"
        :subtitle="$subtitle"
    >
        <x-slot:badge>
            <x-inventory::status-badge :status="$record->status" />
            <x-inventory::in-transit-badge :item="$record->inTransitItem" />
        </x-slot:badge>

        <x-slot:meta>
            <span data-test="header-holder"><span class="font-medium">{{ __('inventory.assets.columns.holder') }}:</span> <span dir="auto">{{ $holder !== '' ? $holder : '—' }}</span></span>
            <span data-test="header-location"><span class="font-medium">{{ __('inventory.assets.columns.location') }}:</span> <span dir="auto">{{ $location }}</span></span>
            <span data-test="header-condition"><span class="font-medium">{{ __('inventory.assets.form.fields.condition') }}:</span> {{ $record->condition->label() }}</span>
            <span data-test="header-verified"><span class="font-medium">{{ __('inventory.assets.columns.last_verified') }}:</span> {{ $record->last_verified_at?->translatedFormat(__('formats.date')) ?? __('inventory.assets.show.never_verified') }}</span>
        </x-slot:meta>

        <x-slot:actions>
            @can('update', $record)
                <x-button variant="quiet" icon="pencil-square" :href="route('inventory.assets.edit', $record->id)" wire:navigate data-test="edit-asset">{{ __('common.edit') }}</x-button>
            @endcan
        </x-slot:actions>

        @if ($canAssign || $canReturn || $problemTarget !== null || $canRestore || $canTransfer)
            <x-slot:menu>
                @if ($canTransfer)
                    <flux:menu.item icon="arrow-right-circle" :href="route('inventory.transfers.index', ['add' => $record->id])" wire:navigate data-test="add-to-transfer">{{ __('inventory.transfers.add_to_transfer') }}</flux:menu.item>
                @endif
                @if ($canAssign)
                    <flux:menu.item icon="arrow-up-tray" wire:click="openAssign" data-test="assign-asset">{{ __('inventory.custody.menu.assign') }}</flux:menu.item>
                @endif
                @if ($canReturn)
                    <flux:menu.item icon="arrow-uturn-left" wire:click="openReturn" data-test="return-asset">{{ __('inventory.custody.menu.return') }}</flux:menu.item>
                @endif
                @if ($problemTarget !== null)
                    <flux:menu.item icon="exclamation-triangle" wire:click="openReport('{{ $problemTarget->value }}')" data-test="report-problem">{{ __('inventory.custody.menu.report_problem') }}</flux:menu.item>
                @endif
                @if ($canRestore)
                    <flux:menu.item icon="check-circle" wire:click="openReport('{{ AssetStatus::InStock->value }}')" data-test="report-restore">{{ CustodyOptions::targetLabel($record->status, AssetStatus::InStock) }}</flux:menu.item>
                @endif
            </x-slot:menu>
        @endif
        @if ($canRequestDisposal)
            <x-slot:menuDanger>
                <flux:menu.item variant="danger" icon="archive-box-x-mark" :href="route('inventory.disposals.index', ['request' => $record->id])" wire:navigate data-test="request-disposal">{{ __('inventory.disposals.request_menu') }}</flux:menu.item>
            </x-slot:menuDanger>
        @endif
    </x-ui.detail-header>

    <x-ui.relation-tabs :tabs="$this->tabs" :active="$tab" />

    @if ($tab === 'details')
        @include('inventory::pages.assets._show-details', ['record' => $record])
    @elseif ($tab === 'custody')
        @include('inventory::pages.assets._show-custody', ['record' => $record, 'holder' => $holder])
    @elseif ($tab === 'notes')
        @include('inventory::pages.assets._show-notes', ['record' => $record])
    @elseif ($tab === 'files')
        @include('inventory::pages.assets._show-files', ['record' => $record, 'files' => $this->files])
    @elseif ($tab === 'activity')
        @include('inventory::pages.assets._show-activity', ['record' => $record])
    @endif

    @include('inventory::pages.assets._show-custody-modals', ['record' => $record, 'holder' => $holder, 'reportTargets' => $reportTargets])
</section>
