{{--
    The two dialogs of an open audit: "found but not on the list" and the close
    confirmation. Included by ⚡show.blade.php with $progress. Each body renders
    only while its flag is on.
--}}
@php
    $muted = 'text-secondary-medium dark:text-ink-muted';
    $unrecorded = $progress['total'] - $progress['recorded'];
@endphp

<x-ui.modal wire:model="showAddModal" size="md" :title="__('inventory.audits.add.title')" :description="__('inventory.audits.add.description')" submit="addAsset" close="closeAdd" data-test="add-modal">
    @if ($showAddModal)
        @php
            $results = $this->addResults;
            $chosen = $this->chosenAsset;
        @endphp

        <div class="flex flex-col gap-4">
            @error('add')
                <x-ui.alert tone="danger" data-test="add-refusal">{{ $message }}</x-ui.alert>
            @enderror

            <x-ui.form-input variant="search" wire:model.live.debounce.300ms="addSearch" :label="__('inventory.audits.add.search')" :help="__('inventory.audits.add.search_hint')" maxlength="100" autocomplete="off" data-test="add-search" />

            @if ($chosen !== null)
                <p class="text-sm" data-test="add-chosen"><span class="font-medium">{{ __('inventory.audits.add.chosen') }}:</span> <span dir="ltr">{{ $chosen->asset_tag }}</span> · <span dir="auto">{{ $chosen->category->name }}</span></p>
            @endif

            @if (mb_strlen(trim($addSearch)) >= 2)
                @if ($results->isEmpty())
                    <p class="text-sm {{ $muted }}" data-test="add-no-match">{{ __('inventory.audits.add.none') }}</p>
                @else
                    <ul class="flex flex-col gap-2" aria-label="{{ __('inventory.audits.add.results') }}">
                        @foreach ($results as $asset)
                            <li wire:key="add-result-{{ $asset->id }}">
                                <x-button variant="quiet" full wire:click="chooseAsset({{ $asset->id }})" data-test="add-result-{{ $asset->id }}">
                                    <span class="flex w-full flex-col items-start text-start">
                                        <span class="font-semibold" dir="ltr">{{ $asset->asset_tag }}</span>
                                        <span class="text-xs" dir="auto">{{ $asset->category->name }} · {{ $asset->city->name }}@if ($asset->center !== null) · {{ $asset->center->name }}@endif</span>
                                    </span>
                                </x-button>
                            </li>
                        @endforeach
                    </ul>
                @endif
            @endif

            <x-ui.form-textarea wire:model="addNote" :label="__('inventory.audits.add.note')" :help="__('inventory.audits.add.note_help')" maxlength="500" data-test="add-note" />
        </div>
    @endif

    <x-slot:actions>
        <x-button type="submit" variant="primary" data-test="add-submit">{{ __('inventory.audits.add.submit') }}</x-button>
    </x-slot:actions>
</x-ui.modal>

<x-ui.modal wire:model="showCloseModal" size="md" :title="__('inventory.audits.close.title')" :description="__('inventory.audits.close.description')" submit="closeAudit" close="dismissClose" data-test="close-modal">
    @if ($showCloseModal)
        <div class="flex flex-col gap-4">
            @error('close')
                <x-ui.alert tone="danger" data-test="close-refusal">{{ $message }}</x-ui.alert>
            @enderror

            @if ($unrecorded > 0)
                <x-ui.alert tone="warning" data-test="close-unrecorded">{{ trans_choice('inventory.audits.close.unrecorded', $unrecorded, ['count' => $unrecorded]) }}</x-ui.alert>

                <div class="flex flex-col gap-1" data-test="confirm-rest-missing">
                    <flux:checkbox wire:model="markRestMissing" :label="__('inventory.audits.close.mark_rest_missing')" />
                    @error('markRestMissing')
                        <p class="text-sm text-status-critical" role="alert">{{ $message }}</p>
                    @enderror
                </div>
            @else
                <p class="text-sm {{ $muted }}">{{ __('inventory.audits.close.all_recorded') }}</p>
            @endif

            <p class="text-sm {{ $muted }}">{{ __('inventory.audits.close.effects') }}</p>
        </div>
    @endif

    <x-slot:actions>
        <x-button type="submit" variant="primary" data-test="close-submit">{{ __('inventory.audits.close.button') }}</x-button>
    </x-slot:actions>
</x-ui.modal>
