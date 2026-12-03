<?php

use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/*
 * The media requests list. Still an empty shell with a link to the new-request
 * form (the real list is M09); the route is gated by media-requests.view-own.
 */
new #[Layout('layouts::desk'), Title('media_requests.title')] class extends Component {};
?>

<x-desk.register heading-id="media-requests-heading" :title="__('media_requests.title')">
    @can('create', \Modules\MediaRequests\Models\MediaRequest::class)
        <x-slot:actions>
            <x-ui.button tone="primary" icon="plus" :href="route('media-requests.create')" wire:navigate data-test="new-media-request">{{ __('media_requests.actions.new') }}</x-ui.button>
        </x-slot:actions>
    @endcan

    <x-ui.empty-state icon="inbox" :heading="__('media_requests.empty.heading')" :body="__('media_requests.empty.body')" />
</x-desk.register>
