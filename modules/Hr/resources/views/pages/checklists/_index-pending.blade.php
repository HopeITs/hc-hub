{{--
    A pending list: items waiting for the signed-in employee to hand over
    ($confirm = markDelivered) or to take back ($confirm = markReceived). Each
    row takes an optional note and one confirm button. Included by
    ⚡index.blade.php with $rows, $confirm, $confirmLabel, $personLabel,
    $emptyHeading and $emptyBody; the deliver list also gets $offered (the
    checklist ids a device can be picked for) and $chosen (checklist id =>
    the picked device), when an equipment register exists (I09).
--}}
@php
    $offered = $offered ?? [];
    $chosen = $chosen ?? [];
    $withDevices = $confirm === 'markDelivered' && $offered !== [];
@endphp

@error('delivery')
    <x-ui.alert tone="danger" class="mb-3" data-test="delivery-refusal">{{ $message }}</x-ui.alert>
@enderror

@if ($rows->isEmpty())
    <x-center-empty-state icon="check-circle" :title="$emptyHeading" :description="$emptyBody" />
@else
    <x-ui.data-table :caption="$confirmLabel">
        <x-slot:head>
            <th>{{ $personLabel }}</th>
            <th>{{ __('hr_checklists.columns.item') }}</th>
            @if ($withDevices)
                <th>{{ __('hr_checklists.columns.device') }}</th>
            @endif
            <th class="w-36">{{ __('hr_checklists.columns.requested_on') }}</th>
            <th>{{ __('hr_checklists.columns.note') }}</th>
            <th class="w-44"><span class="sr-only">{{ __('common.actions') }}</span></th>
        </x-slot:head>

        @foreach ($rows as $row)
            @php
                $itemName = $row->item?->name ?? '—';
            @endphp
            <tr wire:key="pending-{{ $confirm }}-{{ $row->id }}">
                <x-ui.data-table.cell :label="$personLabel"><span class="font-semibold" dir="auto">{{ $row->employee?->name ?? '—' }}</span></x-ui.data-table.cell>
                <x-ui.data-table.cell :label="__('hr_checklists.columns.item')"><span dir="auto">{{ $itemName }}</span></x-ui.data-table.cell>
                @if ($withDevices)
                    <x-ui.data-table.cell :label="__('hr_checklists.columns.device')">
                        @if (! in_array($row->id, $offered, true))
                            <span class="text-secondary-medium dark:text-ink-muted" aria-hidden="true">—</span>
                        @elseif (isset($chosen[$row->id]))
                            <span class="flex items-start gap-2" data-test="chosen-device-{{ $row->id }}">
                                <span class="min-w-0 flex-1">
                                    <bdi class="block font-semibold">{{ $chosen[$row->id]['tag'] }}</bdi>
                                    <span class="block text-sm text-secondary-medium dark:text-ink-muted" dir="auto">{{ $chosen[$row->id]['label'] }}</span>
                                </span>
                                <x-button variant="ghost" size="icon" icon="x-mark" :label="__('hr_checklists.device.remove')" :aria-label="__('hr_checklists.device.remove_for', ['item' => $itemName])" wire:click="clearDevice({{ $row->id }})" target="clearDevice({{ $row->id }})" data-test="remove-device-{{ $row->id }}" />
                            </span>
                        @else
                            <x-button variant="outline" size="sm" icon="computer-desktop" :aria-label="__('hr_checklists.device.pick_for', ['item' => $itemName])" wire:click="openDevicePicker({{ $row->id }})" target="openDevicePicker({{ $row->id }})" data-test="pick-device-{{ $row->id }}">
                                {{ __('hr_checklists.device.pick') }}
                            </x-button>
                        @endif
                    </x-ui.data-table.cell>
                @endif
                <x-ui.data-table.cell :label="__('hr_checklists.columns.requested_on')">{{ $row->created_at?->translatedFormat(__('formats.date')) ?? '—' }}</x-ui.data-table.cell>
                <x-ui.data-table.cell :label="__('hr_checklists.columns.note')">
                    <input
                        type="text"
                        wire:model="notes.{{ $row->id }}"
                        wire:key="note-{{ $confirm }}-{{ $row->id }}"
                        maxlength="1000"
                        dir="auto"
                        placeholder="{{ __('hr_checklists.add_note') }}"
                        aria-label="{{ __('hr_checklists.note_for', ['item' => $itemName]) }}"
                        class="h-9 w-full min-w-40 rounded-lg border border-secondary-light bg-white px-3 text-sm text-secondary-dark outline-none focus:border-secondary-medium dark:border-field-line dark:bg-surface-2 dark:text-ink"
                    >
                </x-ui.data-table.cell>
                <td class="px-3.5 py-2.5">
                    <span class="flex items-center justify-end">
                        <x-button variant="quiet" size="sm" icon="check" wire:click="{{ $confirm }}({{ $row->id }})" target="{{ $confirm }}({{ $row->id }})" data-test="{{ $confirm }}-{{ $row->id }}">
                            {{ $confirmLabel }}
                        </x-button>
                    </span>
                </td>
            </tr>
        @endforeach
    </x-ui.data-table>
@endif
