{{--
    The "request disposal" dialog, opened on the server by `?request=<asset id>`
    (the asset page links here). Included by ⚡index.blade.php; reads $form,
    $showRequestModal and the computeds `requestTarget` and `currencyOptions`.
    A sale also asks for the price, the currency and the buyer (an employee or
    a free-text name); one optional document can go with the request.
--}}
@use('Modules\Inventory\Enums\DisposalType')

<x-ui.modal wire:model="showRequestModal" size="md" :title="__('inventory.disposals.request.title', ['asset' => $this->requestTarget?->asset_tag])" :description="__('inventory.disposals.request.description')" submit="submitRequest" close="closeRequest" required-note data-test="request-modal">
    @if ($showRequestModal && $this->requestTarget !== null)
        @php
            $sale = ($form['type'] ?? '') === DisposalType::Sold->value;
            $types = array_map(fn (DisposalType $type): array => ['value' => $type->value, 'label' => $type->label(), 'test' => 'type-'.$type->value], DisposalType::cases());
            $buyerKinds = [
                ['value' => 'employee', 'label' => __('inventory.disposals.request.buyer_employee'), 'test' => 'buyer-employee'],
                ['value' => 'name', 'label' => __('inventory.disposals.request.buyer_name'), 'test' => 'buyer-name'],
            ];
        @endphp

        <div class="flex flex-col gap-4">
            @error('request')
                <x-ui.alert tone="danger" data-test="request-refusal">{{ $message }}</x-ui.alert>
            @enderror

            <x-ui.form-segmented wire:model.live="form.type" :label="__('inventory.disposals.request.type')" :options="$types" required />

            <x-ui.form-textarea wire:model="form.reason" :label="__('inventory.disposals.request.reason')" :help="__('inventory.disposals.request.reason_help')" rows="3" maxlength="2000" required data-test="request-reason" />

            @if ($sale)
                <div class="grid gap-x-4 gap-y-3 @2xl/modal:grid-cols-2" data-test="sale-fields">
                    <x-ui.form-input wire:model="form.price" :label="__('inventory.disposals.request.price')" inputmode="decimal" dir="ltr" maxlength="13" required data-test="request-price" />

                    <x-ui.form-select wire:model="form.currency" :label="__('inventory.disposals.request.currency')" required>
                        @foreach ($this->currencyOptions as $currency)
                            <option value="{{ $currency }}">{{ $currency }}</option>
                        @endforeach
                    </x-ui.form-select>

                    <x-ui.form-segmented wire:model.live="form.buyer_kind" :label="__('inventory.disposals.request.buyer_kind')" :options="$buyerKinds" class="@2xl/modal:col-span-2" required />

                    @if (($form['buyer_kind'] ?? '') === 'employee')
                        <x-ui.form-select wire:model="form.buyer_employee_id" :label="__('inventory.disposals.request.buyer_employee_field')" :placeholder="__('common.select')" employees required class="@2xl/modal:col-span-2" />
                    @else
                        <x-ui.form-input wire:model="form.buyer_name" :label="__('inventory.disposals.request.buyer_name_field')" maxlength="255" required class="@2xl/modal:col-span-2" data-test="request-buyer-name" />
                    @endif
                </div>
            @endif

            <x-ui.form-file wire:model="documents.0" :label="__('inventory.disposals.request.document')" :help="__('inventory.disposals.request.document_help')" :types="__('inventory.disposals.files.types')" :max-size="__('inventory.disposals.files.max_size')" />
        </div>

        <x-slot:actions>
            <x-button type="submit" variant="primary" data-test="submit-request">{{ __('inventory.disposals.request.submit') }}</x-button>
        </x-slot:actions>
    @endif
</x-ui.modal>
