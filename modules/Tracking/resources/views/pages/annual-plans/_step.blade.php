{{-- One step of a progress rail ($number, $label, $done, $now): a bar and its numbered label. Done shows a tick and now is marked for assistive tech, so the state never rests on colour alone. --}}
<li @class(['flex min-w-0 flex-col gap-1.5 text-xs font-semibold', 'text-desk-ink' => $done, 'text-brand-ink' => $now, 'text-desk-ink-3' => ! $done && ! $now]) @if ($now) aria-current="step" @endif data-step-state="{{ $done ? 'done' : ($now ? 'now' : 'todo') }}">
    <span @class(['h-1 rounded-full', 'bg-status-good' => $done, 'bg-primary' => $now, 'bg-desk-line' => ! $done && ! $now]) aria-hidden="true"></span>
    <span>@if ($done)<span aria-hidden="true">✓ </span>@endif{{ $number }}. {{ $label }}</span>
</li>
