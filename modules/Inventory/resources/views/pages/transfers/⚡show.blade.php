<?php

use Flux\Flux;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Modules\Inventory\Actions\Transfers\CancelTransfer;
use Modules\Inventory\Actions\Transfers\CloseTransfer;
use Modules\Inventory\Actions\Transfers\ReceiveTransferItem;
use Modules\Inventory\Actions\Transfers\RemoveTransferItem;
use Modules\Inventory\Actions\Transfers\SendTransfer;
use Modules\Inventory\Exceptions\InvalidAssetState;
use Modules\Inventory\Models\Asset;
use Modules\Inventory\Models\Transfer;
use Modules\Inventory\Models\TransferItem;

/*
 * One transfer: where it goes, who sent and received it, and its checklist of
 * assets. Loaded only through Transfer::visibleTo, so a transfer outside the
 * user's cities (or a forged id) is a 404. The source side sends, cancels and
 * edits a draft; the destination confirms each item and closes a transfer in
 * transit with a note. Every method loads the transfer again, authorizes, and
 * writes only through the Actions; a refusal of the register (InvalidAssetState,
 * e.g. an asset id that is not on this transfer) is a toast, never a 500.
 */
new #[Layout('layouts::desk'), Title('inventory.transfers.show.title')] class extends Component {
    #[Locked]
    public int $transferId;

    public bool $showSendModal = false;

    public bool $showCancelModal = false;

    public bool $showReceiveModal = false;

    public bool $showCloseModal = false;

    /** The item the receive dialog is about. */
    #[Locked]
    public ?int $receivingAssetId = null;

    public string $receiveNote = '';

    public string $closeNote = '';

    public function mount(int $transfer): void
    {
        Gate::authorize('viewAny', Transfer::class);

        $record = Transfer::query()->visibleTo(Auth::user())->findOrFail($transfer);

        Gate::authorize('view', $record);

        $this->transferId = $record->id;
    }

    /**
     * The transfer with both ends, the people and the notes the header prints.
     */
    #[Computed]
    public function record(): Transfer
    {
        return $this->loadRecord()->load([
            'fromCity:id,name_en,name_ar', 'toCity:id,name_en,name_ar', 'fromCenter:id,name_en,name_ar', 'toCenter:id,name_en,name_ar',
            'createdBy', 'sentBy', 'receivedBy',
        ]);
    }

    /**
     * The checklist, in the order the assets were added.
     *
     * @return Collection<int, TransferItem>
     */
    #[Computed]
    public function items(): Collection
    {
        return $this->record->items()
            ->with(['asset:id,asset_tag,category_id,brand,model', 'asset.category:id,name_en,name_ar', 'receivedBy'])
            ->orderBy('id')
            ->get();
    }

    /**
     * Which of the checklist's assets the viewer may open: one query for the whole list.
     *
     * @return list<int>
     */
    #[Computed]
    public function openableAssetIds(): array
    {
        return Asset::query()->visibleTo(Auth::user())->whereIn('id', $this->items->pluck('asset_id'))->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();
    }

    public function openSend(): void
    {
        Gate::authorize('send', $this->loadRecord());

        $this->showSendModal = true;
    }

    public function closeSend(): void
    {
        $this->showSendModal = false;
    }

    public function sendTransfer(): void
    {
        $this->act('send', fn (Transfer $transfer) => app(SendTransfer::class)->handle($transfer), 'sent');
        $this->showSendModal = false;
    }

    public function openCancel(): void
    {
        Gate::authorize('cancel', $this->loadRecord());

        $this->showCancelModal = true;
    }

    public function closeCancel(): void
    {
        $this->showCancelModal = false;
    }

    public function cancelTransfer(): void
    {
        $this->act('cancel', fn (Transfer $transfer) => app(CancelTransfer::class)->handle($transfer), 'cancelled');
        $this->showCancelModal = false;
    }

    public function removeItem(int $assetId): void
    {
        $this->act('update', fn (Transfer $transfer) => app(RemoveTransferItem::class)->handle($transfer, $assetId), 'removed');
    }

    public function openReceive(int $assetId): void
    {
        Gate::authorize('receive', $this->loadRecord());

        $this->receivingAssetId = $assetId;
        $this->receiveNote = '';
        $this->resetValidation();
        $this->showReceiveModal = true;
    }

    public function closeReceive(): void
    {
        $this->showReceiveModal = false;
        $this->receivingAssetId = null;
        $this->receiveNote = '';
    }

    public function receiveItem(): void
    {
        $assetId = $this->receivingAssetId;

        if ($assetId === null) {
            return;
        }

        $this->validate(['receiveNote' => ['nullable', 'string', 'max:1000']]);

        $note = $this->receiveNote;
        $this->act('receive', fn (Transfer $transfer) => app(ReceiveTransferItem::class)->handle($transfer, $assetId, $note), 'received');
        $this->closeReceive();
    }

    public function openClose(): void
    {
        Gate::authorize('close', $this->loadRecord());

        $this->closeNote = '';
        $this->resetValidation();
        $this->showCloseModal = true;
    }

    public function closeClose(): void
    {
        $this->showCloseModal = false;
        $this->closeNote = '';
    }

    public function closeTransfer(): void
    {
        Gate::authorize('close', $this->loadRecord());

        $this->validate(['closeNote' => ['required', 'string', 'max:2000']], ['closeNote.required' => __('inventory.errors.transfer_close_note_required')]);

        $note = $this->closeNote;

        if ($this->act('close', fn (Transfer $transfer) => app(CloseTransfer::class)->handle($transfer, $note), 'closed')) {
            $this->showCloseModal = false;
            $this->closeNote = '';
        }
    }

    /**
     * Load the transfer again through the scope, authorize $ability on it, run
     * the Action and toast the outcome. False when the register refused.
     *
     * @param  \Closure(Transfer): mixed  $write
     */
    protected function act(string $ability, \Closure $write, string $toast): bool
    {
        $transfer = $this->loadRecord();

        Gate::authorize($ability, $transfer);

        try {
            $write($transfer);
        } catch (InvalidAssetState $refused) {
            Flux::toast(variant: 'danger', text: $refused->getMessage());

            return false;
        } finally {
            unset($this->record, $this->items, $this->openableAssetIds);
        }

        Flux::toast(variant: 'success', text: __('inventory.transfers.show.toasts.'.$toast));

        return true;
    }

    protected function loadRecord(): Transfer
    {
        return Transfer::query()->visibleTo(Auth::user())->findOrFail($this->transferId);
    }
};
?>

@use('App\Support\BackUrl')
@use('Illuminate\Support\HtmlString')

@php
    $record = $this->record;
    $user = auth()->user();
    $items = $this->items;
    $place = fn ($city, $center): string => trim(($city?->name ?? '').($center !== null ? ' · '.$center->name : ''), ' ·');
    $canSend = $record->isDraft() && $user->can('send', $record);
    $canCancel = $record->isDraft() && $user->can('cancel', $record);
    $canEdit = $record->isDraft() && $user->can('update', $record);
    $canReceive = $record->isInTransit() && $user->can('receive', $record);
    $canClose = $record->isInTransit() && $user->can('close', $record);
    $title = new HtmlString('<span dir="ltr">'.e($record->reference).'</span>');
@endphp

<section class="@container/show flex flex-col gap-5" data-transfer-show>
    <x-ui.detail-header
        :back="BackUrl::for(route('inventory.transfers.index'))"
        :breadcrumbs="[
            ['label' => __('inventory.transfers.title'), 'url' => route('inventory.transfers.index')],
            ['label' => $record->reference],
        ]"
        :title="$title"
        :subtitle="__('inventory.transfers.from_to', ['from' => $place($record->fromCity, $record->fromCenter), 'to' => $place($record->toCity, $record->toCenter)])"
    >
        <x-slot:badge>
            <x-inventory::transfer-status-badge :status="$record->status" />
        </x-slot:badge>

        <x-slot:meta>
            <span data-test="header-from"><span class="font-medium">{{ __('inventory.transfers.show.from') }}:</span> <span dir="auto">{{ $place($record->fromCity, $record->fromCenter) }}</span></span>
            <span data-test="header-to"><span class="font-medium">{{ __('inventory.transfers.show.to') }}:</span> <span dir="auto">{{ $place($record->toCity, $record->toCenter) }}</span></span>
            <span data-test="header-created"><span class="font-medium">{{ __('inventory.transfers.show.created_by') }}:</span> <span dir="auto">{{ $record->createdBy?->name ?? '—' }}</span></span>
            @if ($record->sent_at !== null)
                <span data-test="header-sent"><span class="font-medium">{{ __('inventory.transfers.show.sent') }}:</span> <span dir="auto">{{ __('inventory.transfers.show.by_at', ['user' => $record->sentBy?->name ?? '—', 'date' => $record->sent_at->translatedFormat(__('formats.date'))]) }}</span></span>
            @endif
            @if ($record->received_at !== null)
                <span data-test="header-received"><span class="font-medium">{{ __('inventory.transfers.show.received') }}:</span> <span dir="auto">{{ __('inventory.transfers.show.by_at', ['user' => $record->receivedBy?->name ?? '—', 'date' => $record->received_at->translatedFormat(__('formats.date'))]) }}</span></span>
            @endif
            <span data-test="header-progress">{{ __('inventory.transfers.show.progress', ['received' => $items->whereNotNull('received_at')->count(), 'total' => $items->count()]) }}</span>
        </x-slot:meta>

        <x-slot:actions>
            @if ($canSend)
                <x-button variant="primary" icon="paper-airplane" wire:click="openSend" data-test="send-transfer">{{ __('inventory.transfers.show.actions.send') }}</x-button>
            @endif
            @if ($canClose)
                <x-button variant="outline" icon="x-circle" wire:click="openClose" data-test="close-transfer">{{ __('inventory.transfers.show.actions.close') }}</x-button>
            @endif
        </x-slot:actions>

        @if ($canCancel)
            <x-slot:menuDanger>
                <flux:menu.item variant="danger" icon="trash" wire:click="openCancel" data-test="cancel-transfer">{{ __('inventory.transfers.show.actions.cancel') }}</flux:menu.item>
            </x-slot:menuDanger>
        @endif
    </x-ui.detail-header>

    @if ($record->notes !== null && $record->notes !== '')
        <div data-test="transfer-notes">
            <h2 class="type-label mb-1">{{ __('inventory.transfers.show.notes') }}</h2>
            <p class="whitespace-pre-line text-sm" dir="auto">{{ $record->notes }}</p>
        </div>
    @endif

    @include('inventory::pages.transfers._show-items', ['record' => $record, 'items' => $items, 'canEdit' => $canEdit, 'canReceive' => $canReceive])

    @include('inventory::pages.transfers._show-modals', ['record' => $record, 'items' => $items])
</section>
