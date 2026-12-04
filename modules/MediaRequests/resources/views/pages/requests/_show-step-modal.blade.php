{{-- The small form of a step that asks for something. The body is only drawn while its dialog is open. --}}
@php
    $notes = [
        'approveProgram' => ['label' => 'note_optional', 'required' => false],
        'returnToDesigner' => ['label' => 'note_designer', 'required' => true],
        'requestChanges' => ['label' => 'note_changes', 'required' => true],
        'askInfo' => ['label' => 'note_info', 'required' => true],
        'reply' => ['label' => 'note_reply', 'required' => true],
        'reject' => ['label' => 'note_reject', 'required' => true],
        'hold' => ['label' => 'note_hold', 'required' => true],
        'cancel' => ['label' => 'note_optional', 'required' => false],
    ];
    $sharing = in_array($step, ['shareDraft', 'sendResult'], true);
    $coverageTeam = app(\Modules\MediaRequests\Support\MediaTeam::class);
    $onSite = in_array($step, ['approveMedia', 'assign'], true) && $coverageTeam->onSite($r);
    $cityNames = $onSite ? \Modules\Core\Models\City::names() : [];
    $openLoad = in_array($step, ['approveMedia', 'assign'], true) ? $coverageTeam->openLoad() : [];
@endphp

<div class="flex flex-col gap-3" data-step-modal="{{ $step }}">
    @if (isset($notes[$step]))
        <x-ui.form-textarea wire:model="note" :label="__('media_requests.fields.'.$notes[$step]['label'])" :required="$notes[$step]['required']" rows="4" maxlength="2000" />
    @endif

    @if ($step === 'approveMedia')
        <x-ui.form-segmented wire:model="priority" :label="__('media_requests.fields.priority')" :options="collect((array) config('media-requests.priorities'))->map(fn (string $priority): array => ['value' => $priority, 'label' => __('media_requests.priorities.'.$priority)])->all()" />
        <x-ui.form-input wire:model="plannedFor" type="date" :label="__('media_requests.fields.planned_for')" :min="today()->toDateString()" />
    @endif

    @if (in_array($step, ['approveMedia', 'assign'], true))
        <x-ui.form-select wire:model="assigneeId" :label="__('media_requests.fields.assignee')" :placeholder="__('common.select')" :required="$step === 'assign'">
            @if ($step === 'approveMedia')
                <option value="">{{ __('media_requests.steps.approveMedia.let_team_claim') }}</option>
            @endif
            @foreach ($this->assignees as $member)
                <option value="{{ $member->employee_id }}">{{ $member->name }}@if ($onSite) · {{ $cityNames[$coverageTeam->employeeOf($member)?->getAttribute('city_id')] ?? '—' }}@unless ($coverageTeam->coversArea($member, $r)) · {{ __('media_requests.coverage.other') }}@endunless @endif · {{ trans_choice('media_requests.coverage.load', $openLoad[$member->employee_id] ?? 0, ['n' => $openLoad[$member->employee_id] ?? 0]) }}</option>
            @endforeach
        </x-ui.form-select>
    @endif

    @if ($sharing)
        <x-ui.form-input wire:model="link" type="url" dir="ltr" :label="__('media_requests.fields.link')" :help="__('media_requests.steps.share_link_hint')" maxlength="500" />

        <x-ui.form-field :label="__('media_requests.fields.files')" for="step-files" :help="__('media_requests.steps.share_files_hint', ['types' => strtoupper(implode(', ', \Modules\MediaRequests\Support\MediaRequestFiles::extensionsFor($step === 'shareDraft' ? 'draft' : 'result')))])" :error="$errors->first('files') ?: $errors->first('files.*')">
            <flux:input id="step-files" type="file" wire:model="files" multiple />
        </x-ui.form-field>

        <x-ui.form-textarea wire:model="note" :label="__('media_requests.fields.note_optional')" rows="3" maxlength="2000" />

        @if ($step === 'sendResult' && $this->checklist !== [])
            <flux:checkbox.group wire:model="checks" :label="__('media_requests.checklist.title')" class="flex flex-col gap-2" data-test="send-checklist">
                @foreach ($this->checklist as $key => $label)
                    <flux:checkbox :value="$key" :label="$label" />
                @endforeach
            </flux:checkbox.group>
            @error('checks')
                <p class="text-xs text-status-critical" role="alert">{{ $message }}</p>
            @enderror
        @endif
    @endif

    @if ($step === 'deliver' && ! $r->isPack())
        <x-ui.form-input wire:model="archiveLink" type="url" dir="ltr" :label="__('media_requests.fields.archive_link')" :help="__('media_requests.steps.deliver.link_hint')" maxlength="500" required />
        <x-ui.form-input wire:model="archiveName" dir="ltr" :label="__('media_requests.fields.archive_name')" maxlength="190" />
    @endif

    @if ($step === 'approveText')
        <x-ui.form-textarea wire:model="postText" :label="__('media_requests.fields.post_text')" :help="__('media_requests.steps.approveText.text_hint')" rows="6" maxlength="5000" />
        @include('media-requests::pages.requests._proofread', ['field' => 'postText'])
    @endif

    @if ($step === 'publish')
        <x-ui.form-input wire:model="link" type="url" dir="ltr" :label="__('media_requests.fields.post_link')" maxlength="500" required />
    @endif
</div>
