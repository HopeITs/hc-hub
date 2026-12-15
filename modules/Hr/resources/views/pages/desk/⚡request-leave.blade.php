<?php

use App\Livewire\Concerns\Desk\IsDeskPanel;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Modules\Hr\Support\Desk\RequestLeave;

/**
 * Request leave (D16, N06): the viewer picks a leave type (each with its days
 * left) and the dates, and the button opens the one leave form on My leaves
 * with them filled in (?new=1&balance=&date=&to=). Nothing is sent or checked
 * here: the leaves page re-checks every value and ignores what it may not take.
 */
new class extends Component {
    use IsDeskPanel;

    #[Locked]
    public string $card = 'hr-request-leave';

    public string $balance = '';

    public string $from = '';

    public string $to = '';

    public function mount(): void
    {
        $this->from = today()->format('Y-m-d');
        $this->to = $this->from;
    }

    /**
     * An end before the new start follows it, as the form's own dates do.
     */
    public function updatedFrom(): void
    {
        if ($this->from !== '' && $this->to !== '' && $this->to < $this->from) {
            $this->to = $this->from;
        }
    }

    /**
     * @return list<array{id: int, label: string, remaining: string, annual: bool}>
     */
    #[Computed]
    public function types(): array
    {
        return RequestLeave::types(auth()->user());
    }

    /**
     * The leave form's address with what was picked; a type the card does not offer is left out.
     */
    #[Computed]
    public function href(): string
    {
        $offered = in_array((int) $this->balance, array_column($this->types, 'id'), true);

        return route('hr.leave.index', array_filter([
            'new' => 1,
            'balance' => $offered ? (int) $this->balance : null,
            'date' => $this->from,
            'to' => $this->to,
        ], fn (mixed $value): bool => $value !== null && $value !== ''));
    }
};
?>

@php
    $types = $this->types;
    $empty = $types === [];
@endphp

<x-desk.panel :empty="$empty" :id="$card" register="hr.leave.index" :title="__('hr_desk.cards.request-leave.title')" :tagline="__('hr_desk.cards.request-leave.tagline')" :filterable="false" :size="$size" :cols="$gridCols" :height="$gridRows" :index="$index" :total="$total">
    @if ($empty)
        <x-center-empty-state icon="calendar-days" :title="__('hr_desk.cards.request-leave.empty')" />
    @else
        <div class="dk-req-leave grid gap-3 overflow-y-auto p-1" data-test="request-leave-card">
            <label class="dk-field" for="dk-req-leave-type-{{ $index }}">
                <span>{{ __('hr_desk.cards.request-leave.type') }}</span>
                <select id="dk-req-leave-type-{{ $index }}" wire:model.live="balance" data-test="request-leave-type">
                    <option value="">{{ __('hr_desk.cards.request-leave.type_placeholder') }}</option>
                    @foreach ($types as $type)
                        <option value="{{ $type['id'] }}">{{ __('hr_desk.cards.request-leave.option', ['type' => $type['label'], 'left' => $type['remaining']]) }}</option>
                    @endforeach
                </select>
            </label>

            <div class="flex flex-wrap gap-3">
                <label class="dk-field min-w-0 grow basis-44" for="dk-req-leave-from-{{ $index }}">
                    <span>{{ __('hr_desk.cards.request-leave.from') }}</span>
                    <input id="dk-req-leave-from-{{ $index }}" type="date" dir="ltr" wire:model.live="from" min="{{ today()->format('Y-m-d') }}" data-test="request-leave-from">
                </label>
                <label class="dk-field min-w-0 grow basis-44" for="dk-req-leave-to-{{ $index }}">
                    <span>{{ __('hr_desk.cards.request-leave.to') }}</span>
                    <input id="dk-req-leave-to-{{ $index }}" type="date" dir="ltr" wire:model.live="to" min="{{ $from !== '' ? $from : today()->format('Y-m-d') }}" data-test="request-leave-to">
                </label>
            </div>

            <p class="text-sm text-ink-muted">{{ __('hr_desk.cards.request-leave.hint') }}</p>

            <a href="{{ $this->href }}" class="dk-btn dk-primary justify-self-start" data-test="request-leave-open" wire:loading.class="pointer-events-none opacity-60" wire:target="balance,from,to">
                {{ __('hr_desk.cards.request-leave.open') }}
            </a>
        </div>
    @endif
</x-desk.panel>
