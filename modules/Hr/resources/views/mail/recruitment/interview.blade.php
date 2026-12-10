{{-- Public facts only: name, position, the kind of interview, time, place / link.
     Never pass a reason, a note, a participant or an evaluation into this view. --}}
@php
    $t = fn (string $key, string $locale, array $replace = []): string => __('hr_recruitment.applicant_ui.interviews.'.$key, $replace, $locale);
@endphp
<x-mail::message :message="$message ?? null">
@foreach (['ar' => 'rtl', 'en' => 'ltr'] as $locale => $dir)
@if (! $loop->first)

---

@endif
<div dir="{{ $dir }}" lang="{{ $locale }}" style="text-align: {{ $dir === 'rtl' ? 'right' : 'left' }};">

{{ $t('mail.greeting', $locale, ['name' => $name]) }}

{{ $t('mail.body.'.$kind, $locale, ['position' => $locale === 'ar' ? ($positionAr ?: $positionEn) : ($positionEn ?: $positionAr), 'type' => $t('types.'.$type, $locale)]) }}

**{{ $t('mail.when', $locale) }}:** {{ $locale === 'ar' ? $dateAr : $dateEn }} — {{ $time }} ({{ $numeric }})<br>
**{{ $t('mail.timezone', $locale) }}:** {{ $timezone }}
@if ($duration && $kind !== 'cancelled')
<br>**{{ $t('mail.duration', $locale) }}:** {{ $t('minutes', $locale, ['count' => $duration]) }}
@endif
@if ($location)
<br>**{{ $t('mail.'.($online ? 'platform' : 'location'), $locale) }}:** {{ $location }}
@endif
@if ($meetingUrl)
<br>**{{ $t('mail.join', $locale) }}:** <a href="{{ $meetingUrl }}">{{ $meetingUrl }}</a>
@endif

{{ $t('mail.closing.'.$kind, $locale) }}

{{ $t('mail.signature', $locale) }}

</div>
@endforeach
</x-mail::message>
