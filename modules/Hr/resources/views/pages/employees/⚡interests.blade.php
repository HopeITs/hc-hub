<?php

use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use Modules\Hr\Models\Interest;
use Modules\Hr\Support\AboutMe\InterestMatches;

/*
 * Who shares an interest (ported from hc-hr's InterestPeople, 2026-12-03):
 * the popular ones as chips, and for one of them the active colleagues who
 * chose to share their "About me". Any signed-in user may open it (every
 * active colleague is in the directory); a colleague who does not share
 * their space is simply not listed.
 */
new #[Layout('layouts::desk'), Title('hr_about_me.browse.title')] class extends Component {
    public ?Interest $interest = null;

    public function mount(?Interest $interest = null): void
    {
        $this->interest = $interest?->exists ? $interest : null;
    }

    public function with(InterestMatches $matches): array
    {
        $people = $this->interest
            ? $matches->sharing()
                ->whereHas('interestTags', fn ($query) => $query->where('interests.id', $this->interest->id))
                ->with('city')
                ->orderBy('first_name_'.(app()->getLocale() === 'ar' ? 'ar' : 'en'))
                ->limit(200)
                ->get()
            : collect();

        return [
            'popular' => $matches->popular(),
            'people' => $people,
        ];
    }
};
?>

@php
    $muted = 'text-secondary-medium dark:text-ink-muted';
    $ink = 'text-secondary-dark dark:text-ink';
    $chip = 'rounded-full px-3 py-1.5 text-xs font-semibold transition';
    $chipOff = 'bg-secondary-soft '.$muted.' hover:bg-secondary-light dark:bg-surface-2';
    $chipOn = 'border border-secondary-dark bg-white '.$ink.' dark:border-ink dark:bg-surface';
@endphp

<div class="flex flex-col gap-6">
    <x-ui.detail-header
        :breadcrumbs="$interest ? [['label' => __('hr_about_me.browse.title'), 'href' => route('hr.employees.interests')], ['label' => $interest->label]] : [['label' => __('hr_about_me.browse.title')]]"
        :title="$interest ? $interest->label : __('hr_about_me.browse.title')"
        :subtitle="$interest ? trans_choice('hr_about_me.browse.people', $people->count(), ['count' => $people->count()]) : __('hr_about_me.browse.lead')" />

    @if ($interest)
        @if ($people->isEmpty())
            <x-ui.panel><p class="p-4 text-sm {{ $muted }}">{{ __('hr_about_me.browse.nobody') }}</p></x-ui.panel>
        @else
            <ul class="grid gap-3 sm:grid-cols-2" data-test="interest-people">
                @foreach ($people as $person)
                    <li wire:key="p-{{ $person->id }}">
                        <a href="{{ route('hr.employees.show', $person->username) }}" wire:navigate class="block rounded-xl border border-panel-border bg-white p-4 hover:bg-secondary-soft dark:bg-surface dark:hover:bg-surface-2">
                            <span class="block text-sm font-semibold {{ $ink }}" dir="auto">{{ $person->name }}</span>
                            @if ($person->city)
                                <span class="block text-xs {{ $muted }}">{{ $person->city->name }}</span>
                            @endif
                        </a>
                    </li>
                @endforeach
            </ul>
        @endif
    @endif

    <div>
        <p class="mb-3 text-xs font-semibold {{ $muted }}">{{ __('hr_about_me.browse.popular') }}</p>
        @if ($popular->isEmpty())
            <p class="text-sm {{ $muted }}">{{ __('hr_about_me.browse.empty') }}</p>
        @else
            <div class="flex flex-wrap gap-2" data-test="popular-interests">
                @foreach ($popular as $item)
                    <a href="{{ route('hr.employees.interests', $item) }}" wire:navigate wire:key="pop-{{ $item->id }}" @class([$chip, $chipOn => $interest?->id === $item->id, $chipOff => $interest?->id !== $item->id])>{{ $item->label }} <span class="tabular-nums">{{ $item->people_count }}</span></a>
                @endforeach
            </div>
        @endif
    </div>
</div>
