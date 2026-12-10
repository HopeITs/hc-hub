{{-- A copy of the candidate's own answers, in the language they applied in. --}}
@php
    $dir = $locale === 'ar' ? 'rtl' : 'ltr';
    $t = fn (string $key, array $replace = []): string => __('hr_recruitment.applicant_ui.response_receipt.'.$key, $replace, $locale);
@endphp
<x-mail::message :message="$message ?? null">
<div dir="{{ $dir }}" lang="{{ $locale }}" style="text-align: {{ $dir === 'rtl' ? 'right' : 'left' }};">

**{{ $t('heading') }}**

{{ $t('greeting', ['name' => $name]) }}

{{ $t('intro') }}

**{{ $t('position') }}:** {{ $position }}<br>
**{{ $t('submitted_at') }}:** {{ $submittedAt }}

**{{ $t('responses') }}**

@foreach ($responses as $response)
**{{ $response['label'] }}**<br>
{!! nl2br(e($response['value'])) !!}

@endforeach
{{ $t('no_reply') }}

</div>
</x-mail::message>
