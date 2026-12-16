<?php

use App\Support\Settings\SettingCatalog;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * The one Settings place (hub navigation D21, shaped like the reports place,
 * D5): one card per organisation setting the viewer may open, added by the
 * modules through ModuleRegistry::addSettingCards(). The page only lists the
 * ways in: every page or tab a card opens keeps its own gate. Personal
 * settings (security, notifications) and the Cities and Centers pages are
 * not cards.
 */
new #[Layout('layouts::desk'), Title('settings_hub.title')] class extends Component {
    /**
     * The viewer's cards under their module's heading, modules and cards in registration order.
     *
     * @return array<string, list<array{key: string, route: string, parameters: array<string, string|int>, title: string, lead: string, icon: string, heading: string}>>
     */
    #[Computed]
    public function groups(): array
    {
        $groups = [];

        foreach (app(SettingCatalog::class)->for(Auth::user()) as $card) {
            $groups[$card['heading']][] = $card;
        }

        return $groups;
    }
}; ?>

@php
    $count = array_sum(array_map(count(...), $this->groups));
    // A module's name is worth a heading only when it tells two modules' cards apart.
    $grouped = count($this->groups) > 1;
    $cardTitle = $grouped ? 'h3' : 'h2';
@endphp

<x-desk.register heading-id="organisation-settings-heading" :title="__('settings_hub.title')" :count="$count" data-tour="organisation-settings">
    <x-slot:figures>{{ __('settings_hub.lead') }}</x-slot:figures>

    @if ($this->groups === [])
        <x-center-empty-state icon="cog-6-tooth" :title="__('settings_hub.empty')" :description="__('settings_hub.empty_body')" data-testid="organisation-settings-empty" />
    @else
        <div class="space-y-8" data-testid="organisation-settings" data-tour="organisation-settings-cards">
            @foreach ($this->groups as $heading => $cards)
                <section wire:key="setting-group-{{ $loop->index }}" @if ($grouped) aria-labelledby="organisation-settings-group-{{ $loop->index }}" @endif>
                    @if ($grouped)
                        <h2 id="organisation-settings-group-{{ $loop->index }}" class="mb-3 text-h4 font-bold text-secondary-dark dark:text-ink" data-testid="organisation-settings-group">{{ __($heading) }}</h2>
                    @endif

                    <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                        @foreach ($cards as $card)
                            <a href="{{ route($card['route'], $card['parameters']) }}" wire:navigate wire:key="setting-card-{{ $card['key'] }}" data-testid="organisation-setting-card-{{ $card['key'] }}" class="block rounded-panel border border-panel-border bg-white p-5 shadow-card transition-[translate,box-shadow] hover:-translate-y-0.5 hover:shadow-card-hover focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus motion-reduce:transition-none motion-reduce:hover:translate-y-0 dark:border-transparent dark:bg-surface-1 dark:shadow-raised">
                                <span class="flex size-6 items-center justify-center text-secondary-medium dark:text-ink-muted" aria-hidden="true"><flux:icon :name="$card['icon']" variant="outline" class="size-6" /></span>
                                <{{ $cardTitle }} class="mt-3 text-base font-bold text-secondary-dark dark:text-ink">{{ __($card['title']) }}</{{ $cardTitle }}>
                                <p class="mt-2 type-meta text-secondary-medium dark:text-ink-muted">{{ __($card['lead']) }}</p>
                                <span class="mt-4 inline-block text-sm font-semibold text-secondary-dark underline dark:text-ink">{{ __('settings_hub.open') }}</span>
                            </a>
                        @endforeach
                    </div>
                </section>
            @endforeach
        </div>
    @endif
</x-desk.register>
