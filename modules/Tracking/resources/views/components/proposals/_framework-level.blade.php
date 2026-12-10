{{--
    A result's level (Impact / Outcome / Output) beside its statement, as
    hc-hr's neutral tag in plain words: red is kept for what needs action.
    Expects $level (impact|outcome|output) and $label.
--}}
<x-tag variant="soft" class="flex-none" data-level="{{ $level }}">{{ $label }}</x-tag>
