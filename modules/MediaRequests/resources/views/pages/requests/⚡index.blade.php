<?php

use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/*
 * The media requests list. Empty shell until the requests exist (M03 onwards);
 * the route is gated by media-requests.view-own.
 */
new #[Layout('layouts::desk'), Title('media_requests.title')] class extends Component {};
?>

<x-desk.register heading-id="media-requests-heading" :title="__('media_requests.title')">
    <x-ui.empty-state icon="inbox" :heading="__('media_requests.empty.heading')" :body="__('media_requests.empty.body')" />
</x-desk.register>
