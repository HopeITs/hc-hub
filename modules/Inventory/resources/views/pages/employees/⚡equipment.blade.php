<?php

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Modules\Inventory\Models\Asset;
use Modules\Inventory\Models\Custody;
use Modules\Inventory\Support\Hr\EmployeeEquipment;

/*
 * The "Asset custody" tab of an employee's HR profile (I09 slice 2): what the
 * person holds now and what they handed back, read-only. Hr's page embeds it
 * through the module registry. The viewer's right to read this employee is
 * EmployeeEquipment::canView() (the employee, inventory.view-all, or
 * inventory.view-city in the employee's city), asked before anything is
 * loaded; every other viewer reads only assets inside their own scope. There
 * are no actions here: confirming and reporting stay on "My equipment". The
 * price, the invoice and the supplier are never selected.
 */
new class extends Component {
    #[Locked]
    public int $employeeId = 0;

    public function mount(int $employeeId): void
    {
        abort_unless(Auth::user() !== null && app(EmployeeEquipment::class)->canView(Auth::user(), $employeeId), 403);

        $this->employeeId = $employeeId;
    }

    /**
     * What the employee holds now, by tag.
     *
     * @return Collection<int, Asset>
     */
    #[Computed]
    public function current(): Collection
    {
        return app(EmployeeEquipment::class)->current(Auth::user(), $this->employeeId);
    }

    /**
     * Closed custodies, newest first.
     *
     * @return Collection<int, Custody>
     */
    #[Computed]
    public function returned(): Collection
    {
        return app(EmployeeEquipment::class)->returned(Auth::user(), $this->employeeId);
    }

    /**
     * Whether the viewer is the employee: only then does the tab point to "My equipment".
     */
    #[Computed]
    public function isSelf(): bool
    {
        return Auth::user()?->employee_id !== null && (int) Auth::user()->employee_id === $this->employeeId;
    }
};
?>

@php
    $current = $this->current;
    $returned = $this->returned;
    $user = Auth::user();
    $muted = 'text-secondary-medium dark:text-ink-muted';
    $canOpenMine = $this->isSelf && $user->can('inventory.view-own');
@endphp

<div class="@container flex flex-col gap-4" data-test="employee-equipment">
    <x-card flush :title="__('inventory.employee_tab.title')" :subtitle="__('inventory.employee_tab.subtitle')">
        <x-slot:toolbar>
            <x-button variant="outline" size="sm" icon="printer" :href="route('inventory.employees.custody-form', $employeeId)" target="_blank" rel="noopener" :wire:navigate="false" data-test="employee-equipment-print">{{ __('inventory.employee_tab.print') }}</x-button>
        </x-slot:toolbar>

        <div class="flex flex-col gap-6 p-4 pt-0">
            @if ($canOpenMine)
                <p class="text-sm {{ $muted }}" data-test="employee-equipment-mine">
                    <a href="{{ route('inventory.mine') }}" wire:navigate class="font-medium text-secondary-dark underline-offset-2 hover:underline dark:text-ink">{{ __('inventory.employee_tab.mine_link') }}</a>
                </p>
            @endif

            <section class="flex flex-col gap-3" aria-labelledby="employee-equipment-current-title" data-test="employee-equipment-current">
                <div>
                    <h3 id="employee-equipment-current-title" class="font-bold text-secondary-dark dark:text-ink">{{ __('inventory.employee_tab.current.title') }} <span class="dk-num {{ $muted }}">{{ $current->count() }}</span></h3>
                    <p class="text-sm {{ $muted }}">{{ __('inventory.employee_tab.current.hint') }}</p>
                </div>

                @if ($current->isEmpty())
                    <x-center-empty-state icon="inbox" :title="__('inventory.employee_tab.empty.heading')" :description="__('inventory.employee_tab.empty.body')" data-test="employee-equipment-empty" />
                @else
                    <ul class="grid gap-3 @2xl:grid-cols-2" role="list">
                        @foreach ($current as $asset)
                            <li wire:key="held-{{ $asset->id }}">
                                @include('inventory::pages.employees._equipment-item', ['asset' => $asset, 'custody' => $asset->openCustody, 'mode' => 'held'])
                            </li>
                        @endforeach
                    </ul>
                @endif
            </section>

            @if ($returned->isNotEmpty())
                <details class="group flex flex-col gap-3" data-test="employee-equipment-returned" wire:ignore.self>
                    <summary class="flex cursor-pointer list-none items-center justify-between gap-3 rounded-surface border border-line-soft bg-card px-4 py-3 [&::-webkit-details-marker]:hidden">
                        <span>
                            <span class="block font-bold text-secondary-dark dark:text-ink">{{ __('inventory.employee_tab.returned.title') }} <span class="dk-num {{ $muted }}">{{ $returned->count() }}</span></span>
                            <span class="block text-sm {{ $muted }}">{{ __('inventory.employee_tab.returned.hint') }}</span>
                        </span>
                        <flux:icon.chevron-down class="size-5 shrink-0 {{ $muted }} transition-transform group-open:rotate-180" />
                    </summary>
                    <ul class="mt-3 grid gap-3 @2xl:grid-cols-2" role="list">
                        @foreach ($returned as $custody)
                            <li wire:key="returned-{{ $custody->id }}">
                                @include('inventory::pages.employees._equipment-item', ['asset' => $custody->asset, 'custody' => $custody, 'mode' => 'returned'])
                            </li>
                        @endforeach
                    </ul>
                </details>
            @endif
        </div>
    </x-card>
</div>
