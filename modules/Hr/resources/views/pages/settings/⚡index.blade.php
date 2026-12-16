<?php

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Modules\Hr\Support\Settings\HrAccess;
use Modules\Hr\Support\Settings\ReferenceTables;

/*
 * HR settings: one page for HR's reference tables (the old "Basic
 * Settings"). It only chooses which tab to mount; every tab is its own
 * component with its own list, dialog, validation and permission checks.
 * The tab lives in the query string (?tab=departments), so it can be
 * bookmarked and works with the back button. Cities are no longer a tab:
 * they are managed on the one Cities page in Administration (hub-nav D19),
 * and an old ?tab=cities link is sent there.
 */
new #[Layout('layouts::desk'), Title('hr_settings.titles.index')] class extends Component {
    private const DefaultTab = 'contract-types';

    #[Url(as: 'tab', history: true, except: self::DefaultTab)]
    public string $tab = self::DefaultTab;

    public function mount(): void
    {
        Gate::authorize('project-basics.view');

        if ($this->tab === 'cities') {
            $this->redirectRoute('admin.cities.index');

            return;
        }

        if (! in_array($this->tab, $this->tabKeys(), true)) {
            $this->tab = self::DefaultTab;
        }
    }

    public function updatedTab(): void
    {
        if (! in_array($this->tab, $this->tabKeys(), true)) {
            $this->tab = self::DefaultTab;
        }
    }

    /** @return list<string> */
    private function tabKeys(): array
    {
        return ReferenceTables::keys();
    }

    /** @return list<array{key: string, label: string}> */
    #[Computed]
    public function tabs(): array
    {
        return array_map(
            fn (string $key): array => ['key' => $key, 'label' => __('hr_settings.tabs.'.$key)],
            $this->tabKeys(),
        );
    }

    /** Holidays have their own page; only national HR sets them from here. */
    #[Computed]
    public function holidaysUrl(): ?string
    {
        return Route::has('hr.leave.holidays') && HrAccess::for(Auth::user())->isNational()
            ? route('hr.leave.holidays')
            : null;
    }
};
?>

<x-desk.register class="@container/directory" heading-id="hr-settings-heading" :title="__('hr_settings.titles.index')" data-hr-settings>
    <x-slot:actions>
        @if ($this->holidaysUrl !== null)
            <x-button variant="outline" icon="calendar-days" :href="$this->holidaysUrl" wire:navigate data-test="hr-settings-holidays">
                {{ __('hr_settings.tabs.holidays') }}
            </x-button>
        @endif
        @can('programs.view')
            <x-button variant="outline" icon="rectangle-stack" :href="route('hr.settings.programs.index')" wire:navigate>
                {{ __('hr_settings.titles.programs') }}
            </x-button>
        @endcan
        @can('centers.view')
            <x-button variant="outline" icon="building-office-2" :href="route('centers.index')" wire:navigate data-test="hr-settings-centers">
                {{ __('hr_settings.titles.centers') }}
            </x-button>
        @endcan
    </x-slot:actions>

    <x-ui.relation-tabs :tabs="$this->tabs" :active="$tab" wire-target="tab" class="mb-4" aria-label="{{ __('hr_settings.titles.index') }}" />

    <div role="tabpanel" data-hr-settings-tab="{{ $tab }}">
        <livewire:hr::settings.reference-table :table="$tab" :key="'hr-settings-'.$tab" />
    </div>
</x-desk.register>
