{{--
    The transfer page's dialogs: confirm send, confirm cancel, confirm receipt
    (with an optional note) and close (with the required note, listing what
    will become missing). Included by ⚡show.blade.php with $record and $items.
    Each body renders only while its flag is on.
--}}
<x-ui.confirm-modal
    wire:model="showSendModal"
    close="closeSend"
    tone="neutral"
    icon="paper-airplane"
    :title="__('inventory.transfers.show.send.title')"
    :message="__('inventory.transfers.show.send.message')"
    confirm="sendTransfer"
    :confirm-label="__('inventory.transfers.show.send.confirm')"
    confirm-test="confirm-send"
    :record="$record->reference"
/>

<x-ui.confirm-modal
    wire:model="showCancelModal"
    close="closeCancel"
    :title="__('inventory.transfers.show.cancel.title')"
    :message="__('inventory.transfers.show.cancel.message')"
    confirm="cancelTransfer"
    :confirm-label="__('inventory.transfers.show.cancel.confirm')"
    confirm-test="confirm-cancel"
    :record="$record->reference"
/>

<x-ui.modal wire:model="showReceiveModal" size="sm" :title="__('inventory.transfers.show.receive.title')" :description="__('inventory.transfers.show.receive.description')" submit="receiveItem" close="closeReceive" data-test="receive-modal">
    @if ($showReceiveModal)
        @php
            $receiving = $items->firstWhere('asset_id', $receivingAssetId);
        @endphp

        <div class="flex flex-col gap-3">
            @if ($receiving !== null)
                <p class="font-semibold" dir="ltr" data-test="receiving-tag">{{ $receiving->asset->asset_tag }}</p>
            @endif

            <x-ui.form-textarea wire:model="receiveNote" :label="__('inventory.transfers.show.receive.note')" maxlength="1000" />
        </div>
    @endif

    <x-slot:actions>
        <x-button type="submit" variant="primary" data-test="confirm-receive">{{ __('inventory.transfers.show.receive.confirm') }}</x-button>
    </x-slot:actions>
</x-ui.modal>

<x-ui.modal wire:model="showCloseModal" size="md" :title="__('inventory.transfers.show.close.title')" :description="__('inventory.transfers.show.close.description')" submit="closeTransfer" close="closeClose" required-note data-test="close-modal">
    @if ($showCloseModal)
        @php
            $waiting = $items->whereNull('received_at');
        @endphp

        <div class="flex flex-col gap-4">
            <div data-test="close-missing">
                @if ($waiting->isEmpty())
                    <p class="text-sm">{{ __('inventory.transfers.show.close.none_missing') }}</p>
                @else
                    <h3 class="type-label mb-1">{{ __('inventory.transfers.show.close.missing') }}</h3>
                    <ul class="flex flex-wrap gap-1.5">
                        @foreach ($waiting as $item)
                            <li wire:key="missing-{{ $item->id }}"><x-tag tone="critical"><span dir="ltr">{{ $item->asset->asset_tag }}</span></x-tag></li>
                        @endforeach
                    </ul>
                @endif
            </div>

            <x-ui.form-textarea wire:model="closeNote" :label="__('inventory.transfers.show.close.note')" maxlength="2000" required />
        </div>
    @endif

    <x-slot:actions>
        <x-button type="submit" variant="primary" data-test="confirm-close">{{ __('inventory.transfers.show.close.confirm') }}</x-button>
    </x-slot:actions>
</x-ui.modal>
