<x-mail::message>
<div dir="rtl" style="text-align:right">

صدر محضر اجتماع مجلس الإدارة رقم {{ $number }} المنعقد يوم {{ $dateAr }}، ويمكن قراءته وطباعته من النظام.

</div>

The minutes of board meeting no. {{ $number }} ({{ $dateEn }}) are published and can be read and printed in the system.

<x-mail::button :url="$url">
قراءة المحضر | Read the minutes
</x-mail::button>

[نسخة للطباعة | Printable copy]({{ $printUrl }})
</x-mail::message>
