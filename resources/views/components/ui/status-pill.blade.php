@props(['case'])

{{-- Old name kept for the task card (plan task 2.4): a task status as the
     shared status chip. The markup lives in FluxMarkup::statusPill(), the same
     hc-hr chip shape as x-status, so list rows can emit
     it without a component render each. --}}
{{ \App\Support\FluxMarkup::statusPill($case, (string) $attributes->get('class')) }}
