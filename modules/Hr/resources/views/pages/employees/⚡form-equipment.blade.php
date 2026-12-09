<?php

use Flux\Flux;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Modules\Hr\Actions\Checklists\DeleteChecklist;
use Modules\Hr\Actions\Checklists\DeleteEmployeeItem;
use Modules\Hr\Actions\Checklists\SaveEmployeeChecklist;
use Modules\Hr\Actions\Checklists\SaveEmployeeItem;
use Modules\Hr\Models\Checklist;
use Modules\Hr\Models\Employee;
use Modules\Hr\Models\EmployeeItem;
use Modules\Hr\Support\Checklists\ChecklistPeople;
use Modules\Hr\Support\Checklists\EmployeeChecklistRows;

/*
 * The Checklist and Custody items sections of the employee form, laid out as
 * HR's checklist and items tabs. One component, two views by `kind`:
 *
 *     <livewire:hr::employees.form-equipment :employee-id="$employeeId" kind="checklist" />
 *     <livewire:hr::employees.form-equipment :employee-id="$employeeId" kind="items" />
 *
 * checklist: the equipment rows (tick, who hands it over, who takes it back),
 * saved through SaveEmployeeChecklist exactly like the profile's Equipment
 * tab, so issue / receive / return keep working. A row that came back can be
 * closed. items: what the employee holds (read only, from the same
 * checklist) and their personal items (brand, model, serial) as rows.
 * Only someone who may edit the employee (ChecklistPolicy::manage) can mount
 * it; every write goes through a Checklists action that checks again.
 */
new class extends Component {
    #[Locked]
    public int $employeeId;

    #[Locked]
    public string $kind = 'checklist';

    /** @var list<array<string, mixed>> */
    public array $rows = [];

    /** @var list<array{id: int|null, item: string, brand: string, model: string, serial_number: string, status: string, notes: string}> */
    public array $itemRows = [];

    public function mount(int $employeeId, string $kind = 'checklist'): void
    {
        abort_unless(in_array($kind, ['checklist', 'items'], true), 404);

        $this->employeeId = $employeeId;
        $this->kind = $kind;

        Gate::authorize('manage', [Checklist::class, $this->employee()]);

        $this->loadRows();
    }

    private function employee(): Employee
    {
        return Employee::query()->whereKey($this->employeeId)->firstOrFail(['id', 'city_id', 'created_at']);
    }

    private function loadRows(): void
    {
        if ($this->kind === 'checklist') {
            $this->rows = EmployeeChecklistRows::for($this->employee());

            return;
        }

        $this->itemRows = $this->personalItems()->map(fn (EmployeeItem $item): array => $this->itemRow($item))->values()->all();
    }

    /**
     * @return Collection<int, Employee>
     */
    #[Computed]
    public function deliverers(): Collection
    {
        return ChecklistPeople::deliverers($this->employee(), auth()->user()?->employee_id);
    }

    /**
     * What the employee was handed, as the checklist records it.
     *
     * @return Collection<int, Checklist>
     */
    #[Computed]
    public function custody(): Collection
    {
        return Checklist::query()
            ->where('employee_id', $this->employeeId)
            ->with('item:id,name')
            ->orderBy('id')
            ->get(['id', 'item_id', 'delivered_status', 'returned_status', 'delivered_at', 'notes']);
    }

    /**
     * @return Collection<int, EmployeeItem>
     */
    private function personalItems(): Collection
    {
        return EmployeeItem::query()
            ->where('employee_id', $this->employeeId)
            ->orderBy('id')
            ->get(['id', 'item', 'brand', 'model', 'serial_number', 'status', 'notes']);
    }

    public function saveChecklist(): void
    {
        abort_unless($this->kind === 'checklist', 404);

        $this->resetValidation();

        $notified = app(SaveEmployeeChecklist::class)->handle($this->employee(), array_map(fn (array $row): array => [
            'item_id' => $row['item_id'] ?? null,
            'is_selected' => (bool) ($row['is_selected'] ?? false),
            'delivered_id' => ($row['delivered_id'] ?? '') === '' ? null : $row['delivered_id'],
            'receiver_id' => ($row['receiver_id'] ?? '') === '' ? null : $row['receiver_id'],
        ], $this->rows));

        $this->resetValidation();
        $this->loadRows();
        $this->dispatch('hr-checklist-counts-changed');

        Flux::toast(variant: 'success', text: $notified > 0
            ? trans_choice('hr_checklists.employee.saved_and_notified', $notified, ['count' => $notified])
            : __('hr_checklists.employee.saved'));
    }

    /** A row that came back: remove its record, so it can be handed out again. */
    public function closeCycle(int $checklistId): void
    {
        abort_unless($this->kind === 'checklist', 404);

        $row = collect($this->rows)->first(fn (array $row): bool => (int) ($row['checklist_id'] ?? 0) === $checklistId && ($row['is_returned'] ?? false));

        if ($row === null) {
            return;
        }

        app(DeleteChecklist::class)->handle($this->employee(), $checklistId);

        $this->loadRows();

        Flux::toast(variant: 'success', text: __('hr_checklists.employee.cycle_closed'));
    }

    public function addItem(): void
    {
        abort_unless($this->kind === 'items', 404);
        Gate::authorize('manage', [EmployeeItem::class, $this->employee()]);

        $this->itemRows[] = $this->itemRow(null);
    }

    public function removeItem(int $index): void
    {
        abort_unless($this->kind === 'items', 404);

        $row = $this->itemRows[$index] ?? null;

        if ($row === null) {
            return;
        }

        if (filled($row['id'])) {
            app(DeleteEmployeeItem::class)->handle($this->employee(), (int) $row['id']);

            Flux::toast(variant: 'success', text: __('hr_checklists.employee.item_deleted'));
        }

        unset($this->itemRows[$index]);
        $this->itemRows = array_values($this->itemRows);
        $this->resetValidation();
    }

    public function saveItems(): void
    {
        abort_unless($this->kind === 'items', 404);

        $employee = $this->employee();

        DB::transaction(function () use ($employee): void {
            foreach ($this->itemRows as $index => $row) {
                try {
                    app(SaveEmployeeItem::class)->handle($employee, filled($row['id']) ? (int) $row['id'] : null, [
                        'item' => $row['item'],
                        'brand' => $row['brand'],
                        'model' => $row['model'],
                        'serial_number' => $row['serial_number'],
                        'status' => $row['status'],
                        'notes' => $row['notes'],
                    ]);
                } catch (ValidationException $exception) {
                    throw ValidationException::withMessages(
                        collect($exception->errors())->mapWithKeys(fn (array $messages, string $key): array => ['itemRows.'.$index.'.'.$key => $messages])->all(),
                    );
                }
            }
        });

        $this->resetValidation();
        $this->loadRows();

        Flux::toast(variant: 'success', text: __('hr_checklists.employee.item_saved'));
    }

    /**
     * @return array{id: int|null, item: string, brand: string, model: string, serial_number: string, status: string, notes: string}
     */
    private function itemRow(?EmployeeItem $item): array
    {
        return [
            'id' => $item?->id,
            'item' => (string) $item?->item,
            'brand' => (string) $item?->brand,
            'model' => (string) $item?->model,
            'serial_number' => (string) $item?->serial_number,
            'status' => (string) $item?->status,
            'notes' => (string) $item?->notes,
        ];
    }
};
?>

<div class="flex flex-col gap-6" data-form-section="{{ $kind }}" x-on:keydown.enter="$event.target.matches('input') && $event.preventDefault()">
    @if ($kind === 'checklist')
        @php
            $deliverers = $this->deliverers;
        @endphp

        @if ($rows === [])
            <div data-test="no-checklist-items">
                <p class="text-body font-semibold text-ink">{{ __('hr_checklists.employee.no_items_heading') }}</p>
                <p class="hr-hint">{{ __('hr_checklists.employee.no_items_body') }}</p>
            </div>
        @else
            <div class="flex flex-col">
                @foreach ($rows as $index => $row)
                    @php
                        $isDelivered = ($row['delivered_status'] ?? null) === 'delivered';
                        $isReturned = (bool) ($row['is_returned'] ?? false);
                        $selected = (bool) ($row['is_selected'] ?? false);
                    @endphp
                    <div wire:key="checklist-row-{{ $row['item_id'] }}" class="grid grid-cols-1 items-start gap-x-6 gap-y-3 border-b border-line py-4 first:pt-0 last:border-b-0 md:grid-cols-3" data-checklist-row="{{ $row['item_id'] }}">
                        <div class="flex min-h-11 flex-wrap items-center gap-x-3 gap-y-1">
                            <x-hr::field.check wire:model.live="rows.{{ $index }}.is_selected" :label="$row['item_name']" />
                            @if ($row['checklist_id'] !== null)
                                <x-hr::checklists.status :delivered="$isReturned ? 'delivered' : $row['delivered_status']" :returned="$isReturned ? 'received' : $row['returned_status']" />
                            @endif
                            @if ($isReturned)
                                <x-hr::button variant="quiet" class="!min-h-9 !px-3" wire:click="closeCycle({{ (int) $row['checklist_id'] }})" wire:confirm="{{ __('hr_checklists.employee.close_message') }}" data-test="close-cycle">{{ __('hr_checklists.employee.close_cycle') }}</x-hr::button>
                            @endif
                        </div>

                        <x-hr::field.select wire:model="rows.{{ $index }}.delivered_id" wire:key="deliverer-{{ $row['item_id'] }}-{{ $selected ? 'on' : 'off' }}" :label="__('hr_checklists.employee.deliver_by')" :placeholder="__('hr_checklists.employee.deliver_by_choose')" :disabled="! $selected">
                            @foreach ($deliverers as $deliverer)
                                <option value="{{ $deliverer->id }}">{{ $deliverer->name }}</option>
                            @endforeach
                        </x-hr::field.select>

                        @if ($isDelivered && ! $isReturned)
                            <x-hr::field.select wire:model="rows.{{ $index }}.receiver_id" wire:key="receiver-{{ $row['item_id'] }}-{{ $selected ? 'on' : 'off' }}" :label="__('hr_checklists.employee.receive_by')" :placeholder="__('hr_checklists.employee.no_return_yet')" :hint="__('hr_checklists.employee.receive_help')" :disabled="! $selected">
                                @foreach ($deliverers as $receiver)
                                    <option value="{{ $receiver->id }}">{{ $receiver->name }}</option>
                                @endforeach
                            </x-hr::field.select>
                        @endif
                    </div>
                @endforeach
            </div>

            <div class="flex justify-end border-t border-line pt-4">
                <x-hr::button variant="primary" wire:click="saveChecklist" data-test="save-employee-checklist">{{ __('hr_checklists.employee.save_checklist') }}</x-hr::button>
            </div>
        @endif
    @else
        <div class="hr-section">
            <x-hr::field.heading>{{ __('hr_employees.form.sections.items') }}</x-hr::field.heading>
            @if ($this->custody->isEmpty())
                <p class="hr-hint" data-test="no-custody">{{ __('hr_employees.form_tabs.equipment.custody_none') }}</p>
            @else
                <div class="overflow-x-auto rounded-surface border border-line">
                    <table class="min-w-full divide-y divide-line">
                        <thead class="bg-ground">
                            <tr>
                                @foreach (['item', 'notes', 'status', 'delivered_at'] as $column)
                                    <th scope="col" class="px-4 py-3 text-start text-small font-medium uppercase tracking-wider text-ink-muted">{{ __('hr_checklists.columns.'.$column) }}</th>
                                @endforeach
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-line">
                            @foreach ($this->custody as $entry)
                                <tr wire:key="custody-{{ $entry->id }}" data-custody-row="{{ $entry->id }}">
                                    <td class="px-4 py-3 text-body text-ink" dir="auto">{{ $entry->item?->name ?? '—' }}</td>
                                    <td class="px-4 py-3 text-body text-ink-muted" dir="auto">{{ filled($entry->notes) ? $entry->notes : '—' }}</td>
                                    <td class="px-4 py-3 text-body"><x-hr::checklists.status :delivered="$entry->delivered_status" :returned="$entry->returned_status" /></td>
                                    <td class="px-4 py-3 text-body text-ink-muted"><bdi>{{ $entry->delivered_status === 'delivered' && $entry->delivered_at ? $entry->delivered_at->translatedFormat(__('formats.date')) : '—' }}</bdi></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>

        <x-hr::field.heading>{{ __('hr_checklists.employee.items_title') }}</x-hr::field.heading>

        @foreach ($itemRows as $index => $row)
            <div class="hr-section md:grid-cols-3" wire:key="item-row-{{ $row['id'] ?? 'new-'.$index }}" data-item-row="{{ $index }}">
                <div class="flex justify-end md:col-span-3">
                    <x-hr::button variant="quiet" wire:click="removeItem({{ $index }})" @if (filled($row['id'])) wire:confirm="{{ __('hr_checklists.employee.delete_item_message') }}" @endif data-test="remove-item">{{ __('common.delete') }}</x-hr::button>
                </div>
                <x-hr::field.input wire:model="itemRows.{{ $index }}.item" :label="__('hr_checklists.columns.item')" maxlength="255" required />
                <x-hr::field.input wire:model="itemRows.{{ $index }}.brand" :label="__('hr_checklists.employee.brand')" maxlength="255" />
                <x-hr::field.input wire:model="itemRows.{{ $index }}.model" :label="__('hr_checklists.employee.model')" maxlength="255" />
                <x-hr::field.input wire:model="itemRows.{{ $index }}.serial_number" :label="__('hr_checklists.employee.serial_number')" maxlength="255" dir="ltr" />
                <x-hr::field.input wire:model="itemRows.{{ $index }}.status" :label="__('hr_checklists.employee.condition')" maxlength="255" />
                <div class="md:col-span-3">
                    <x-hr::field.label :for="'item-notes-'.$index">{{ __('hr_checklists.columns.notes') }}</x-hr::field.label>
                    <textarea id="item-notes-{{ $index }}" wire:model="itemRows.{{ $index }}.notes" rows="2" maxlength="2000" class="hr-field" aria-invalid="{{ $errors->has('itemRows.'.$index.'.notes') ? 'true' : 'false' }}"></textarea>
                    <x-hr::field.error name="itemRows.{{ $index }}.notes" />
                </div>
            </div>
        @endforeach

        @if ($itemRows === [])
            <p class="hr-hint" data-test="no-personal-items">{{ __('hr_checklists.employee.no_personal_items') }}</p>
        @endif

        <div class="flex justify-center">
            <x-hr::button variant="secondary" wire:click="addItem" data-test="add-employee-item">+ {{ __('hr_checklists.employee.add_item') }}</x-hr::button>
        </div>

        <div class="flex justify-end border-t border-line pt-4">
            <x-hr::button variant="primary" wire:click="saveItems" data-test="save-employee-items">{{ __('hr_employees.form_tabs.equipment.save_items') }}</x-hr::button>
        </div>
    @endif
</div>
