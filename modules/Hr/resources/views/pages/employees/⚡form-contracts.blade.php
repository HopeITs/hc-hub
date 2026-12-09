<?php

use Livewire\Component;
use Modules\Hr\Livewire\Concerns\Employees\ReadsEmployeeProfile;

/*
 * The Contracts history section of the employee form, as HR's read-only
 * history: every contract the employee has held, newest first, nothing to
 * edit or submit. Embedded in ⚡form.blade.php:
 *
 *     <livewire:hr::employees.form-contracts :employee-id="$employeeId" />
 *
 * Same visibility as the profile's Contracts tab (viewRecords); pay shows
 * only to HR with salary access (canViewFinancial).
 */
new class extends Component {
    use ReadsEmployeeProfile;

    public function mount(int $employeeId): void
    {
        $this->employeeId = $employeeId;

        $this->resolveAccess();
        abort_unless($this->canViewRecords, 403);
    }
};
?>

@use('Modules\Core\Models\Program')
@use('Modules\Hr\Enums\ContractStatus')
@use('Modules\Hr\Enums\Currency')
@use('Modules\Hr\Enums\SalaryPer')
@use('Modules\Hr\Support\Employees\EnumLabel')

@php
    $date = fn (?\DateTimeInterface $value): string => $value?->translatedFormat(__('formats.date')) ?? '—';
    $canOpenContracts = auth()->user()->can('contracts.view');
@endphp

<div class="flex flex-col gap-4" data-form-section="contracts">
    @if ($this->contracts->isEmpty())
        <p class="rounded-surface bg-ground p-4 text-center text-body text-ink-muted" data-test="no-contracts">{{ __('hr_employees.contracts.none') }}</p>
    @else
        @foreach ($this->contracts as $contract)
            <div class="rounded-surface border border-line bg-board p-4" wire:key="contract-history-{{ $contract->id }}" data-contract-row="{{ $contract->id }}">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div class="min-w-0">
                        <p class="text-body font-bold text-ink" dir="auto">{{ $contract->position?->title ?? '—' }}</p>
                        <p class="hr-hint !mt-0" dir="auto">{{ $contract->position ? Program::nameOf($contract->position->program_id) : '' }}</p>
                    </div>
                    <x-hr::contracts.status-badge :status="ContractStatus::for($contract)" :label="ContractStatus::labelFor($contract)" />
                </div>

                <dl class="mt-3 grid gap-x-6 gap-y-3 md:grid-cols-3">
                    <div>
                        <dt class="hr-label">{{ __('hr_employees.contracts.type') }}</dt>
                        <dd class="text-body text-ink">{{ $contract->contractType?->name ?? '—' }}</dd>
                    </div>
                    <div>
                        <dt class="hr-label">{{ __('hr_employees.contracts.period') }}</dt>
                        <dd class="text-body text-ink">
                            <bdi>{{ $date($contract->start_date) }} – {{ $date($contract->end_date) }}</bdi>
                            @if ($contract->terminated_at !== null)
                                <span class="block text-small text-status-critical">{{ __('hr_employees.contracts.terminated_on', ['date' => $date($contract->terminated_at)]) }}</span>
                            @endif
                        </dd>
                    </div>
                    @if ($canViewFinancial)
                        <div>
                            <dt class="hr-label">{{ __('hr_employees.contracts.pay') }}</dt>
                            <dd class="text-body tabular-nums text-ink">
                                @if (filled($contract->salary))
                                    <span dir="ltr">{{ number_format((float) $contract->salary) }} {{ EnumLabel::of(Currency::class, $contract->currency, '') }}</span>
                                    <span class="block text-small text-ink-muted">{{ __('hr_employees.contracts.per', ['unit' => EnumLabel::of(SalaryPer::class, $contract->salary_per, '')]) }}</span>
                                @else
                                    —
                                @endif
                            </dd>
                        </div>
                    @endif
                </dl>

                @if ($canOpenContracts)
                    <div class="mt-3 flex justify-end">
                        <x-hr::button variant="quiet" :href="route('hr.contracts.show', $contract->id)" wire:navigate>{{ __('common.view_name', ['name' => $contract->position?->title ?? '']) }}</x-hr::button>
                    </div>
                @endif
            </div>
        @endforeach
    @endif
</div>
