{{--
    The asset show page's Activity tab: the asset's own log, for everyone who
    may view it (the model redacts the price). The timeline does not
    authorize by itself; the page already did.
--}}
<x-card :title="__('activity.title')" data-test="asset-activity">
    <livewire:activity.timeline :subjects="['inventory_asset' => [$record->id]]" :key="'asset-activity-'.$record->id" />
</x-card>
