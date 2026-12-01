{{--
    The lifecycle dialogs of proposals/show that change no status: hold, off hold, negotiation
    note, grant dates and extension. Each body renders only while its dialog is open.
--}}
@use('App\Enums\FileType')
{{-- W-06 (D-58): a hold keeps the status, so both dialogs state that in one
     sentence and neither offers a status picker. --}}
<x-ui.confirm-modal
    icon="pause-circle"
    wire:model="showHoldModal"
    tone="neutral"
    close="closeHoldModal"
    :title="__('proposals.put_on_hold')"
    :message="__('proposals.put_on_hold_consequence')"
    confirm="putOnHold"
    :confirm-label="__('proposals.put_on_hold')"
    confirm-test="confirm-put-on-hold"
    data-test="hold-modal"
>
    @if ($showHoldModal)
        @if ($holdStale || $errors->has('holdGate'))
            <x-ui.alert tone="danger" class="mb-4" data-test="hold-gate-alert">
                <ul class="list-disc ps-5">
                    @foreach ($errors->get('holdGate') as $holdGateMessage)
                        <li>{{ $holdGateMessage }}</li>
                    @endforeach
                </ul>
            </x-ui.alert>
        @endif

        <div class="grid gap-4">
            <x-ui.form-textarea wire:model="holdReason" :label="__('proposals.why_put_on_hold')" rows="3" required autofocus data-test="hold-reason" />
            <x-ui.form-input
                wire:model="holdRemindOn"
                :label="__('proposals.remind_me_on')"
                type="date"
                :min="now()->addDay()->toDateString()"
                :help="__('proposals.remind_me_on_help')"
                required
                data-test="hold-remind-on"
            />
        </div>
    @endif
</x-ui.confirm-modal>

<x-ui.confirm-modal
    icon="play-circle"
    wire:model="showOffHoldModal"
    tone="neutral"
    close="closeOffHoldModal"
    :title="__('proposals.take_off_hold')"
    :message="__('proposals.take_off_hold_consequence')"
    confirm="takeOffHold"
    :confirm-label="__('proposals.take_off_hold')"
    confirm-test="confirm-take-off-hold"
    data-test="off-hold-modal"
>
    @if ($showOffHoldModal)
        @if ($holdStale || $errors->has('holdGate'))
            <x-ui.alert tone="danger" class="mb-4" data-test="off-hold-gate-alert">
                <ul class="list-disc ps-5">
                    @foreach ($errors->get('holdGate') as $offHoldGateMessage)
                        <li>{{ $offHoldGateMessage }}</li>
                    @endforeach
                </ul>
            </x-ui.alert>
        @endif

        <x-ui.form-textarea wire:model="offHoldNote" :label="__('proposals.off_hold_note')" rows="3" data-test="off-hold-note" />
    @endif
</x-ui.confirm-modal>

<x-ui.modal
    wire:model="showNegotiationModal"
    size="md"
    :title="__('proposals.add_negotiation_note')"
    :description="__('proposals.negotiation_note_help')"
    submit="saveNegotiationNote"
    close="closeNegotiationModal"
    required-note
    data-test="negotiation-modal"
>
    @if ($showNegotiationModal)
        <div class="grid gap-y-4">
            <x-ui.form-textarea wire:model="negotiationText" :label="__('proposals.what_the_donor_asked_for')" required autofocus />
            <x-ui.form-file
                wire:model="negotiationFile"
                :label="__('proposals.attachment_optional')"
                :accept="collect(FileType::values())->map(fn ($extension) => '.'.$extension)->implode(',')"
            />
        </div>
    @endif

    <x-slot:actions>
        <x-ui.button type="submit" tone="primary" wire:loading.attr="disabled" wire:target="negotiationFile,saveNegotiationNote" data-test="save-negotiation-note-button">
            {{ __('proposals.add_negotiation_note') }}
        </x-ui.button>
    </x-slot:actions>
</x-ui.modal>

<x-ui.modal
    wire:model="showGrantDatesModal"
    size="md"
    :title="__('proposals.set_grant_dates')"
    :description="__('proposals.grant_dates_help')"
    submit="saveGrantDates"
    close="closeGrantDatesModal"
    required-note
    data-test="grant-dates-modal"
>
    @if ($showGrantDatesModal)
        <div class="grid gap-y-4 @md/modal:grid-cols-2 @md/modal:gap-x-4">
            <x-ui.form-input wire:model="grantDateBegin" :label="__('proposals.grant_dates_begin')" type="date" required :disabled="$this->proposal->actual_date_begin !== null" data-test="grant-date-begin" />
            <x-ui.form-input wire:model="grantDateEnd" :label="__('proposals.grant_dates_end')" type="date" required data-test="grant-date-end" />
        </div>
    @endif

    <x-slot:actions>
        <x-ui.button type="submit" tone="primary" wire:loading.attr="disabled" wire:target="saveGrantDates" data-test="save-grant-dates">{{ __('proposals.set_grant_dates') }}</x-ui.button>
    </x-slot:actions>
</x-ui.modal>

<x-ui.modal
    wire:model="showExtensionModal"
    size="md"
    :title="__('proposals.extend_proposal')"
    :description="__('proposals.extend_help')"
    submit="saveExtension"
    close="closeExtensionModal"
    required-note
    data-test="extension-modal"
>
    @if ($showExtensionModal)
        <div class="grid gap-y-4">
            <x-ui.form-input wire:model="extensionDateEnd" :label="__('proposals.extend_new_end')" type="date" :min="$this->proposal->effectiveDateEnd()?->addDay()->toDateString()" required autofocus data-test="extension-date-end" />
            <x-ui.form-textarea wire:model="extensionReason" :label="__('proposals.extend_reason')" rows="3" required data-test="extension-reason" />
            <x-ui.form-file
                wire:model="extensionFile"
                :label="__('proposals.extend_amendment')"
                :accept="collect(FileType::values())->map(fn ($extension) => '.'.$extension)->implode(',')"
            />
            <p class="text-sm text-secondary-dark dark:text-ink" data-test="extension-consequence">{{ __('proposals.extend_confirm') }}</p>
        </div>
    @endif

    <x-slot:actions>
        <x-ui.button type="submit" tone="primary" wire:loading.attr="disabled" wire:target="extensionFile,saveExtension" data-test="save-extension-button">
            {{ __('proposals.extend_proposal') }}
        </x-ui.button>
    </x-slot:actions>
</x-ui.modal>
