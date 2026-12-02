{{-- Board minutes published: one email in both languages, Arabic first. --}}
<x-mail::message>
<div dir="rtl" style="text-align:right">

{{ __('hr_board.email.minutes_body', ['number' => $number, 'date' => $dateAr], 'ar') }}

</div>

{{ __('hr_board.email.minutes_body', ['number' => $number, 'date' => $dateEn], 'en') }}

<x-mail::button :url="$url">
{{ __('hr_board.email.minutes_read', [], 'ar') }} | {{ __('hr_board.email.minutes_read', [], 'en') }}
</x-mail::button>

[{{ __('hr_board.email.minutes_print', [], 'ar') }} | {{ __('hr_board.email.minutes_print', [], 'en') }}]({{ $printUrl }})
</x-mail::message>