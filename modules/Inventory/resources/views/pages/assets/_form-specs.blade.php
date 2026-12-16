{{--
    The asset form's specs group: five optional text inputs, shown only for a
    category that has specs. Included by ⚡form.blade.php with $grid.
--}}
<x-ui.form-section :title="__('inventory.assets.form.sections.specs')" :hint="__('inventory.assets.form.sections.specs_hint')" :fields="['form.specs.cpu', 'form.specs.gpu', 'form.specs.ram', 'form.specs.hdd', 'form.specs.ssd']" :optional="true">
    <div class="{{ $grid }}">
        @foreach (['cpu', 'gpu', 'ram', 'hdd', 'ssd'] as $spec)
            <x-ui.form-input wire:model="form.specs.{{ $spec }}" :label="__('inventory.assets.form.fields.'.$spec)" maxlength="255" dir="ltr" />
        @endforeach
    </div>
</x-ui.form-section>
