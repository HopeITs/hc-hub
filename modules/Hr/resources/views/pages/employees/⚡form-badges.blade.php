<?php

use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Component;
use Modules\Hr\Actions\Employees\SaveBadge;
use Modules\Hr\Enums\BadgeSubtype;
use Modules\Hr\Enums\BadgeType;
use Modules\Hr\Livewire\Concerns\Employees\ReadsEmployeeProfile;
use Modules\Hr\Models\Badge;
use Modules\Hr\Support\Employees\HrAccess;

/*
 * The Badges section of the employee form, laid out as HR's badges tab: one
 * block per badge (warning, reward or salary increase) with add / remove
 * buttons and a single save. Embedded in ⚡form.blade.php:
 *
 *     <livewire:hr::employees.form-badges :employee-id="$employeeId" />
 *
 * Reads and writes through the hub's own rules: ReadsEmployeeProfile decides
 * who sees badges (viewProfileBadges; the owner without badges.view reads
 * their own, without pay or notes), SaveBadge checks badges.create and the
 * kind-specific details, badges.delete guards removal.
 */
new class extends Component {
    use ReadsEmployeeProfile;

    /** The SaveBadge error keys, as the row field each one sits under. */
    private const FIELDS = [
        'badgeSubtype' => 'subtype',
        'badgeAmount' => 'amount',
        'badgeCurrency' => 'currency',
        'badgeNewPosition' => 'new_position',
        'badgeLeaveUnit' => 'leave_unit',
        'badgeReason' => 'reason',
    ];

    /** @var list<array<string, mixed>> */
    public array $rows = [];

    public function mount(int $employeeId): void
    {
        $this->employeeId = $employeeId;

        $this->resolveAccess();
        abort_unless($this->canViewBadges, 403);

        $this->loadRows();
    }

    /** Whether this viewer records and changes badges (never the owner's read-only view). */
    public function mayEdit(): bool
    {
        return ! $this->ownBadgesOnly && Gate::allows('create', [Badge::class, $this->employee]);
    }

    public function mayDelete(): bool
    {
        return $this->mayEdit() && Auth::user()->can('badges.delete');
    }

    public function addBadge(): void
    {
        abort_unless($this->mayEdit(), 403);

        $this->rows[] = $this->rowFor(null);
    }

    public function removeBadge(int $index): void
    {
        abort_unless($this->mayEdit(), 403);

        $row = $this->rows[$index] ?? null;

        if ($row === null) {
            return;
        }

        if (filled($row['id'] ?? null)) {
            $badge = $this->employee->badges()->findOrFail((int) $row['id']);
            Gate::authorize('delete', $badge);
            app(SaveBadge::class)->delete($badge);

            Flux::toast(variant: 'success', text: __('hr_employees.toasts.badge_deleted'));
        }

        unset($this->rows[$index]);
        $this->rows = array_values($this->rows);
        $this->resetValidation();
        unset($this->badges);
    }

    /** A new type starts with no kind and none of the kind's details; a new kind drops the old kind's. */
    public function updatedRows(mixed $value, string $key): void
    {
        [$index, $field] = array_pad(explode('.', $key, 2), 2, null);

        if (! isset($this->rows[$index])) {
            return;
        }

        $details = ['amount', 'new_position', 'leave_unit'];

        if ($field === 'type') {
            $details[] = 'subtype';
        } elseif ($field !== 'subtype') {
            return;
        }

        foreach ($details as $detail) {
            $this->rows[$index][$detail] = '';
        }
    }

    public function save(): void
    {
        abort_unless($this->mayEdit(), 403);

        $this->validate([
            'rows.*.type' => ['required', Rule::in([BadgeType::Warning->value, BadgeType::Reward->value, BadgeType::Salary_Increase->value])],
            'rows.*.subtype' => ['nullable', 'string', Rule::enum(BadgeSubtype::class)],
            'rows.*.currency' => ['nullable', 'integer', 'in:0,1,2,3'],
            'rows.*.date' => ['required', 'date'],
            'rows.*.reason' => ['nullable', 'string', 'max:5000'],
            'rows.*.amount' => ['nullable', 'numeric', 'min:0'],
            'rows.*.new_position' => ['nullable', 'string', 'max:255'],
            'rows.*.leave_unit' => ['nullable', 'string', 'in:hour,day'],
            'rows.*.current_salary' => ['nullable', 'numeric', 'min:0'],
            'rows.*.new_salary' => ['nullable', 'numeric', 'min:0'],
            'rows.*.notes' => ['nullable', 'string', 'max:5000'],
        ], [], [
            'rows.*.type' => __('common.type'),
            'rows.*.subtype' => __('hr_employees.badges.kind'),
            'rows.*.date' => __('hr_employees.badges.date'),
            'rows.*.reason' => __('hr_employees.badges.reason'),
            'rows.*.amount' => __('hr_employees.badges.amount'),
            'rows.*.new_position' => __('hr_employees.badges.new_position'),
            'rows.*.leave_unit' => __('hr_employees.badges.leave_unit'),
            'rows.*.current_salary' => __('hr_employees.badges.current_salary'),
            'rows.*.new_salary' => __('hr_employees.badges.new_salary'),
            'rows.*.notes' => __('common.notes'),
        ]);

        $blank = fn (mixed $value): ?string => ($value === null || $value === '') ? null : (string) $value;

        DB::transaction(function () use ($blank): void {
            foreach ($this->rows as $index => $row) {
                try {
                    app(SaveBadge::class)->handle($this->employee, filled($row['id'] ?? null) ? (int) $row['id'] : null, [
                        'type' => (int) $row['type'],
                        'subtype' => $blank($row['subtype'] ?? null),
                        'currency' => $blank($row['currency'] ?? null),
                        'date' => $row['date'],
                        'reason' => $blank($row['reason'] ?? null),
                        'amount' => $blank($row['amount'] ?? null),
                        'new_position' => $blank($row['new_position'] ?? null),
                        'leave_unit' => $blank($row['leave_unit'] ?? null),
                        'current_salary' => $blank($row['current_salary'] ?? null),
                        'new_salary' => $blank($row['new_salary'] ?? null),
                        'notes' => $blank($row['notes'] ?? null),
                    ]);
                } catch (ValidationException $exception) {
                    throw ValidationException::withMessages(
                        collect($exception->errors())->mapWithKeys(fn (array $messages, string $key): array => ['rows.'.$index.'.'.(self::FIELDS[$key] ?? $key) => $messages])->all(),
                    );
                }
            }
        });

        unset($this->badges);
        $this->loadRows();

        Flux::toast(variant: 'success', text: __('hr_employees.toasts.badge_saved'));
    }

    private function loadRows(): void
    {
        $this->rows = $this->mayEdit()
            ? $this->badges->map(fn (Badge $badge): array => $this->rowFor($badge))->values()->all()
            : [];
    }

    /**
     * @return array<string, mixed>
     */
    private function rowFor(?Badge $badge): array
    {
        if ($badge === null) {
            return ['id' => null, 'type' => '', 'subtype' => '', 'date' => now()->toDateString(), 'reason' => '', 'amount' => '', 'currency' => '1', 'new_position' => '', 'leave_unit' => '', 'current_salary' => '', 'new_salary' => '', 'notes' => ''];
        }

        $showsPay = HrAccess::canViewSalary(Auth::user());

        return [
            'id' => $badge->id,
            'type' => (string) $badge->type,
            'subtype' => (string) $badge->subtype,
            'date' => $badge->date?->format('Y-m-d') ?? '',
            'reason' => (string) $badge->reason,
            'amount' => $badge->amount === null ? '' : (string) (BadgeSubtype::isLeave($badge->subtype) ? (int) $badge->amount : $badge->amount),
            'currency' => (string) ($badge->currency ?? '1'),
            'new_position' => (string) $badge->new_position,
            'leave_unit' => (string) $badge->leave_unit,
            'current_salary' => $showsPay ? (string) $badge->current_salary : '',
            'new_salary' => $showsPay ? (string) $badge->new_salary : '',
            'notes' => (string) $badge->notes,
        ];
    }
};
?>

<div class="flex flex-col gap-6" data-form-section="badges" x-on:keydown.enter="$event.target.matches('input') && $event.preventDefault()">
    @if (! $this->mayEdit())
        {{-- Read only: the owner without badges.view sees their own rewards and warnings without pay or notes; a reader without badges.create sees every badge. --}}
        @forelse ($this->badges as $badge)
            <x-hr::employees.badge-summary :badge="$badge" :owner-view="$ownBadgesOnly" :show-pay="$canViewFinancial" wire:key="own-badge-{{ $badge->id }}" />
        @empty
            <p class="hr-hint">{{ __('hr_employees.badges.none') }}</p>
        @endforelse
    @else
        @foreach ($rows as $index => $row)
            @php
                $type = (int) ($row['type'] ?: BadgeType::Unknown->value);
                $subtype = $row['subtype'] ?: null;
                $leaveUnit = $row['leave_unit'] ?: null;
                $showsKind = in_array($type, [BadgeType::Warning->value, BadgeType::Reward->value], true);
                $leaveAmountLabel = match ($leaveUnit) {
                    'hour' => __('hr_employees.badges.unit_hour'),
                    'day' => __('hr_employees.badges.unit_day'),
                    default => __('hr_employees.badges.leave_quantity'),
                };
            @endphp
            <div class="hr-section md:grid-cols-3" wire:key="badge-row-{{ $row['id'] ?? 'new-'.$index }}" data-badge-row="{{ $index }}">
                <div class="flex items-center justify-between gap-3 md:col-span-3">
                    <x-hr::field.heading class="!mb-0">{{ __('hr_employees.form_tabs.equipment.badge_number', ['number' => $index + 1]) }}</x-hr::field.heading>
                    @if (blank($row['id'] ?? null) || $this->mayDelete())
                        <x-hr::button variant="quiet" wire:click="removeBadge({{ $index }})" @if (filled($row['id'] ?? null)) wire:confirm="{{ __('hr_employees.form_tabs.equipment.confirm_remove') }}" @endif data-test="remove-badge">{{ __('common.delete') }}</x-hr::button>
                    @endif
                </div>

                <x-hr::field.select wire:model.live="rows.{{ $index }}.type" :label="__('common.type')" :placeholder="__('common.select')" required>
                    @foreach ([BadgeType::Warning, BadgeType::Reward, BadgeType::Salary_Increase] as $case)
                        <option value="{{ $case->value }}">{{ BadgeType::getLocalizedName($case->value) }}</option>
                    @endforeach
                </x-hr::field.select>

                <x-hr::field.input wire:model="rows.{{ $index }}.date" :label="__('hr_employees.badges.date')" type="date" required />

                @if ($showsKind)
                    <x-hr::field.select wire:model.live="rows.{{ $index }}.subtype" :label="BadgeSubtype::selectorLabelForType($type)" :placeholder="__('common.select')" required wire:key="badge-kind-{{ $index }}-{{ $type }}">
                        @foreach (BadgeSubtype::optionsForType($type) as $value => $label)
                            <option value="{{ $value }}">{{ $label }}</option>
                        @endforeach
                    </x-hr::field.select>
                @endif

                @if ($showsKind && BadgeSubtype::isFinancial($subtype))
                    <x-hr::field.input wire:model="rows.{{ $index }}.amount" :label="__('hr_employees.badges.amount')" type="number" step="0.01" min="0" required />
                    <x-hr::field.select wire:model="rows.{{ $index }}.currency" :label="__('common.currency')" :placeholder="__('common.select')" required>
                        @foreach ([\Modules\Hr\Enums\Currency::SYP, \Modules\Hr\Enums\Currency::USD, \Modules\Hr\Enums\Currency::EUR] as $currency)
                            <option value="{{ $currency->value }}">{{ \Modules\Hr\Enums\Currency::getLocalizedName($currency->value)[app()->getLocale()] ?? $currency->name }}</option>
                        @endforeach
                    </x-hr::field.select>
                @endif

                @if ($showsKind && BadgeSubtype::isPromotion($subtype))
                    <x-hr::field.input wire:model="rows.{{ $index }}.new_position" :label="__('hr_employees.badges.new_position')" maxlength="255" required />
                @endif

                @if ($showsKind && BadgeSubtype::isLeave($subtype))
                    <fieldset wire:key="badge-leave-unit-{{ $index }}-{{ $subtype }}">
                        <legend class="hr-label">{{ __('hr_employees.badges.leave_unit') }}<span class="ms-1 text-status-critical" aria-hidden="true">*</span><span class="sr-only">({{ __('common.required') }})</span></legend>
                        <div class="flex flex-wrap gap-x-6">
                            @foreach (['hour' => 'unit_hour', 'day' => 'unit_day'] as $unit => $labelKey)
                                <label class="inline-flex min-h-11 cursor-pointer items-center gap-2 text-body font-medium text-ink">
                                    <input type="radio" wire:model.live="rows.{{ $index }}.leave_unit" value="{{ $unit }}" class="hr-check rounded-full">
                                    {{ __('hr_employees.badges.'.$labelKey) }}
                                </label>
                            @endforeach
                        </div>
                        <x-hr::field.error name="rows.{{ $index }}.leave_unit" />
                    </fieldset>
                    @if (in_array($leaveUnit, ['hour', 'day'], true))
                        <x-hr::field.input wire:model="rows.{{ $index }}.amount" :label="$leaveAmountLabel" type="number" step="1" min="1" required wire:key="badge-leave-amount-{{ $index }}-{{ $leaveUnit }}" />
                    @endif
                @endif

                @if ($type === BadgeType::Salary_Increase->value)
                    @if (! $canViewFinancial)
                        <div class="rounded-control border border-line-soft bg-soft px-4 py-3 md:col-span-3" data-test="salary-hidden">
                            <p class="text-body font-semibold text-ink">{{ __('hr_employees.form_tabs.equipment.salary_hidden_title') }}</p>
                            <p class="mt-1 text-small text-ink-muted">{{ __('hr_employees.form_tabs.equipment.salary_hidden_body') }}</p>
                        </div>
                    @else
                        <x-hr::field.input wire:model="rows.{{ $index }}.current_salary" :label="__('hr_employees.badges.current_salary')" type="number" step="0.01" min="0" />
                        <x-hr::field.input wire:model="rows.{{ $index }}.new_salary" :label="__('hr_employees.badges.new_salary')" type="number" step="0.01" min="0" />
                        <x-hr::field.select wire:model="rows.{{ $index }}.currency" :label="__('common.currency')">
                            <option value="0">{{ __('hr_employees.form_tabs.equipment.currency_unknown') }}</option>
                            @foreach ([\Modules\Hr\Enums\Currency::SYP, \Modules\Hr\Enums\Currency::USD, \Modules\Hr\Enums\Currency::EUR] as $currency)
                                <option value="{{ $currency->value }}">{{ \Modules\Hr\Enums\Currency::getLocalizedName($currency->value)[app()->getLocale()] ?? $currency->name }}</option>
                            @endforeach
                        </x-hr::field.select>
                    @endif
                @endif

                <div class="md:col-span-3">
                    <x-hr::field.label :for="'badge-reason-'.$index" :required="$subtype === BadgeSubtype::WarningLeaveDeduction->value">{{ __('hr_employees.badges.reason') }}</x-hr::field.label>
                    <textarea id="badge-reason-{{ $index }}" wire:model="rows.{{ $index }}.reason" rows="1" class="hr-field" aria-invalid="{{ $errors->has('rows.'.$index.'.reason') ? 'true' : 'false' }}"></textarea>
                    <x-hr::field.error name="rows.{{ $index }}.reason" />
                </div>

                <div class="md:col-span-3">
                    <x-hr::field.label :for="'badge-notes-'.$index">{{ __('common.notes') }}</x-hr::field.label>
                    <textarea id="badge-notes-{{ $index }}" wire:model="rows.{{ $index }}.notes" rows="3" class="hr-field" aria-invalid="{{ $errors->has('rows.'.$index.'.notes') ? 'true' : 'false' }}"></textarea>
                    <x-hr::field.error name="rows.{{ $index }}.notes" />
                </div>
            </div>
        @endforeach

        @if ($rows === [])
            <p class="hr-hint" data-test="no-badges">{{ __('hr_employees.badges.none') }}</p>
        @endif

        <div class="flex justify-center">
            <x-hr::button variant="secondary" wire:click="addBadge" data-test="add-badge">+ {{ __('hr_employees.form_tabs.equipment.add_badge') }}</x-hr::button>
        </div>

        <div class="flex justify-end border-t border-line pt-4">
            <x-hr::button variant="primary" wire:click="save" data-test="save-badges">{{ __('hr_employees.form_tabs.equipment.save_badges') }}</x-hr::button>
        </div>
    @endif
</div>
