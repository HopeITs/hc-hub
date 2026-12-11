@props(['tone' => 'neutral', 'icon' => null])

{{-- Old name kept for its callers (plan task 2.4). A badge with an icon is a
     status, so it renders as x-status; without one it is a word that is not
     a status (a count, a group, a tag) and renders as x-tag. The tone is a
     StatusTone or its value (good / warn / critical / active / neutral). --}}
@if ($icon !== null)
    <x-status :tone="$tone" :icon="$icon" :attributes="$attributes">{{ $slot }}</x-status>
@else
    <x-tag :tone="$tone" :attributes="$attributes">{{ $slot }}</x-tag>
@endif
