{{-- Step 4: the optional questions, the brief, delivery and files. --}}
@php
    $extras = $catalog->visibleFields($service, $type, $answers, 'extra');
@endphp

@if ($extras !== [])
    <x-ui.form-section :title="__('media_requests.form.extras_title')" optional :fields="collect($extras)->map(fn (array $field): string => 'answers.'.$field['key'])->all()">
        <div class="grid gap-x-4 gap-y-3 @2xl/form:grid-cols-2">
            @foreach ($extras as $field)
                @include('media-requests::pages.requests._form-field', ['field' => $field, 'catalog' => $catalog])
            @endforeach
        </div>
    </x-ui.form-section>
@endif

<x-ui.form-section :title="__('media_requests.form.brief_title')" :fields="['description', 'uploads', 'uploads.*', 'deliveryChannel', 'deliveryContact']">
    <div class="grid gap-x-4 gap-y-3 @2xl/form:grid-cols-2">
        <div class="@2xl/form:col-span-2">
            <x-ui.form-textarea wire:model="description" :label="__('media_requests.fields.description')" :help="__('media_requests.form.description_hint')" rows="4" maxlength="5000" />
            @include('media-requests::pages.requests._proofread', ['field' => 'description'])
        </div>

        <x-ui.form-select wire:model="deliveryChannel" :label="__('media_requests.fields.delivery_channel')" :placeholder="__('common.select')">
            <option value="">{{ __('media_requests.form.no_preference') }}</option>
            @foreach ((array) config('media-requests.delivery_channels') as $channel)
                <option value="{{ $channel }}">{{ __('media_requests.delivery_channels.'.$channel) }}</option>
            @endforeach
        </x-ui.form-select>

        <x-ui.form-input wire:model="deliveryContact" :label="__('media_requests.fields.delivery_contact')" :help="__('media_requests.form.delivery_contact_hint')" maxlength="190" />

        <div class="@2xl/form:col-span-2 flex flex-col gap-2">
            <x-ui.form-field :label="__('media_requests.fields.attachments')" :for="'brief-files'" :help="__('media_requests.form.attachments_hint', ['count' => config('media-requests.files.max_per_upload', 10)])" :error="$errors->first('uploads') ?: $errors->first('uploads.*')">
                <flux:input id="brief-files" type="file" wire:model="uploads" multiple />
            </x-ui.form-field>

            @if ($uploads !== [])
                <ul class="flex flex-col gap-1 text-sm" data-test="brief-uploads">
                    @foreach ($uploads as $upload)
                        <li class="flex items-center gap-2"><flux:icon.paper-clip variant="micro" class="size-4 shrink-0" aria-hidden="true" /><span dir="auto" class="truncate">{{ $upload->getClientOriginalName() }}</span></li>
                    @endforeach
                </ul>
            @endif
        </div>
    </div>
</x-ui.form-section>
