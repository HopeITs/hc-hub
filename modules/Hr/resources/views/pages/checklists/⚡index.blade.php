<?php

use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use Modules\Hr\Livewire\Concerns\Checklists\ReadsChecklistLists;
use Modules\Hr\Models\Checklist;
use Modules\Hr\Support\Checklists\ChecklistWorkflow;
use Modules\Hr\Support\Checklists\EquipmentRegister;

/*
 * The four checklist lists of the old HR app on one page: my items
 * (checklists.view-own), items I must hand over (checklists.deliver), items I
 * must take back (checklists.receive) and my department's finished hand-overs
 * (checklists.manage). The route name picks the list; the route and mount()
 * both check that list's permission. Confirming a hand-over or a return goes
 * through ChecklistWorkflow, which re-scopes the id to the signed-in employee.
 * The "to deliver" and "to return" tabs carry their pending counts on every
 * list (D12), counted by the lists' own queries.
 *
 * Inventory is optional (I09): when a module binds an EquipmentRegister, a
 * deliverer may pick a device for a line it can take one, and confirming the
 * delivery hands it over (and the return takes it back) in the same
 * transaction. Without one the page works as it always did.
 */
new #[Layout('layouts::desk'), Title('hr_checklists.titles.index')] class extends Component {
    use ReadsChecklistLists;
    use WithPagination;

    /** list => [route name, policy ability] */
    public const LISTS = [
        'mine' => ['hr.checklists.index', 'viewOwn'],
        'delivers' => ['hr.checklists.pending-delivers', 'deliver'],
        'returns' => ['hr.checklists.pending-returns', 'receive'],
        'done' => ['hr.checklists.done-requests', 'viewDone'],
    ];

    #[Locked]
    public string $list = 'mine';

    /** @var array<int|string, string> a note per row, typed before confirming */
    public array $notes = [];

    #[Url(except: '')]
    public string $search = '';

    #[Url(except: '')]
    public string $action = '';

    #[Url(except: '')]
    public string $item = '';

    #[Url(except: '')]
    public string $person = '';

    /** The "pick a device" dialog; its body renders only while this is on. */
    public bool $showDeviceModal = false;

    #[Locked]
    public ?int $deviceChecklistId = null;

    public string $deviceSearch = '';

    /** @var array<int, int> checklist id => the asset chosen for it (checked again when confirming) */
    #[Locked]
    public array $devices = [];

    public function mount(): void
    {
        $routeName = (string) request()->route()?->getName();

        foreach (self::LISTS as $list => [$name]) {
            if ($name === $routeName) {
                $this->list = $list;
            }
        }

        $this->authorizeList();
        $this->normaliseFilters();
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['search', 'action', 'item', 'person'], true)) {
            $this->normaliseFilters();
            $this->resetPage();
        }
    }

    public function clearFilters(): void
    {
        $this->reset(['search', 'action', 'item', 'person']);
        $this->resetPage();
    }

    public function markDelivered(int $checklistId): void
    {
        Gate::authorize('deliver', Checklist::class);

        $employeeId = Auth::user()?->employee_id;
        abort_if($employeeId === null, 403);

        $this->resetErrorBag('delivery');

        try {
            app(ChecklistWorkflow::class)->markDelivered($checklistId, $employeeId, $this->noteFor($checklistId), null, $this->devices[$checklistId] ?? null);
        } catch (DomainException $refusal) {
            // The refused device is no longer on offer, so its row shows no "remove" control:
            // forget the choice here, or every later confirm would send the same id again.
            unset($this->devices[$checklistId], $this->chosenDevices);
            $this->addError('delivery', $refusal->getMessage());

            return;
        }

        unset($this->notes[$checklistId], $this->devices[$checklistId], $this->pendingDelivers, $this->pendingDeliversCount, $this->offeredDeliveries, $this->chosenDevices);
        $this->dispatch('hr-checklist-counts-changed');

        Flux::toast(variant: 'success', text: __('hr_checklists.marked_delivered'));
    }

    public function markReceived(int $checklistId): void
    {
        Gate::authorize('receive', Checklist::class);

        $employeeId = Auth::user()?->employee_id;
        abort_if($employeeId === null, 403);

        $this->resetErrorBag('delivery');

        try {
            app(ChecklistWorkflow::class)->markReceived($checklistId, $employeeId, $this->noteFor($checklistId));
        } catch (DomainException $refusal) {
            $this->addError('delivery', $refusal->getMessage());

            return;
        }

        unset($this->notes[$checklistId], $this->pendingReturns, $this->pendingReturnsCount);
        $this->dispatch('hr-checklist-counts-changed');

        Flux::toast(variant: 'success', text: __('hr_checklists.marked_received'));
    }

    /**
     * Open the device dialog for one of my pending deliveries.
     */
    public function openDevicePicker(int $checklistId): void
    {
        $this->deliveryRow($checklistId);

        $this->deviceChecklistId = $checklistId;
        $this->deviceSearch = '';
        $this->resetErrorBag('device');
        $this->showDeviceModal = true;
    }

    public function closeDevicePicker(): void
    {
        $this->showDeviceModal = false;
        $this->deviceChecklistId = null;
        $this->deviceSearch = '';
        $this->resetErrorBag('device');
    }

    /**
     * Choose one device for the line the dialog was opened for; only one the
     * register offers for that line to me.
     */
    public function chooseDevice(int $assetId): void
    {
        abort_if($this->deviceChecklistId === null, 404);

        $row = $this->deliveryRow($this->deviceChecklistId);
        $register = $this->equipmentRegister();

        if ($register === null || $register->describe(Auth::user(), $row, $assetId) === null) {
            $this->addError('device', __('hr_checklists.device.unavailable'));

            return;
        }

        $this->devices[$row->id] = $assetId;
        unset($this->chosenDevices);
        $this->closeDevicePicker();
    }

    public function clearDevice(int $checklistId): void
    {
        $this->deliveryRow($checklistId);

        unset($this->devices[$checklistId], $this->chosenDevices);
    }

    /**
     * Another checklist screen changed a hand-over: forget the cached counts.
     */
    #[On('hr-checklist-counts-changed')]
    public function refreshCounts(): void
    {
        unset($this->pendingDelivers, $this->pendingReturns, $this->pendingDeliversCount, $this->pendingReturnsCount, $this->offeredDeliveries, $this->chosenDevices);
    }

    /**
     * The ids of my pending deliveries a device can be picked for.
     *
     * @return list<int>
     */
    #[Computed]
    public function offeredDeliveries(): array
    {
        $register = $this->equipmentRegister();

        if ($register === null || $this->list !== 'delivers') {
            return [];
        }

        return $register->offeredFor(Auth::user(), $this->pendingDelivers);
    }

    /**
     * The devices chosen so far, for the rows that still offer one:
     * checklist id => id, tag and label.
     *
     * @return array<int, array{id: int, tag: string, label: string}>
     */
    #[Computed]
    public function chosenDevices(): array
    {
        $register = $this->equipmentRegister();
        $chosen = [];

        if ($register === null || $this->devices === []) {
            return $chosen;
        }

        foreach ($this->pendingDelivers as $row) {
            $assetId = $this->devices[$row->id] ?? null;
            $device = $assetId === null ? null : $register->describe(Auth::user(), $row, $assetId);

            if ($device !== null) {
                $chosen[$row->id] = $device;
            }
        }

        return $chosen;
    }

    /**
     * The devices the dialog lists for its line: only for someone the line
     * is on offer to (the flag and the search text are public state).
     *
     * @return list<array{id: int, tag: string, label: string}>
     */
    #[Computed]
    public function deviceResults(): array
    {
        $register = $this->equipmentRegister();

        if ($register === null || ! $this->showDeviceModal || $this->deviceChecklistId === null || $this->employeeId() === null) {
            return [];
        }

        $row = $this->pendingDeliversQuery()->whereKey($this->deviceChecklistId)->first();

        return $row === null ? [] : $register->search(Auth::user(), $row, $this->deviceSearch);
    }

    /**
     * One of MY pending deliveries; any other id is a 404, as in the workflow.
     */
    private function deliveryRow(int $checklistId): Checklist
    {
        Gate::authorize('deliver', Checklist::class);
        abort_if($this->employeeId() === null, 403);

        $row = $this->pendingDeliversQuery()->whereKey($checklistId)->first();
        abort_unless($row !== null, 404);

        return $row;
    }

    private function equipmentRegister(): ?EquipmentRegister
    {
        return app()->bound(EquipmentRegister::class) ? app(EquipmentRegister::class) : null;
    }

    private function authorizeList(): void
    {
        Gate::authorize(self::LISTS[$this->list][1], Checklist::class);
    }

    private function noteFor(int $checklistId): ?string
    {
        $note = trim((string) ($this->notes[$checklistId] ?? ''));

        return $note === '' ? null : mb_substr($note, 0, 1000);
    }

    private function normaliseFilters(): void
    {
        if (! in_array($this->action, ['delivered', 'received'], true)) {
            $this->action = '';
        }

        if ($this->item !== '' && ! ctype_digit($this->item)) {
            $this->item = '';
        }

        if ($this->person !== '' && ! ctype_digit($this->person)) {
            $this->person = '';
        }
    }
};
?>

@php
    $user = auth()->user();
    $hasEmployee = $user->employee_id !== null;

    $tabs = [];

    foreach ($this::LISTS as $key => [$routeName, $ability]) {
        if ($user->can($ability, \Modules\Hr\Models\Checklist::class)) {
            $tabs[$key] = [
                'route' => $routeName,
                'label' => __('hr_checklists.lists.'.$key),
                'count' => match ($key) {
                    'delivers' => $this->pendingDeliversCount,
                    'returns' => $this->pendingReturnsCount,
                    default => 0,
                },
            ];
        }
    }

    $count = match ($list) {
        'mine' => $this->myItems->count(),
        'delivers' => $this->pendingDeliversCount,
        'returns' => $this->pendingReturnsCount,
        default => $this->doneRequests->total(),
    };

    $filtersActive = $search !== '' || $action !== '' || $item !== '' || $person !== '';
@endphp

<x-desk.register class="@container" heading-id="hr-checklists-heading" :title="__('hr_checklists.lists.'.$list)" :count="$count" data-hr-checklists="{{ $list }}">
    @if ($list === 'done' && $this->departmentContext !== null)
        <x-slot:search>
            <x-desk.register-search :label="__('hr_checklists.search')" :placeholder="__('hr_checklists.search_placeholder')" wire:model.live.debounce.300ms="search" />
        </x-slot:search>
        <x-slot:filters>
            <x-ui.header-filter-select :label="__('hr_checklists.columns.action')" wire:model.live="action" :value="$action">
                <option value="">{{ __('hr_checklists.all_actions') }}</option>
                <option value="delivered">{{ __('hr_checklists.status.delivered') }}</option>
                <option value="received">{{ __('hr_checklists.status.received') }}</option>
            </x-ui.header-filter-select>

            <x-ui.header-filter-select :label="__('hr_checklists.columns.item')" wire:model.live="item" :value="$item">
                <option value="">{{ __('hr_checklists.all_items') }}</option>
                @foreach ($this->itemOptions as $itemOption)
                    <option value="{{ $itemOption->id }}">{{ $itemOption->name }}</option>
                @endforeach
            </x-ui.header-filter-select>

            <x-ui.header-filter-select :label="__('hr_checklists.columns.done_by')" wire:model.live="person" :value="$person">
                <option value="">{{ __('hr_checklists.all_people') }}</option>
                @foreach ($this->departmentPeople as $personOption)
                    <option value="{{ $personOption->id }}">{{ $personOption->name }}</option>
                @endforeach
            </x-ui.header-filter-select>
        </x-slot:filters>
    @endif

    @if (count($tabs) > 1)
        <nav class="mb-4 flex flex-wrap items-center gap-1 border-b border-secondary-soft dark:border-line" aria-label="{{ __('hr_checklists.titles.index') }}">
            @foreach ($tabs as $key => $tab)
                <a
                    href="{{ route($tab['route']) }}"
                    wire:navigate
                    wire:key="checklist-tab-{{ $key }}"
                    @if ($key === $list) aria-current="page" @endif
                    @class([
                        'inline-flex min-h-11 touch-manipulation items-center gap-1.5 border-b-2 px-3 text-sm font-medium transition-colors sm:min-h-10',
                        'border-primary text-secondary-dark dark:text-ink' => $key === $list,
                        'border-transparent text-secondary-medium hover:text-secondary-dark dark:text-ink-muted dark:hover:text-ink' => $key !== $list,
                    ])
                >
                    {{ $tab['label'] }}
                    @if ($tab['count'] > 0)
                        <span class="inline-flex min-w-5 items-center justify-center rounded-md border border-secondary-light px-1 text-xs font-semibold tabular-nums dark:border-line" data-test="checklist-tab-count-{{ $key }}" aria-hidden="true">{{ $tab['count'] }}</span>
                        <span class="sr-only">{{ trans_choice('hr_checklists.tab_pending_count', $tab['count'], ['count' => $tab['count']]) }}</span>
                    @endif
                </a>
            @endforeach
        </nav>
    @endif

    <div class="relative" wire:loading.delay.attr="aria-busy" wire:target="list,search,action,item,person,clearFilters,gotoPage,nextPage,previousPage" data-loading-region>
    @if ($list !== 'done' && ! $hasEmployee)
        <x-center-empty-state icon="user" :title="__('hr_checklists.no_employee_heading')" :description="__('hr_checklists.no_employee_body')" />
    @elseif ($list === 'mine')
        @include('hr::pages.checklists._index-mine')
    @elseif ($list === 'delivers')
        @include('hr::pages.checklists._index-pending', [
            'rows' => $this->pendingDelivers,
            'confirm' => 'markDelivered',
            'confirmLabel' => __('hr_checklists.mark_delivered'),
            'personLabel' => __('hr_checklists.columns.deliver_to'),
            'emptyHeading' => __('hr_checklists.empty.delivers_heading'),
            'emptyBody' => __('hr_checklists.empty.delivers_body'),
            'offered' => $this->offeredDeliveries,
            'chosen' => $this->chosenDevices,
        ])

        @if ($this->offeredDeliveries !== [])
            @include('hr::pages.checklists._index-device-modal')
        @endif
    @elseif ($list === 'returns')
        @include('hr::pages.checklists._index-pending', [
            'rows' => $this->pendingReturns,
            'confirm' => 'markReceived',
            'confirmLabel' => __('hr_checklists.mark_received'),
            'personLabel' => __('hr_checklists.columns.receive_from'),
            'emptyHeading' => __('hr_checklists.empty.returns_heading'),
            'emptyBody' => __('hr_checklists.empty.returns_body'),
        ])
    @else
        @include('hr::pages.checklists._index-done', ['filtersActive' => $filtersActive])
    @endif
        {{-- Loading recipe (x-ui.skeleton): after the delay a skeleton covers the stale list, so the page never shifts. --}}
        <div class="hidden" wire:loading.delay.class.remove="hidden" wire:target="list,search,action,item,person,clearFilters,gotoPage,nextPage,previousPage">
            <x-ui.skeleton variant="row" :count="4" class="absolute inset-0 z-10 overflow-hidden rounded-xl bg-ground/90 p-4 dark:bg-surface-1/90" />
        </div>
    </div>
</x-desk.register>
