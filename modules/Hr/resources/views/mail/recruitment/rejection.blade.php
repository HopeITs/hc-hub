{{-- Public facts only: name and position. Never pass a reason or a note into this view. --}}
@php
    $t = fn (string $key, string $locale, array $replace = []): string => __('hr_recruitment.applicant_ui.decisions.mail.'.$key, $replace, $locale);
@endphp
<x-mail::message :message="$message ?? null">
@foreach (['ar' => 'rtl', 'en' => 'ltr'] as $locale => $dir)
@if (! $loop->first)

---

@endif
<div dir="{{ $dir }}" lang="{{ $locale }}" style="text-align: {{ $dir === 'rtl' ? 'right' : 'left' }};">

{{ $t('greeting', $locale, ['name' => $name]) }}

{{ $t('body', $locale, ['position' => $locale === 'ar' ? ($positionAr ?: $positionEn) : ($positionEn ?: $positionAr)]) }}

{{ $t('closing', $locale) }}

{{ $t('signature', $locale) }}

</div>
@endforeach
</x-mail::message>
