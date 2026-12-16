{{--
    The asset form's purchase group: dates, invoice, price and currency, notes.
    Everyone who opens this form manages the asset's city, so the price shows.
    Included by ⚡form.blade.php with $grid.
--}}
<x-ui.form-section :title="__('inventory.assets.form.sections.purchase')" :hint="__('inventory.assets.form.sections.purchase_hint')" :fields="['form.entered_at', 'form.purchased_at', 'form.invoice_number', 'form.purchase_price', 'form.currency', 'form.notes']">
    <div class="{{ $grid }}">
        <x-ui.form-input wire:model="form.entered_at" :label="__('inventory.assets.form.fields.entered_at')" type="date" />
        <x-ui.form-input wire:model="form.purchased_at" :label="__('inventory.assets.form.fields.purchased_at')" type="date" max="{{ now()->toDateString() }}" />
        <x-ui.form-input wire:model="form.invoice_number" :label="__('inventory.assets.form.fields.invoice_number')" maxlength="255" dir="ltr" />
        <x-ui.form-input wire:model="form.purchase_price" :label="__('inventory.assets.form.fields.purchase_price')" type="number" min="0" step="any" dir="ltr" />
        <x-ui.form-select wire:model="form.currency" :label="__('inventory.assets.form.fields.currency')" :placeholder="__('common.select')">
            <option value="">—</option>
            @foreach ($this->currencies as $currency)
                <option value="{{ $currency }}">{{ $currency }}</option>
            @endforeach
        </x-ui.form-select>
    </div>
    <div class="mt-3">
        <x-ui.form-textarea wire:model="form.notes" :label="__('inventory.assets.form.fields.notes')" maxlength="5000" dir="auto" />
    </div>
</x-ui.form-section>
