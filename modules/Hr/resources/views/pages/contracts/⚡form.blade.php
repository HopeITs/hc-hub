<?php

use Flux\Flux;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use Modules\Hr\Actions\Contracts\SaveContract;
use Modules\Hr\Livewire\Concerns\Contracts\ManagesContractForm;
use Modules\Hr\Models\Contract;
use Modules\Hr\Support\Employees\HrAccess;

new #[Layout('layouts::desk'), Title('hr_contracts.titles.form')] class extends Component {
    use ManagesContractForm;

    /**
     * Three routes share this page: create (?employee=), edit and renew.
     */
    public function mount(?Contract $contract = null): void
    {
        $user = Auth::user();
        $this->payHidden = ! HrAccess::canViewSalary($user);
        $this->submissionToken = (string) Str::uuid();
        $isRenewal = request()->routeIs('hr.contracts.renew');

        if ($contract?->exists && $isRenewal) {
            Gate::authorize('renew', $contract);
            $this->renewalSourceId = $contract->id;
            $this->fillFromRenewal($contract);

            // "Renew with edit" from the contract page carries the period picked there.
            foreach (['start' => 'start_date', 'end' => 'end_date'] as $query => $field) {
                $picked = request()->string($query)->toString();

                if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $picked) === 1 && strtotime($picked) !== false) {
                    $this->form[$field] = $picked;
                }
            }
        } elseif ($contract?->exists) {
            Gate::authorize('update', $contract);
            $this->contractId = $contract->id;
            $this->termsLocked = $contract->hasAppliedAmendments();
            $this->fillFromContract($contract);
        } else {
            Gate::authorize('create', Contract::class);
            $employeeId = request()->integer('employee') ?: null;
            $this->fillDefaults($employeeId);
        }
    }

    public function updatedFormEmployeeId(): void
    {
        unset($this->positionOptions);
    }

    public function updatedFormPositionId(): void
    {
        unset($this->weekendClauseDays);
    }

    public function updatedProgramFilter(): void
    {
        unset($this->positionOptions);
    }

    /**
     * A second submit of the same form (a double click, a retried request)
     * waits for the first and lands on what it saved instead of saving again.
     */
    public function save(): void
    {
        try {
            $savedId = Cache::lock($this->submissionKey().':lock', 30)->block(10, function (): int {
                $alreadySaved = Cache::get($this->submissionKey());

                if ($alreadySaved !== null) {
                    return (int) $alreadySaved;
                }

                $contract = $this->contractId === null ? null : Contract::query()->findOrFail($this->contractId);
                $source = $this->renewalSourceId === null ? null : Contract::query()->findOrFail($this->renewalSourceId);

                $saved = app(SaveContract::class)->handle($contract, $this->formData(), $this->tiers, Auth::user(), $source);

                Cache::put($this->submissionKey(), $saved->id, now()->addDay());

                return $saved->id;
            });
        } catch (LockTimeoutException) {
            Flux::toast(text: __('hr_contracts.toasts.save_in_progress'));

            return;
        }

        Flux::toast(variant: 'success', text: __('hr_contracts.toasts.saved'));

        $this->redirectRoute('hr.contracts.show', ['contract' => $savedId], navigate: true);
    }

    protected function submissionKey(): string
    {
        return 'hr-contract-form:'.Auth::id().':'.sha1($this->submissionToken);
    }
};
?>

@use('App\Support\BackUrl')
@use('Modules\Core\Models\Program')
@use('Modules\Hr\Enums\ContractPlace')
@use('Modules\Hr\Enums\ContractType')
@use('Modules\Hr\Support\Contracts\ContractOptions')
@use('Modules\Hr\Support\Employees\EnumLabel')

@php
    $title = match (true) {
        $renewalSourceId !== null => __('hr_contracts.form.renew_title'),
        $contractId !== null => __('hr_contracts.form.edit_title'),
        default => __('hr_contracts.form.create_title'),
    };
    $grid = 'grid gap-x-4 gap-y-3 @2xl/form:grid-cols-2 @5xl/form:grid-cols-3';
    $category = $this->category();
    $canAutoRenew = $contractId !== null
        ? auth()->user()->can('manageAutoRenew', \Modules\Hr\Models\Contract::query()->find($contractId))
        : \Modules\Hr\Support\Employees\HrAccess::is(auth()->user(), 'HR');
@endphp

<section class="@container/form flex flex-col gap-5" data-contract-form>
    <x-ui.detail-header
        :back="BackUrl::for(route('hr.contracts.index'))"
        :breadcrumbs="[
            ['label' => __('hr_contracts.titles.index'), 'url' => route('hr.contracts.index')],
            ['label' => $title],
        ]"
        :title="$title"
    />

    @if ($renewalSourceId !== null)
        <div class="flex items-start gap-2 rounded-lg border border-panel-border bg-surface-2 px-4 py-3 text-sm" data-test="renewal-banner">
            <flux:icon.arrow-path variant="micro" class="mt-0.5 size-4 shrink-0" aria-hidden="true" />
            <div class="flex flex-col gap-1">
                <p class="font-semibold">{{ __('hr_contracts.form.renewing_for', ['name' => \Modules\Hr\Models\Contract::query()->with('employee')->find($renewalSourceId)?->employee?->name ?? '—']) }}</p>
                <p class="tabular-nums">{{ __('hr_contracts.form.renewing_period', ['start' => $form['start_date'] ?? '', 'end' => $form['end_date'] ?? '']) }}</p>
            </div>
        </div>
    @endif

    <form wire:submit="save" novalidate class="flex flex-col gap-5">

        <x-ui.form-section :title="__('hr_contracts.form.identity')" :fields="['form.employee_id', 'form.position_id', 'form.contract_type_id', 'form.type', 'form.place', 'form.start_date', 'form.end_date', 'form.is_active', 'form.auto_renew', 'form.leave_carry_over']">
            <div class="{{ $grid }}">
                <x-ui.form-select wire:model.live="form.employee_id" :label="__('hr_contracts.fields.employee_id')" :placeholder="__('common.select')" employees required :disabled="$contractId !== null || $renewalSourceId !== null" />
                <x-ui.form-select wire:model.live="programFilter" :label="__('common.program')" :placeholder="__('common.all_programs')">
                    <option value="">{{ __('common.all_programs') }}</option>
                    @foreach (Program::namesById() as $programId => $programName)
                        <option value="{{ $programId }}">{{ $programName }}</option>
                    @endforeach
                </x-ui.form-select>
                <x-ui.form-select wire:model.live="form.position_id" :label="__('hr_contracts.fields.position_id')" :placeholder="__('common.select')" required>
                    @foreach ($this->positionOptions as $positionId => $positionLabel)
                        <option value="{{ $positionId }}">{{ $positionLabel }}</option>
                    @endforeach
                </x-ui.form-select>
                <x-ui.form-select wire:model.live="form.contract_type_id" :label="__('hr_contracts.fields.contract_type_id')" :placeholder="__('common.select')" required>
                    @foreach (ContractOptions::types() as $typeId => $typeName)
                        <option value="{{ $typeId }}">{{ $typeName }}</option>
                    @endforeach
                </x-ui.form-select>
                <x-ui.form-select wire:model="form.type" :label="__('hr_contracts.fields.type')" required>
                    @foreach ([ContractType::FullTime, ContractType::PartTime, ContractType::Freelance] as $kind)
                        @if (($category === 'service') === ($kind === ContractType::Freelance))
                            <option value="{{ $kind->value }}">{{ EnumLabel::of(ContractType::class, $kind->value) }}</option>
                        @endif
                    @endforeach
                </x-ui.form-select>
                <x-ui.form-select wire:model="form.place" :label="__('hr_contracts.fields.place')" required>
                    @foreach ([ContractPlace::Onsite, ContractPlace::Online] as $place)
                        <option value="{{ $place->value }}">{{ EnumLabel::of(ContractPlace::class, $place->value) }}</option>
                    @endforeach
                </x-ui.form-select>
                <x-ui.form-input wire:model.live.blur="form.start_date" :label="__('hr_contracts.fields.start_date')" type="date" required />
                <x-ui.form-input wire:model.live.blur="form.end_date" :label="__('hr_contracts.fields.end_date')" :help="__('hr_contracts.form.end_date_help')" type="date" required />
                <div class="flex flex-col justify-end gap-2">
                    <flux:checkbox wire:model="form.is_active" :label="__('hr_contracts.fields.is_active')" />
                    @if ($canAutoRenew && $category !== 'trial')
                        <flux:checkbox wire:model="form.auto_renew" :label="__('hr_contracts.fields.auto_renew')" />
                    @endif
                </div>
            </div>
            @if ($this->annualPreview)
                {{-- What create() will write; under the 2027 rules, where the figure comes from. --}}
                <div class="mt-4 rounded-lg border border-panel-border bg-surface-2 px-4 py-2.5 text-sm" data-annual-preview>
                    <div class="flex items-baseline justify-between gap-3">
                        <span class="type-label">{{ __('hr_leave.entitlement_note.heading') }}</span>
                        <span class="font-semibold tabular-nums">{{ trans_choice('hr_leave.entitlement_note.days', (int) ceil($this->annualPreview['days']), ['count' => \Modules\Hr\Support\Leave\DayFigure::format($this->annualPreview['days'])]) }}</span>
                    </div>
                    @if ($this->annualPreview['note'])
                        <p class="mt-1 text-xs text-secondary-medium dark:text-ink-muted" data-test="leave-preview-note">{{ $this->annualPreview['note'] }}</p>
                    @endif
                </div>
            @endif
            @if ($this->carryQuestion)
                @include('hr::pages.contracts._leave-carry-over', ['question' => $this->carryQuestion, 'wireModel' => 'form.leave_carry_over', 'name' => 'contract_leave_carry_over'])
            @endif
        </x-ui.form-section>

        @if ($termsLocked)
            <div class="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-panel-border bg-surface-2 px-4 py-3 text-sm" data-test="terms-locked">
                <p class="flex items-center gap-2">
                    <flux:icon.lock-closed variant="micro" class="size-4 shrink-0" aria-hidden="true" />
                    {{ __('hr_contracts.form.terms_locked') }}
                </p>
                @php
                    $lockedContract = \Modules\Hr\Models\Contract::query()->find($contractId);
                @endphp
                @if ($lockedContract?->canBeAmended())
                    @can('amend', $lockedContract)
                        <x-button variant="quiet" size="sm" icon="document-plus" :href="route('hr.contracts.amend', $contractId)" wire:navigate data-test="amend-contract">{{ __('hr_contracts.actions.amend') }}</x-button>
                    @endcan
                @endif
            </div>
        @endif

        <fieldset @disabled($termsLocked) class="flex min-w-0 flex-col gap-5">
            @include('hr::pages.contracts._form-schedule', ['grid' => $grid])

            @include('hr::pages.contracts._form-pay', ['grid' => $grid])
        </fieldset>

        <x-ui.save-bar :watch="['form', 'tiers']">
            <x-button variant="quiet" :href="BackUrl::for(route('hr.contracts.index'))" wire:navigate>{{ __('common.cancel') }}</x-button>
            <x-button type="submit" variant="primary" icon="check" target="save" data-test="save-contract">{{ __('hr_contracts.actions.save') }}</x-button>
        </x-ui.save-bar>
    </form>
</section>
