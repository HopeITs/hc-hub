{{--
    A result's level (Impact / Outcome / Output) beside its statement. With
    UI_SWITCH_TRACKING on (phase 6) it is hc-hr's neutral tag in plain words:
    red is kept for what needs action. Off, the old filled, upper-case badge.
    Expects $level (impact|outcome|output) and $label.
--}}
@if (config('ui-switch.tracking'))
    <x-tag variant="soft" class="flex-none" data-level="{{ $level }}">{{ $label }}</x-tag>
@else
    <span class="pp-lvl pp-lvl-{{ $level }}">{{ $label }}</span>
@endif
