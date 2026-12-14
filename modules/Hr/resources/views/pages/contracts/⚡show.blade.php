<?php

use Flux\Flux;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Modules\Hr\Actions\Contracts\DeleteContract;
use Modules\Hr\Actions\Contracts\SaveContract;
use Modules\Hr\Actions\Contracts\TerminateContract;
use Modules\Hr\Actions\Contracts\ToggleAutoRenew;
use Modules\Hr\Models\Contract;
use Modules\Hr\Support\Employees\HrAccess;
use Modules\Hr\Support\Leave\CarryOverChoice;

new #[Layout('layouts::desk'), Title('hr_contracts.titles.show')] class extends Component {
    #[Locked]
    public int $contractId;

    #[Locked]
    public bool $canViewPay = false;

    public bool $showTerminateModal = false;

    public bool $showDeleteModal = false;

    /** @var array{terminated_at: string, termination_reason_id: string, reason_of_termination: string, leave_notice_at: string} */
    public array $termination = ['terminated_at' => '', 'termination_reason_id' => '', 'reason_of_termination' => '', 'leave_notice_at' => ''];

    public bool $showRenewModal = false;

    /** @var array{start_date: string, end_date: string} */
    public array $renewal = ['start_date' => '', 'end_date' => '', 'leave_carry_over' => ''];

    /** One per opening of the renew modal, so a double click renews once. */
    #[Locked]
    public string $renewToken = '';

    public function mount(Contract $contract): void
    {
        Gate::authorize('view', $contract);

        $this->contractId = $contract->id;
        $this->canViewPay = HrAccess::canViewSalary(Auth::user());
    }

    #[Computed]
    public function contract(): Contract
    {
        $columns = ['id', 'employee_id', 'position_id', 'contract_type_id', 'type', 'place', 'start_date', 'end_date', 'terminated_at',
            'termination_reason_id', 'reason_of_termination', 'leave_notice_at', 'is_active', 'auto_renew', 'weekly_hours', 'schedule_mode',
            'work_hours_from', 'work_hours_to', 'work_hours_2_from', 'work_hours_2_to', 'work_day_from', 'work_day_to', 'work_weekdays',
            'flex_days_per_week', 'flex_hours_per_week', 'flex_hours_per_month', 'flex_varies_by_requirements',
            'flex_coordinated_with_manager', 'flex_custom_en', 'flex_custom_ar', 'created_at', 'updated_at'];

        if ($this->canViewPay) {
            $columns = [...$columns, 'pay_mode', 'currency', 'salary', 'salary_per', 'session_duration'];
        }

        return Contract::query()
            ->select($columns)
            ->with([
                'employee:id,first_name_en,last_name_en,first_name_ar,last_name_ar,username,city_id',
                'position:id,title_en,title_ar,program_id,center_id,department_id',
                'probationReview',
            ])
            ->when($this->canViewPay, fn ($query) => $query->with(['payTiers' => fn ($tiers) => $tiers->select(['id', 'contract_id', 'condition_en', 'condition_ar', 'amount', 'sort_order'])->orderBy('sort_order')]))
            ->findOrFail($this->contractId);
    }

    public function toggleAutoRenew(): void
    {
        $contract = $this->contract;

        app(ToggleAutoRenew::class)->handle($contract, ! $contract->auto_renew, Auth::user());

        unset($this->contract);
        Flux::toast(variant: 'success', text: __('hr_contracts.toasts.auto_renew_changed'));
    }

    public function openTerminate(): void
    {
        Gate::authorize('update', $this->contract);

        $this->resetValidation();
        $this->termination = ['terminated_at' => today()->toDateString(), 'termination_reason_id' => '', 'reason_of_termination' => '', 'leave_notice_at' => ''];
        $this->showTerminateModal = true;
    }

    public function closeTerminate(): void
    {
        $this->showTerminateModal = false;
    }

    public function terminate(): void
    {
        try {
            app(TerminateContract::class)->handle(Contract::query()->findOrFail($this->contractId), $this->termination, Auth::user());
        } catch (\Illuminate\Validation\ValidationException $exception) {
            throw \Illuminate\Validation\ValidationException::withMessages(
                collect($exception->errors())->mapWithKeys(fn (array $messages, string $key): array => ['termination.'.$key => $messages])->all()
            );
        }

        $this->showTerminateModal = false;
        unset($this->contract);
        Flux::toast(variant: 'success', text: __('hr_contracts.toasts.terminated'));
    }

    public function openRenew(): void
    {
        $contract = Contract::query()->findOrFail($this->contractId);
        Gate::authorize('renew', $contract);

        [$start, $end] = $contract->renewalWindow();

        $this->resetValidation();
        $this->renewal = ['start_date' => $start, 'end_date' => $end, 'leave_carry_over' => ''];
        $this->renewToken = (string) Str::uuid();
        $this->showRenewModal = true;
    }

    /**
     * The carry/reset question (2027 rules R10) for the renewal period picked
     * here, or null.
     *
     * @return array{gapDays: int, carryDays: float, previousId: int}|null
     */
    #[Computed]
    public function renewalCarryQuestion(): ?array
    {
        $start = (string) ($this->renewal['start_date'] ?? '');

        if (! $this->showRenewModal || preg_match('/^\d{4}-\d{2}-\d{2}$/', $start) !== 1) {
            return null;
        }

        $probe = new Contract;
        $probe->employee_id = $this->contract->employee_id;
        $probe->start_date = $start;

        return app(CarryOverChoice::class)->question($probe);
    }

    public function closeRenew(): void
    {
        $this->showRenewModal = false;
    }

    /**
     * One click: the next contract on the same terms, with its leave
     * balances. A second click of the same modal lands on the first renewal.
     */
    public function renewAsIs(): void
    {
        $source = Contract::query()->findOrFail($this->contractId);
        Gate::authorize('renew', $source);
        $this->validateRenewal();

        if ($this->renewToken === '') {
            return;
        }

        $key = 'hr-contract-renew:'.Auth::id().':'.sha1($this->renewToken);

        try {
            $renewedId = Cache::lock($key.':lock', 30)->block(10, function () use ($key, $source): int {
                $alreadyRenewed = Cache::get($key);

                if ($alreadyRenewed !== null) {
                    return (int) $alreadyRenewed;
                }

                $renewed = app(SaveContract::class)->renewAsIs($source, $this->renewal['start_date'], $this->renewal['end_date'], Auth::user(), $this->renewal['leave_carry_over'] ?? null);

                Cache::put($key, $renewed->id, now()->addDay());

                return $renewed->id;
            });
        } catch (LockTimeoutException) {
            Flux::toast(text: __('hr_contracts.toasts.save_in_progress'));

            return;
        } catch (\Illuminate\Validation\ValidationException $exception) {
            throw \Illuminate\Validation\ValidationException::withMessages(
                collect($exception->errors())->mapWithKeys(fn (array $messages, string $key): array => ['renewal.'.Str::after($key, 'form.') => $messages])->all()
            );
        }

        $this->showRenewModal = false;
        Flux::toast(variant: 'success', text: __('hr_contracts.toasts.renewed'));
        $this->redirectRoute('hr.contracts.show', ['contract' => $renewedId], navigate: true);
    }

    /**
     * The full form, prefilled from this contract over the period picked here.
     */
    public function renewWithEdit(): void
    {
        Gate::authorize('renew', Contract::query()->findOrFail($this->contractId));
        $this->validateRenewal();

        $this->redirectRoute('hr.contracts.renew', [
            'contract' => $this->contractId,
            'start' => $this->renewal['start_date'],
            'end' => $this->renewal['end_date'],
        ], navigate: true);
    }

    private function validateRenewal(): void
    {
        $this->validate([
            'renewal.start_date' => ['required', 'date_format:Y-m-d'],
            'renewal.end_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:renewal.start_date'],
        ], [], [
            'renewal.start_date' => __('hr_contracts.fields.start_date'),
            'renewal.end_date' => __('hr_contracts.fields.end_date'),
        ]);
    }

    public function confirmDelete(): void
    {
        Gate::authorize('delete', $this->contract);

        $this->showDeleteModal = true;
    }

    public function cancelDelete(): void
    {
        $this->showDeleteModal = false;
    }

    public function delete(): void
    {
        $deleted = app(DeleteContract::class)->handle(Contract::query()->findOrFail($this->contractId), Auth::user());

        $this->showDeleteModal = false;

        if (! $deleted) {
            Flux::toast(variant: 'danger', text: __('hr_contracts.toasts.delete_blocked'));

            return;
        }

        Flux::toast(variant: 'success', text: __('hr_contracts.toasts.deleted'));
        $this->redirectRoute('hr.contracts.index', navigate: true);
    }
};
?>

@use('App\Support\BackUrl')
@use('Modules\Core\Models\City')
@use('Modules\Core\Models\Center')
@use('Modules\Core\Models\Program')
@use('Modules\Hr\Enums\ContractPlace')
@use('Modules\Hr\Enums\ContractStatus')
@use('Modules\Hr\Enums\ContractType')
@use('Modules\Hr\Support\Contracts\ContractOptions')
@use('Modules\Hr\Support\Employees\EnumLabel')

@php
    $contract = $this->contract;
    $employee = $contract->employee;
    $status = ContractStatus::for($contract);
    $date = fn (?\DateTimeInterface $value): string => $value?->translatedFormat(__('formats.date')) ?? '—';
    $title = $employee?->name ?? __('hr_contracts.titles.show');
    $user = auth()->user();
    $canTerminate = $user->can('update', $contract) && ! $contract->isTerminated() && $status !== ContractStatus::Draft;
@endphp

<section class="@container/record flex flex-col gap-5" data-contract="{{ $contract->id }}">
    <x-ui.detail-header
        :back="BackUrl::for(route('hr.contracts.index'))"
        :breadcrumbs="[
            ['label' => __('hr_contracts.titles.index'), 'url' => route('hr.contracts.index')],
            ['label' => $title],
        ]"
        :title="$title"
        :subtitle="$contract->position?->title"
    >
        <x-slot:meta>
            <x-hr::contracts.status-badge :status="$status" :label="ContractStatus::labelFor($contract)" />
            <span>{{ ContractOptions::typeName($contract->contract_type_id) }}</span>
            <span class="tabular-nums">{{ $date($contract->start_date) }} – {{ $date($contract->end_date) }}</span>
        </x-slot:meta>

        <x-slot:actions>
            @if ($employee?->username)
                <x-button variant="quiet" icon="user" :href="route('hr.employees.show', $employee->username)" wire:navigate>{{ __('hr_contracts.actions.open_employee') }}</x-button>
            @endif
            @can('update', $contract)
                <x-button variant="quiet" icon="pencil-square" :href="route('hr.contracts.edit', $contract->id)" wire:navigate>{{ __('hr_contracts.actions.edit') }}</x-button>
            @endcan
            @can('renew', $contract)
                <x-button variant="primary" icon="arrow-path" wire:click="openRenew" data-test="renew-contract">{{ __('hr_contracts.actions.renew') }}</x-button>
            @endcan
        </x-slot:actions>

        <x-slot:menu>
            @can('export', $contract)
                <flux:menu.item icon="printer" :href="route('hr.contracts.print', $contract->id)" target="_blank" data-test="print-contract">{{ __('hr_contracts.actions.print') }}</flux:menu.item>
                <flux:menu.item icon="document-text" :href="route('hr.contracts.legal', $contract->id)" target="_blank" data-test="print-contract-legal">{{ __('hr_contract_amendments.actions.print_legal') }}</flux:menu.item>
            @endcan
            <flux:menu.item icon="document-duplicate" :href="route('hr.contracts.amendments.index', $contract->id)" wire:navigate data-test="contract-amendments">{{ __('hr_contract_amendments.actions.list') }}</flux:menu.item>
        </x-slot:menu>

        @if ($canTerminate || $user->can('delete', $contract))
            <x-slot:menuDanger>
                @if ($canTerminate)
                    <flux:menu.item variant="danger" icon="no-symbol" wire:click="openTerminate" data-test="terminate-contract">{{ __('hr_contracts.actions.terminate') }}</flux:menu.item>
                @endif
                @can('delete', $contract)
                    <flux:menu.item variant="danger" icon="trash" wire:click="confirmDelete" data-test="delete-contract">{{ __('common.delete') }}</flux:menu.item>
                @endcan
            </x-slot:menuDanger>
        @endif
    </x-ui.detail-header>

    <div class="grid gap-5 @4xl/record:grid-cols-2">
        <x-card flush :title="__('hr_contracts.form.identity')">
            <dl class="grid gap-4 p-4 @2xl/record:grid-cols-2">
                <x-hr::employees.fact :label="__('hr_contracts.fields.position_id')" :value="$contract->position?->title" />
                <x-hr::employees.fact :label="__('common.program')" :value="$contract->position ? Program::nameOf($contract->position->program_id) : null" />
                <x-hr::employees.fact :label="__('hr_employees.fields.center')" :value="Center::nameOf($contract->position?->center_id)" />
                <x-hr::employees.fact :label="__('common.city')" :value="City::nameOf($employee?->city_id)" />
                <x-hr::employees.fact :label="__('hr_contracts.fields.type')" :value="EnumLabel::of(ContractType::class, $contract->type)" />
                <x-hr::employees.fact :label="__('hr_contracts.fields.place')" :value="EnumLabel::of(ContractPlace::class, $contract->place)" />
                <x-hr::employees.fact :label="__('hr_contracts.fields.start_date')" :value="$date($contract->start_date)" />
                <x-hr::employees.fact :label="__('hr_contracts.fields.end_date')" :value="$date($contract->end_date)" />
                <x-hr::employees.fact :label="__('hr_contracts.fields.auto_renew')">
                    <span class="flex items-center gap-2">
                        {{ $contract->auto_renew ? __('hr_contracts.yes') : __('hr_contracts.no') }}
                        @can('manageAutoRenew', $contract)
                            @if ($contract->auto_renew || $contract->canAutoRenew())
                                <x-button variant="quiet" size="sm" wire:click="toggleAutoRenew" data-test="toggle-auto-renew">{{ $contract->auto_renew ? __('hr_contracts.actions.stop_auto_renew') : __('hr_contracts.actions.start_auto_renew') }}</x-button>
                            @endif
                        @endcan
                    </span>
                    @error('autoRenew') <span class="block text-xs text-status-critical">{{ $message }}</span> @enderror
                </x-hr::employees.fact>
                @if ($contract->isTerminated())
                    <x-hr::employees.fact :label="__('hr_contracts.fields.terminated_at')" :value="$date($contract->terminated_at)" />
                    <x-hr::employees.fact :label="__('hr_contracts.fields.termination_reason_id')" :value="ContractOptions::terminationReasons()[$contract->termination_reason_id] ?? null" />
                    <x-hr::employees.fact class="@2xl/record:col-span-2" :label="__('hr_contracts.fields.reason_of_termination')" :value="$contract->reason_of_termination" />
                @endif
                @if ($contract->leave_notice_at)
                    <x-hr::employees.fact :label="__('hr_contracts.fields.leave_notice_at')" :value="$date($contract->leave_notice_at)" />
                @endif
            </dl>
        </x-card>

        @include('hr::pages.contracts._show-terms')
    </div>

    @can('viewWorkDays', $contract)
        <livewire:hr::contracts.work-days :contract-id="$contract->id" :key="'contract-work-days-'.$contract->id" />
    @endcan

    @if ($contract->isTrial() && $contract->probationReview !== null)
        {{-- The last-third review of the trial: where it stands, never pay. --}}
        @php($probation = $contract->probationReview)
        <x-card flush :title="__('hr_probation.card.title')" data-contract-probation>
            <div class="flex flex-wrap items-center justify-between gap-3 p-4">
                <span class="text-sm">{{ $probation->isDecided() ? __('hr_probation.decision.'.$probation->decision) : __('hr_probation.status.waiting') }}</span>
                @can('view', $probation)
                    <x-button variant="quiet" size="sm" :href="route('hr.probation.show', $probation->id)" wire:navigate data-test="open-probation-review">{{ __('hr_probation.card.open') }}</x-button>
                @endcan
            </div>
        </x-card>
    @endif

    <x-notes.record :subject="$contract" />

    <x-ui.modal wire:model="showTerminateModal" size="md" :title="__('hr_contracts.actions.terminate')" submit="terminate" close="closeTerminate">
        @if ($showTerminateModal)
            <div class="flex flex-col gap-3">
                <x-ui.form-input wire:model="termination.terminated_at" :label="__('hr_contracts.fields.terminated_at')" type="date" required />
                <x-ui.form-select wire:model="termination.termination_reason_id" :label="__('hr_contracts.fields.termination_reason_id')" :placeholder="__('common.select')" required>
                    @foreach (ContractOptions::terminationReasons() as $reasonId => $reasonTitle)
                        <option value="{{ $reasonId }}">{{ $reasonTitle }}</option>
                    @endforeach
                </x-ui.form-select>
                <x-ui.form-textarea wire:model="termination.reason_of_termination" :label="__('hr_contracts.fields.reason_of_termination')" rows="3" maxlength="2000" />
                <x-ui.form-input wire:model="termination.leave_notice_at" :label="__('hr_contracts.fields.leave_notice_at')" type="date" :help="__('hr_contracts.leave_notice_hint')" data-test="leave-notice-at" />
            </div>
        @endif
    </x-ui.modal>

    <x-ui.modal wire:model="showRenewModal" size="md" :title="__('hr_contracts.renew_modal.title')" :description="__('hr_contracts.renew_modal.description')" close="closeRenew">
        @if ($showRenewModal)
            <div class="flex flex-col gap-4" data-test="renew-modal">
                <dl class="grid gap-3 rounded-lg border border-panel-border bg-surface-2 p-3 text-sm">
                    <x-hr::employees.fact :label="__('hr_contracts.renew_modal.current_period')">
                        <span class="tabular-nums">{{ $date($contract->start_date) }} – {{ $date($contract->end_date) }}</span>
                    </x-hr::employees.fact>
                </dl>
                <p class="text-sm font-semibold">{{ __('hr_contracts.renew_modal.new_period') }}</p>
                <div class="grid gap-3 sm:grid-cols-2">
                    <x-ui.form-input wire:model.live.blur="renewal.start_date" :label="__('hr_contracts.fields.start_date')" type="date" required />
                    <x-ui.form-input wire:model="renewal.end_date" :label="__('hr_contracts.fields.end_date')" type="date" required />
                </div>
                @if ($this->renewalCarryQuestion)
                    @include('hr::pages.contracts._leave-carry-over', ['question' => $this->renewalCarryQuestion, 'wireModel' => 'renewal.leave_carry_over', 'name' => 'renew_leave_carry_over'])
                @endif
            </div>
        @endif

        <x-slot:actions>
            <x-button variant="quiet" type="button" wire:click="renewWithEdit" icon="pencil-square" data-test="renew-with-edit">{{ __('hr_contracts.actions.renew_with_edit') }}</x-button>
            <x-button type="button" variant="primary" wire:click="renewAsIs" icon="arrow-path" data-test="renew-as-is">{{ __('hr_contracts.actions.renew_as_is') }}</x-button>
        </x-slot:actions>
    </x-ui.modal>

    <x-ui.confirm-modal
        wire:model="showDeleteModal"
        close="cancelDelete"
        :title="__('hr_contracts.confirm.delete_title')"
        :message="__('hr_contracts.confirm.delete_body')"
        confirm="delete"
        :confirm-label="__('common.delete')"
        confirm-test="confirm-contract-delete"
    />
</section>
