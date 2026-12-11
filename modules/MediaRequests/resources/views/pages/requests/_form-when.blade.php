@use('Modules\Core\Models\City')
@use('Modules\Core\Models\Program')
@use('Modules\MediaRequests\Support\MediaNaming')
@use('Modules\MediaRequests\Support\MediaRequestWorkflow')

{{-- Step 3: program, city, the short name and the needed-by date (checked against the team's working time). --}}
@php
    $program = $programId !== '' ? Program::query()->find((int) $programId) : null;
    $city = $cityId !== '' ? City::query()->find((int) $cityId) : null;
    $prefix = $team->isMember(auth()->user()) && $service !== null
        ? app(MediaNaming::class)->prefix($program, $city, app(MediaNaming::class)->itemCode($service, (string) $type, $answers))
        : null;
@endphp

<x-ui.form-section :title="__('media_requests.form.when_title')" :fields="['programId', 'cityId', 'requestName', 'neededBy', 'rushReason', 'forEmployeeId']">
    <div class="grid gap-x-4 gap-y-3 @2xl/form:grid-cols-2">
        @if (! $editing && $team->isMember(auth()->user()))
            <div class="@2xl/form:col-span-2">
                <x-ui.form-select wire:model.live="forEmployeeId" :label="__('media_requests.fields.for_employee')" :placeholder="__('media_requests.form.for_me')" :help="__('media_requests.form.for_employee_hint')" employees>
                    <option value="">{{ __('media_requests.form.for_me') }}</option>
                </x-ui.form-select>
            </div>
        @endif

        <x-ui.form-select wire:model.live="programId" :label="__('media_requests.fields.program')" :placeholder="__('common.select')" required>
            @foreach (Program::namesById() as $id => $name)
                <option value="{{ $id }}">{{ $name }}</option>
            @endforeach
        </x-ui.form-select>

        <x-ui.form-select wire:model.live="cityId" :label="__('media_requests.fields.city')" :placeholder="__('common.select')" required>
            @foreach (City::options() as $id => $name)
                <option value="{{ $id }}">{{ $name }}</option>
            @endforeach
        </x-ui.form-select>

        <div class="@2xl/form:col-span-2">
            <x-ui.form-input
                wire:model.live.blur="requestName"
                :label="__('media_requests.fields.name')"
                :help="__('media_requests.form.name_hint')"
                :prefix="$prefix !== null ? $prefix.'_' : null"
                :placeholder="__('media_requests.form.name_placeholder')"
                maxlength="80"
                dir="ltr"
                autocomplete="off"
                required
            />
        </div>

        <x-ui.form-input
            wire:model.live="neededBy"
            type="date"
            :label="__('media_requests.fields.needed_by')"
            :min="today()->toDateString()"
            :help="$earliest !== null ? __('media_requests.form.earliest', ['date' => $earliest->translatedFormat(__('formats.date'))]).' '.__('media_requests.form.work_days').($leadTime->needsOutside($service, $type, $answers) ? ' '.__('media_requests.form.outside_note') : '') : null"
            required
        />

        @if ($rush)
            <div class="@2xl/form:col-span-2 flex flex-col gap-3" data-test="rush-box">
                <x-ui.alert tone="warning" :title="__('media_requests.form.rush_title')">{{ __('media_requests.form.rush_text') }}</x-ui.alert>
                <x-ui.form-textarea wire:model.live.blur="rushReason" :label="__('media_requests.fields.rush_reason')" rows="2" maxlength="1000" required />
            </div>
        @endif
    </div>
</x-ui.form-section>

@if ($programId !== '' && ! $editing)
    <x-ui.alert tone="info" data-test="approval-path">{{ __(app(MediaRequestWorkflow::class)->needsProgramApproval((int) ($forEmployeeId !== '' ? $forEmployeeId : auth()->user()->employee_id), (int) $programId) ? 'media_requests.form.path_two' : 'media_requests.form.path_one') }}</x-ui.alert>
@endif
