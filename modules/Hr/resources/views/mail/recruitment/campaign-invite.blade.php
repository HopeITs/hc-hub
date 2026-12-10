{{-- Invitation to apply to an invite-only campaign: one email in both languages, Arabic first. --}}
@php
    $t = fn (string $key, string $locale, array $replace = []): string => __('hr_recruitment.invites_ui.invite_mail.'.$key, $replace, $locale);
@endphp
<x-mail::message :message="$message ?? null">
@foreach (['ar' => 'rtl', 'en' => 'ltr'] as $locale => $dir)
@if (! $loop->first)

---

@endif
<div dir="{{ $dir }}" lang="{{ $locale }}" style="text-align: {{ $dir === 'rtl' ? 'right' : 'left' }};">

**{{ $t('heading', $locale) }}**

{{ $t('greeting', $locale, ['name' => $name]) }}

{{ $t('intro', $locale, ['position' => $position[$locale] ?: $position['en']]) }}

**{{ $t('use_email', $locale) }}:** <span dir="ltr">{{ $email }}</span>
@if ($closes)
<br>**{{ $t('closes', $locale) }}:** {{ $closes->copy()->locale($locale)->translatedFormat('d M Y') }}
@endif

</div>
@endforeach

<x-mail::button :url="$url">
{{ $t('apply', 'ar') }} | {{ $t('apply', 'en') }}
</x-mail::button>

<div dir="ltr" style="word-break: break-all;"><a href="{{ $url }}">{{ $url }}</a></div>

{{ $t('no_reply', 'ar') }}<br>{{ $t('no_reply', 'en') }}
</x-mail::message>
