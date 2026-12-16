@php
    /*
     * One balance on "My leaves", drawn as hc-hr's x-leave-card: annual leave
     * gets the big "days left / days earned" figure and spans two columns.
     * $card is one of the page's balances(): the figures stay the hub's
     * (LeaveEligibility, LeaveRequestPricing), in whole and half hours.
     */
    $perDay = $card['perDay'];
    $splitDays = fn (float $hours): int => (int) \Modules\Hr\Support\Leave\LeaveRequestPricing::splitDays($hours, $perDay)[0];
    /* hc-hr bolds each number (<strong class="text-secondary-dark">); the words are escaped first, so the lines print raw. */
    $figure = fn (float $hours): \Illuminate\Support\HtmlString => new \Illuminate\Support\HtmlString(preg_replace(
        '/\d+/u',
        '<strong class="text-secondary-dark">$0</strong>',
        e(\Modules\Hr\Support\Leave\LeaveFormat::forBalance($card['balance'], $hours, $perDay, 'hr_leave.my.units')),
    ));
@endphp

<div @class([
    'flex w-full min-w-0 items-end gap-4 rounded-surface bg-card px-6 py-4 max-sm:flex-wrap sm:gap-8',
    'col-span-1 sm:col-span-2' => $card['annual'],
    'col-span-1' => ! $card['annual'],
]) wire:key="balance-{{ $card['balance']->id }}" data-balance="{{ $card['balance']->id }}">
    @if ($card['annual'])
        {{-- Phones: the details drop below the figure instead of being pushed off-screen. --}}
        <div class="flex shrink-0 items-end max-sm:w-full sm:-mb-3">
            <span class="num text-[72px] font-extrabold leading-none text-ink-2 sm:text-[125px]" data-balance-days-left>{{ $splitDays($card['remaining']) }}</span>
            <span class="mb-4 text-h2 font-semibold text-ink-2">/{{ $splitDays($card['deserved']) }}</span>
        </div>

        <div class="hidden h-26 shrink-0 border-s border-ink-2 sm:block"></div>
    @endif
    <div class="flex min-w-0 flex-1 flex-col justify-between max-sm:basis-full">
        <h4 class="text-base font-bold text-ink-2">{{ $card['balance']->leaveType?->name }}</h4>
        <div class="w-6 border-3 border-b border-ink"></div>
        <ul class="mt-3 space-y-1 text-small leading-relaxed text-ink-3">
            <li class="text-start text-ink-3"><span>{!! __('hr_leave.my.used', ['attr' => $figure($card['used'])]) !!}</span></li>
            <li><span>{!! __($card['annual'] ? 'hr_leave.my.available' : 'hr_leave.my.remaining', ['attr' => $figure($card['remaining'])]) !!}</span></li>
            <li><span>{!! __('hr_leave.my.pending', ['attr' => $figure($card['pending'])]) !!}</span></li>
            <li><span>{!! __('hr_leave.my.total', ['attr' => $figure($card['deserved'])]) !!}</span></li>
        </ul>
    </div>
</div>
