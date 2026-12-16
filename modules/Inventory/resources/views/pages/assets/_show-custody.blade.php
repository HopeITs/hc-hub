{{--
    The asset show page's Custody tab: who holds the asset now, and (until I07
    fills it) an empty history. I07 replaces the body below with the custody
    history. Included by ⚡show.blade.php with $record and $holder.
--}}
<div class="flex flex-col gap-4" data-test="asset-custody">
    <x-card :title="__('inventory.assets.show.custody.holder')">
        <dl class="grid gap-3 @2xl/show:grid-cols-2">
            <div class="flex flex-col gap-0.5">
                <dt class="type-label">{{ __('inventory.assets.show.custody.holder_type') }}</dt>
                <dd>{{ $record->holder_type->label() }}</dd>
            </div>
            <div class="flex flex-col gap-0.5">
                <dt class="type-label">{{ __('inventory.assets.columns.holder') }}</dt>
                <dd dir="auto">{{ $holder !== '' ? $holder : '—' }}</dd>
            </div>
        </dl>
    </x-card>

    <x-center-empty-state icon="clock" :title="__('inventory.assets.show.custody.empty_title')" :description="__('inventory.assets.show.custody.empty_body')" />
</div>
