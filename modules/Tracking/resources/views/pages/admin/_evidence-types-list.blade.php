{{--
    The evidence type list of admin/evidence-types, in the order report
    templates offer it. Included by ⚡evidence-types.blade.php.

    Each row reads as one line: the position (an LTR number), the name in the
    reader's language with the other language under it, and an "Inactive"
    badge when it is off (a word, never a colour alone). Up/down are
    vertical, so they need no flipping in RTL; each button names its type,
    and the page's live region announces the new position.
--}}
@php
    $readsArabic = app()->getLocale() === 'ar';
    $total = $evidenceTypes->count();
@endphp

{{--
    After a move, focus returns to the moved type's arrow in the same
    direction, or to the other arrow when that one is now disabled (the row
    reached an end), so a keyboard user can keep pressing Enter. Flux re-enables
    the clicked button only after the request, hence the deferred focus.
--}}
<x-ui.panel
    as="ol"
    :clip="false"
    class="divide-y divide-secondary-soft dark:divide-line"
    aria-label="{{ __('evidence_types.list_label') }}"
    data-evidence-types-list
    x-data="{
        refocus(evidenceTypeId, direction) {
            const row = this.$el.querySelector(`[data-evidence-type='${evidenceTypeId}']`);
            if (! row) {
                return;
            }
            const wanted = row.querySelector(`[data-test='move-evidence-type-${direction}']`);
            const other = row.querySelector(`[data-test='move-evidence-type-${direction === 'up' ? 'down' : 'up'}']`);
            (wanted && ! wanted.disabled ? wanted : other)?.focus();
        },
    }"
    x-on:evidence-type-moved.window="$nextTick(() => setTimeout(() => refocus($event.detail.evidenceTypeId, $event.detail.direction), 50))"
>
    @foreach ($evidenceTypes as $evidenceType)
        @php
            $displayName = $evidenceType->localizedName();
            $secondaryName = match (true) {
                blank($evidenceType->name_en) => null,
                $readsArabic => $evidenceType->name_en,
                default => $evidenceType->name_ar,
            };
        @endphp
        <li wire:key="evidence-type-{{ $evidenceType->id }}" data-evidence-type="{{ $evidenceType->id }}" @class(['flex flex-wrap items-center gap-x-4 gap-y-2 px-4 py-3', 'opacity-70' => ! $evidenceType->is_active])>
            <span class="w-8 shrink-0 text-center font-mono text-xs font-semibold tabular-nums text-secondary-medium dark:text-ink-muted" dir="ltr" aria-label="{{ __('evidence_types.position', ['position' => $loop->iteration]) }}">{{ $loop->iteration }}</span>

            <div class="min-w-40 flex-1 basis-48">
                <p class="type-heading" dir="auto">{{ $displayName }}</p>
                @if ($secondaryName !== null)
                    <p class="mt-0.5 text-sm text-secondary-medium dark:text-ink-muted" dir="auto">{{ $secondaryName }}</p>
                @endif
                @if (! $evidenceType->is_active)
                    <x-ui.chip tone="neutral" icon="pause-circle" class="mt-1" data-test="evidence-type-inactive-badge">{{ __('evidence_types.inactive') }}</x-ui.chip>
                @endif
            </div>

            {{-- Two icons at most in a row (plan 2.15): the arrows stay visible; edit, (de)activate and delete sit in the row's More menu, delete last. --}}
            <div class="ms-auto flex shrink-0 flex-wrap items-center gap-1">
                <x-ui.button
                    tone="ghost" size="icon" icon="arrow-up"
                    wire:click="moveEvidenceType({{ $evidenceType->id }}, 'up')"
                    wire:target="moveEvidenceType({{ $evidenceType->id }}, 'up')"
                    :disabled="$loop->first"
                    :aria-label="__('evidence_types.move_up_name', ['name' => $displayName])"
                    data-test="move-evidence-type-up"
                />
                <x-ui.button
                    tone="ghost" size="icon" icon="arrow-down"
                    wire:click="moveEvidenceType({{ $evidenceType->id }}, 'down')"
                    wire:target="moveEvidenceType({{ $evidenceType->id }}, 'down')"
                    :disabled="$loop->iteration === $total"
                    :aria-label="__('evidence_types.move_down_name', ['name' => $displayName])"
                    data-test="move-evidence-type-down"
                />
                <x-ui.action-menu icon-only :label="__('common.more_actions_name', ['name' => $displayName])" data-test="evidence-type-menu-{{ $evidenceType->id }}">
                    <flux:menu.item icon="pencil-square" wire:click="openEditModal({{ $evidenceType->id }})" data-test="edit-evidence-type-{{ $evidenceType->id }}">{{ __('common.edit_name', ['name' => $displayName]) }}</flux:menu.item>
                    @if ($evidenceType->is_active)
                        <flux:menu.item icon="pause-circle" wire:click="confirmDeactivate({{ $evidenceType->id }})" data-test="deactivate-evidence-type-{{ $evidenceType->id }}">{{ __('evidence_types.deactivate_name', ['name' => $displayName]) }}</flux:menu.item>
                    @else
                        <flux:menu.item icon="play-circle" wire:click="reactivateEvidenceType({{ $evidenceType->id }})" data-test="reactivate-evidence-type-{{ $evidenceType->id }}">{{ __('evidence_types.reactivate_name', ['name' => $displayName]) }}</flux:menu.item>
                    @endif
                    <x-slot:danger>
                        <flux:menu.item variant="danger" icon="trash" wire:click="confirmDelete({{ $evidenceType->id }})" data-test="delete-evidence-type-{{ $evidenceType->id }}">{{ __('common.delete_name', ['name' => $displayName]) }}</flux:menu.item>
                    </x-slot:danger>
                </x-ui.action-menu>
            </div>
        </li>
    @endforeach
</x-ui.panel>
