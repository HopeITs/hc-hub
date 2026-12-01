{{-- Board meeting tomorrow: one email in both languages, Arabic first. --}}
@php
    $whenKey = $place ? 'hr_board.email.reminder_when_place' : 'hr_board.email.reminder_when';
@endphp
<x-mail::message>
<div dir="rtl" style="text-align:right">

{{ __($whenKey, ['number' => $number, 'date' => $dateAr, 'time' => $time, 'place' => $place], 'ar') }}

{{ __('hr_board.email.reminder_absence', [], 'ar') }} {{ __('hr_board.email.reminder_invite', [], 'ar') }}

</div>

{{ __($whenKey, ['number' => $number, 'date' => $dateEn, 'time' => $time, 'place' => $place], 'en') }} {{ __('hr_board.email.reminder_absence', [], 'en') }} {{ __('hr_board.email.reminder_invite', [], 'en') }}

<x-mail::button :url="$url">
{{ __('hr_board.email.reminder_open', [], 'ar') }} | {{ __('hr_board.email.reminder_open', [], 'en') }}
</x-mail::button>
</x-mail::message>