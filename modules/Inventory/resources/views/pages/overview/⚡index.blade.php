<?php

use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/*
 * The inventory overview. Empty shell until the overview itself is built
 * (I18); the route is gated by inventory.view-own.
 */
new #[Layout('layouts::desk'), Title('inventory.title')] class extends Component {};
?>

<x-desk.register heading-id="inventory-heading" :title="__('inventory.title')">
    <x-center-empty-state icon="inbox" :title="__('inventory.empty.heading')" :description="__('inventory.empty.body')" />
</x-desk.register>
