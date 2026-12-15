@php $canUpdate = auth()->user()->can('update', $risk); @endphp
<article class="flex flex-col gap-2 rounded-lg border border-secondary-soft p-3.5 dark:border-line" wire:key="risk-{{ $risk->id }}">
    <div class="flex flex-wrap items-start justify-between gap-x-3 gap-y-1">
        <div class="inline-flex shrink-0 items-center gap-1 rounded-full border border-secondary-light p-0.5 dark:border-field-line" role="radiogroup" aria-label="{{ __('common.state') }}" data-test="happened-toggle-{{ $risk->id }}">
            <x-button size="sm" :variant="$risk->happened ? 'ghost' : 'outline'" role="radio" aria-checked="{{ $risk->happened ? 'false' : 'true' }}" wire:click="setHappened({{ $risk->id }}, false)" :disabled="! $canUpdate" class="rounded-full">{{ __('risks.potential_risk') }}</x-button>
            <x-button size="sm" :variant="$risk->happened ? 'primary' : 'ghost'" role="radio" aria-checked="{{ $risk->happened ? 'true' : 'false' }}" wire:click="setHappened({{ $risk->id }}, true)" :disabled="! $canUpdate" class="rounded-full">{{ __('common.materialised') }}</x-button>
        </div>
        <div class="ms-auto flex shrink-0 items-center gap-1.5">
            @if ($canUpdate)<x-button variant="ghost" size="icon" icon="pencil-square" wire:click="openEditModal({{ $risk->id }})" :aria-label="__('common.edit_name', ['name' => $risk->name])"  />@endif
            @can('delete', $risk)<x-button variant="ghost" size="icon" icon="trash" wire:click="confirmDelete({{ $risk->id }})" :aria-label="__('common.delete_name', ['name' => $risk->name])"  />@endcan
        </div>
    </div>

    <div class="min-w-0">
        <p class="type-heading truncate text-secondary-dark dark:text-ink">{{ $risk->name }}</p>
        {{-- Y-13 (D-93): the risk belongs to a place — one row of a proposal. The link opens the row's own page (Y-16). --}}
        @if (isset($places[$risk->proposal_location_id]))
            <a href="{{ \Modules\Tracking\Models\ProposalLocation::urlFor((int) $risk->location->proposal_id, (int) $risk->proposal_location_id) }}" wire:navigate class="text-xs text-secondary-medium hover:underline dark:text-ink-muted" dir="auto" data-test="risk-place-{{ $risk->id }}">
                {{ $places[$risk->proposal_location_id] }}
            </a>
        @else
            <span class="text-xs text-secondary-medium dark:text-ink-muted" dir="auto" data-test="risk-place-{{ $risk->id }}">
                {{ $risk->project?->name ?? __('common.unknown_city') }}
            </span>
        @endif
    </div>

    <div class="flex flex-col gap-1.5">
        <p class="text-xs text-secondary-medium dark:text-ink-muted">
            <span class="font-semibold text-secondary-dark dark:text-ink">{{ __('common.impact') }}:</span>
            {{ $risk->impact ?? '—' }}
        </p>

        {{-- A risk only needs a mitigation once it has actually happened. --}}
        @if ($risk->happened)
            @if ($risk->solution !== null && $risk->solution !== '')
                <p class="text-xs text-secondary-medium dark:text-ink-muted">
                    <span class="font-semibold text-secondary-dark dark:text-ink">{{ __('common.mitigation') }}:</span>
                    {{ $risk->solution }}
                </p>
            @else
                <x-button variant="quiet" size="sm" icon="exclamation-circle" wire:click="openEditModal({{ $risk->id }})" :disabled="! $canUpdate" class="w-fit">{{ __('risks.no_mitigation_recorded') }}</x-button>
            @endif
        @endif
    </div>
</article>
