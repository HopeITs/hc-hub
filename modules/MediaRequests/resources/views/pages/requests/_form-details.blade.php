{{-- Step 2: the questions of the chosen type. Choices update live because later questions depend on them. --}}
@php
    $details = $catalog->visibleFields($service, $type, $answers, 'details');
@endphp

@if ($type === 'print')
    <x-ui.alert tone="info">{{ __('media_requests.form.print_note') }}</x-ui.alert>
@endif

<x-ui.form-section :title="__('media_requests.types.'.$type)" :hint="__('media_requests.services.'.$catalog->serviceKey($service))" :fields="collect($details)->map(fn (array $field): string => 'answers.'.$field['key'])->all()">
    <div class="grid gap-x-4 gap-y-3 @2xl/form:grid-cols-2">
        @foreach ($details as $field)
            @include('media-requests::pages.requests._form-field', ['field' => $field, 'catalog' => $catalog])
        @endforeach
    </div>
</x-ui.form-section>
