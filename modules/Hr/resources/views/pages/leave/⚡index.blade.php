<?php

use Flux\Flux;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use Modules\Hr\Actions\Leave\DeleteLeaveRequest;
use Modules\Hr\Enums\LeaveRequestStatus;
use Modules\Hr\Enums\LeaveTypeCases;
use Modules\Hr\Livewire\Concerns\Leave\ManagesLeaveRequestForm;
use Modules\Hr\Models\Contract;
use Modules\Hr\Models\LeaveBalance;
use Modules\Hr\Models\LeaveRequest;
use Modules\Hr\Models\LeaveType;
use Modules\Hr\Support\Leave\LeaveContext;
use Modules\Hr\Support\Leave\LeaveEligibility;
use Modules\Hr\Support\Leave\LeaveRequestPricing;
use Modules\Hr\Support\Leave\LeaveRequestReview;

/*
 * My leaves, drawn as hc-hr's own page (livewire/employee/leave/index and
 * MyLeaveRequestTable): the title with its breadcrumb, the birthday holiday,
 * the balance cards, the result of the last send, the status tabs with their
 * counts and the requests table (search, sort, column filters, columns, rows
 * per page). A pending row opens the form; any other opens its details.
 * ?new=1 (the team calendar's and the Desk's "Request leave") opens the form.
 */
new #[Layout('layouts::desk'), Title('hr_leave.titles.mine')] class extends Component {
    use ManagesLeaveRequestForm;
    use WithPagination;

    public const TABS = ['all', 'pending', 'accepted', 'rejected', 'cancelled'];

    /** The table's columns, in hc-hr's order. */
    public const COLUMNS = ['type', 'unit', 'duration', 'status', 'start', 'end', 'seen', 'actions'];

    /** hc-hr's table (livewire-tables) pages: 15 by default. */
    public const PER_PAGE = [15, 25, 50, 75, 100];

    #[Url(except: 'all')]
    public string $tab = 'all';

    public string $globalSearch = '';

    /** @var array{type?: string, unit?: string} the header's column filters */
    public array $search = [];

    public ?string $sortColumn = null;

    public string $sortDirection = 'asc';

    public int $perPage = 15;

    /** @var list<string> the columns shown */
    public array $columns = self::COLUMNS;

    public bool $showWithdrawModal = false;

    #[Locked]
    public ?int $withdrawingId = null;

    public bool $showCancelModal = false;

    #[Locked]
    public ?int $cancellingId = null;

    public bool $detailsModal = false;

    #[Locked]
    public ?int $selectedLeaveId = null;

    /** The request this page just sent or changed, shown in the result panel until hidden. */
    #[Locked]
    public ?int $submittedLeaveId = null;

    #[Locked]
    public ?string $submittedKind = null;

    public function mount(): void
    {
        if (! in_array($this->tab, self::TABS, true)) {
            $this->tab = 'all';
        }

        if (request()->boolean('new')) {
            $this->openRequestForm();

            if ($this->showRequestModal) {
                $this->prefillFromQuery();
            }
        }
    }

    /**
     * ?date= (the calendar's click-a-day menu, the Desk's "Request leave"
     * card) is a day from today on; ?to= an end from that day on; ?balance=
     * a type the form offers this employee. Anything else is ignored.
     */
    private function prefillFromQuery(): void
    {
        $isDay = fn (string $day): bool => preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $day, $parts) === 1 && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]);
        $date = request()->string('date')->toString();
        $to = request()->string('to')->toString();
        $balance = request()->string('balance')->toString();

        if ($isDay($date) && $date >= today()->format('Y-m-d')) {
            $this->startAt = $date;
            $this->endAt = $date;
        }

        // startAt is today or the day kept above, so an end from it on is from today on too.
        if ($isDay($to) && $to >= $this->startAt) {
            $this->endAt = $to;
        }

        if (ctype_digit($balance) && in_array((int) $balance, array_column($this->requestBalances, 'id'), true)) {
            $this->leaveBalanceId = $balance;
        }
    }

    public function setActiveTab(string $tab): void
    {
        $this->tab = in_array($tab, self::TABS, true) ? $tab : 'all';
        $this->resetPage();
    }

    public function updatedTab(): void
    {
        $this->setActiveTab($this->tab);
    }

    public function updatedGlobalSearch(): void
    {
        $this->resetPage();
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedPerPage(): void
    {
        if (! in_array($this->perPage, self::PER_PAGE, true)) {
            $this->perPage = self::PER_PAGE[0];
        }

        $this->resetPage();
    }

    public function updatedColumns(): void
    {
        $this->columns = array_values(array_intersect(self::COLUMNS, $this->columns));
    }

    /** A header click sorts by that column; a second click turns the order round. */
    public function sort(string $column): void
    {
        if (! in_array($column, ['type', 'unit', 'start', 'end'], true)) {
            return;
        }

        $this->sortDirection = $this->sortColumn === $column && $this->sortDirection === 'asc' ? 'desc' : 'asc';
        $this->sortColumn = $column;
    }

    /** The empty state's "Clear filters": the search, the column filters and the status tab. */
    public function clearAllFilters(): void
    {
        $this->globalSearch = '';
        $this->search = [];
        $this->setActiveTab('all');
    }

    public function selectAllColumns(bool $all): void
    {
        $this->columns = $all ? self::COLUMNS : [];
    }

    #[Computed]
    public function contract(): ?Contract
    {
        $employeeId = Auth::user()?->employee_id;

        return $employeeId === null ? null : LeaveContext::contractOf((int) $employeeId);
    }

    /**
     * The balance cards: annual leave, and any other type already in use
     * (taken or waiting), stay in view; the types nobody has touched (sick,
     * bereavement…) fold behind "Show the other balances".
     *
     * @return array{shown: Collection<int, array<string, mixed>>, others: Collection<int, array<string, mixed>>}
     */
    #[Computed]
    public function balances(): array
    {
        $contract = $this->contract;

        if ($contract === null) {
            return ['shown' => collect(), 'others' => collect()];
        }

        $pricing = app(LeaveRequestPricing::class);
        $eligibility = app(LeaveEligibility::class);
        $perDay = $pricing->hoursPerDayFor($contract);

        $cards = $contract->leaveBalances->sortBy('type_id')->values()->map(fn (LeaveBalance $balance): array => [
            'balance' => $balance,
            'annual' => (int) $balance->type_id === LeaveTypeCases::Annual,
            'deserved' => (float) $balance->deserved,
            'remaining' => max(0.0, $eligibility->remainingHours($balance)),
            'used' => (float) $balance->used,
            'pending' => $pricing->pendingHoursFor($balance),
            'perDay' => $perDay,
        ]);

        [$shown, $others] = $cards->partition(fn (array $card): bool => $card['annual'] || $card['used'] > 0 || $card['pending'] > 0);

        return ['shown' => $shown->values(), 'others' => $others->values()];
    }

    /** The employee's own requests, before the status tab. */
    private function ownRequests(): Builder
    {
        $employeeId = Auth::user()?->employee_id;

        return LeaveRequest::query()
            ->when($employeeId === null, fn (Builder $query) => $query->whereRaw('1 = 0'))
            ->when($employeeId !== null, fn (Builder $query) => $query->ofEmployee((int) $employeeId));
    }

    /** @return array<string, int> requests per tab */
    #[Computed]
    public function counts(): array
    {
        $byStatus = $this->ownRequests()->toBase()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');

        return [
            'all' => (int) $byStatus->sum(),
            'pending' => (int) ($byStatus[LeaveRequestStatus::Pending->value] ?? 0),
            'accepted' => (int) ($byStatus[LeaveRequestStatus::Accepted->value] ?? 0),
            'rejected' => (int) ($byStatus[LeaveRequestStatus::Rejected->value] ?? 0),
            'cancelled' => (int) ($byStatus[LeaveRequestStatus::Cancelled->value] ?? 0),
        ];
    }

    /** @return array<int, string> the leave types for the header's filter, by id */
    #[Computed]
    public function typeOptions(): array
    {
        return LeaveType::query()->orderBy('id')->get()->mapWithKeys(fn (LeaveType $type): array => [$type->id => (string) $type->name])->all();
    }

    /** @return LengthAwarePaginator<int, LeaveRequest> */
    #[Computed]
    public function requests(): LengthAwarePaginator
    {
        $nameColumn = app()->getLocale() === 'ar' ? 'name_ar' : 'name_en';
        $typeName = fn () => LeaveType::query()
            ->join('leave_balances', 'leave_balances.type_id', '=', 'leave_types.id')
            ->whereColumn('leave_balances.id', 'leave_requests.leave_balance_id')
            ->select('leave_types.'.$nameColumn)
            ->limit(1);
        $term = trim($this->globalSearch);
        $type = (string) ($this->search['type'] ?? '');
        $unit = (string) ($this->search['unit'] ?? '');

        $requests = $this->ownRequests()
            ->when($this->tab !== 'all', fn (Builder $query) => $query->withStatus(match ($this->tab) {
                'accepted' => LeaveRequestStatus::Accepted->value,
                'rejected' => LeaveRequestStatus::Rejected->value,
                'cancelled' => LeaveRequestStatus::Cancelled->value,
                default => LeaveRequestStatus::Pending->value,
            }))
            ->when($term !== '', fn (Builder $query) => $query->where(fn (Builder $match) => $match
                ->whereHas('leaveBalance.leaveType', fn (Builder $leaveType) => $leaveType->where($nameColumn, 'like', '%'.$term.'%'))
                ->orWhere('type', 'like', '%'.$term.'%')))
            ->when(ctype_digit($type), fn (Builder $query) => $query->whereHas('leaveBalance', fn (Builder $balance) => $balance->where('type_id', (int) $type)))
            ->when(in_array($unit, ['hour', 'day'], true), fn (Builder $query) => $query->where('type', $unit))
            ->when($this->sortColumn !== null, fn (Builder $query) => match ($this->sortColumn) {
                'type' => $query->orderBy($typeName(), $this->sortDirection),
                'unit' => $query->orderBy('type', $this->sortDirection),
                'start' => $query->orderBy('start_at', $this->sortDirection),
                default => $query->orderBy('end_at', $this->sortDirection),
            })
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(in_array($this->perPage, self::PER_PAGE, true) ? $this->perPage : self::PER_PAGE[0]);

        LeaveContext::load($requests->getCollection());

        return $requests;
    }

    /** The request in the details dialog: only the viewer's own. */
    #[Computed]
    public function selectedLeave(): ?LeaveRequest
    {
        return $this->selectedLeaveId === null ? null : $this->ownRequests()->with(['leaveBalance.leaveType', 'alternativeEmployee', 'notes.author'])->find($this->selectedLeaveId);
    }

    /** The request in the result panel: only the viewer's own. */
    #[Computed]
    public function submittedLeave(): ?LeaveRequest
    {
        return $this->submittedLeaveId === null ? null : $this->ownRequests()->find($this->submittedLeaveId);
    }

    public function openDetails(int $leaveRequestId): void
    {
        $leaveRequest = $this->ownRequests()->findOrFail($leaveRequestId);
        Gate::authorize('view', $leaveRequest);

        $this->selectedLeaveId = $leaveRequest->id;
        unset($this->selectedLeave);
        $this->detailsModal = true;
    }

    public function closeDetails(): void
    {
        $this->detailsModal = false;
        $this->selectedLeaveId = null;
        unset($this->selectedLeave);
    }

    public function confirmWithdraw(int $leaveRequestId): void
    {
        Gate::authorize('delete', LeaveContext::request($leaveRequestId));

        $this->withdrawingId = $leaveRequestId;
        $this->showWithdrawModal = true;
    }

    public function withdraw(): void
    {
        if ($this->withdrawingId === null) {
            return;
        }

        $id = $this->withdrawingId;
        $this->cancelWithdraw();

        app(DeleteLeaveRequest::class)->handle(Auth::user(), $id);

        if ($this->submittedLeaveId === $id) {
            $this->submittedLeaveId = null;
        }

        $this->afterRequestSaved();

        Flux::toast(variant: 'success', text: __('hr_leave.ui.withdrawn'));
    }

    public function cancelWithdraw(): void
    {
        $this->showWithdrawModal = false;
        $this->withdrawingId = null;
    }

    /** An accepted leave that has not started is cancelled, not deleted: its hours go back. */
    public function confirmCancel(int $leaveRequestId): void
    {
        Gate::authorize('cancel', LeaveContext::request($leaveRequestId));

        $this->cancellingId = $leaveRequestId;
        $this->showCancelModal = true;
    }

    public function cancelLeave(): void
    {
        if ($this->cancellingId === null) {
            return;
        }

        $id = $this->cancellingId;
        $this->closeCancel();

        app(LeaveRequestReview::class)->cancel($id, Auth::user());
        $this->afterRequestSaved();

        Flux::toast(variant: 'success', text: __('hr_leave.cancel.done'));
    }

    public function closeCancel(): void
    {
        $this->showCancelModal = false;
        $this->cancellingId = null;
    }

    protected function afterRequestSaved(): void
    {
        unset($this->requests, $this->contract, $this->balances, $this->counts, $this->submittedLeave, $this->selectedLeave);
    }

    protected function requestSubmitted(int $leaveRequestId, string $kind): void
    {
        $this->submittedLeaveId = $leaveRequestId;
        $this->submittedKind = $kind;
        unset($this->submittedLeave);
    }
};
?>

@php
    $user = auth()->user();
    $requests = $this->requests;
    $counts = $this->counts;
    $balances = $this->balances;
    $submittedLeave = $this->submittedLeave;
    $tabLabels = [
        'all' => __('hr_leave.my.all'),
        'pending' => \Modules\Hr\Enums\LeaveRequestStatus::Pending->label(),
        'accepted' => \Modules\Hr\Enums\LeaveRequestStatus::Accepted->label(),
        'rejected' => \Modules\Hr\Enums\LeaveRequestStatus::Rejected->label(),
        'cancelled' => \Modules\Hr\Enums\LeaveRequestStatus::Cancelled->label(),
    ];
@endphp

<div data-hr-my-leaves>
    {{-- Title and Request leave share a row while they fit; on a narrow phone the button wraps below the title. --}}
    <div class="mb-6 flex flex-wrap items-center justify-between gap-x-4 gap-y-2">
        <div class="page-breadcrumb mb-4 block items-center justify-between md:flex">
            <div class="my-auto mb-2">
                <h1 id="hr-my-leaves-heading" class="mb-1 text-body font-normal text-ink">{{ __('hr_leave.titles.mine') }}</h1>

                <nav class="flex" aria-label="{{ __('hr_leave.my.breadcrumb') }}">
                    <ol class="inline-flex flex-wrap items-center gap-1 md:gap-2">
                        <li class="inline-flex items-center">
                            <a href="{{ route('dashboard') }}" wire:navigate class="inline-flex items-center text-small text-ink-2 hover:text-ink">
                                <x-ic name="home" class="size-4" />
                                <span class="sr-only">{{ __('hr_leave.my.dashboard') }}</span>
                            </a>
                        </li>
                        <li><span class="text-ink">/</span></li>
                        <li class="text-body text-ink">{{ __('navigation.area_my_space') }}</li>
                    </ol>
                </nav>
            </div>
        </div>

        <div class="flex shrink-0 flex-wrap items-center gap-2">
            {{-- The page's card on the Desk (hc-hr's "Add to dashboard"). --}}
            <x-desk.add-to-desk />
            @if ($this->canRequestForSelf())
                <x-button icon="plus" wire:click="openRequestForm" data-test="new-leave-request" data-quick-create>{{ __('hr_leave.my.request') }}</x-button>
            @endif
        </div>
    </div>

    @if ($user->employee_id === null)
        <x-center-empty-state icon="user" :title="__('hr_leave.ui.no_employee_heading')" :description="__('hr_leave.ui.no_employee_body')" />
    @else
        <livewire:hr::leave.birthday-holiday-card />

        @if ($balances['shown']->isNotEmpty() || $balances['others']->isNotEmpty())
            <div class="mb-6" x-data="{ more: false }" data-my-balances>
                <div class="grid grid-cols-1 gap-6 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-5">
                    @foreach ($balances['shown'] as $card)
                        @include('hr::pages.leave._my-balance-card', ['card' => $card])
                    @endforeach
                    @foreach ($balances['others'] as $card)
                        <div class="col-span-1 flex" x-show="more" x-cloak wire:key="other-balance-{{ $card['balance']->id }}" data-other-balance>
                            @include('hr::pages.leave._my-balance-card', ['card' => $card])
                        </div>
                    @endforeach
                </div>

                @if ($balances['others']->isNotEmpty())
                    <x-button :loading="false" variant="link" size="sm" class="mt-3" x-on:click="more = ! more" x-bind:aria-expanded="more.toString()" data-test="toggle-other-balances">
                        <span x-show="! more">{{ trans_choice('hr_leave.my.show_others', $balances['others']->count(), ['count' => $balances['others']->count()]) }}</span>
                        <span x-show="more" x-cloak>{{ __('hr_leave.my.hide_others') }}</span>
                    </x-button>
                @endif
            </div>
        @else
            {{-- Someone without a running contract has no balance yet: say why and who can help. --}}
            <div class="mb-6 rounded-surface p-4 text-center font-semibold text-ink-2 shadow-e2" role="status" data-no-balances>
                {{ $this->contract === null ? __('hr_leave.my.no_contract') : __('hr_leave.my.no_data') }}
            </div>
        @endif

        {{-- Result of the last send/update: the real status and who acts next. Stays until hidden, unlike the toast. --}}
        @if ($submittedLeave !== null)
            <section wire:key="submitted-leave-{{ $submittedLeave->id }}-{{ $submittedKind }}" x-data="{ open: true }" x-show="open" aria-labelledby="submitted-leave-title" data-leave-submitted-result
                class="mb-6 rounded-surface border border-s-4 border-line-soft border-s-ink bg-card p-4 shadow-e2">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div class="min-w-0 flex-1 basis-56 space-y-2">
                        <h2 id="submitted-leave-title" class="flex flex-wrap items-center gap-2 font-semibold text-ink">
                            <span>{{ $submittedKind === 'updated' ? __('hr_leave.my.updated_title') : __('hr_leave.my.sent_title') }}</span>
                            <span><span class="sr-only">{{ __('hr_leave.my.status') }}: </span><x-status :status="\Modules\Hr\Enums\LeaveRequestStatus::of($submittedLeave->status)" /></span>
                        </h2>
                        <p class="break-words text-body text-ink">
                            <span class="font-medium">{{ __('hr_leave.my.next_step') }}:</span>
                            {{ app(\Modules\Hr\Support\Leave\LeaveRequestNextStep::class)->describe($submittedLeave, $user) }}
                        </p>
                    </div>
                    <div class="ms-auto flex shrink-0 items-center gap-2">
                        <x-button variant="outline" size="sm" wire:click="openDetails({{ $submittedLeave->id }})">{{ __('hr_leave.my.view_details') }}</x-button>
                        <button type="button" x-on:click="open = false" aria-label="{{ __('hr_leave.my.dismiss') }}" class="grid size-11 place-items-center rounded-control text-ink-3 hover:bg-hover hover:text-ink">
                            <svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M6 6l12 12M18 6L6 18"/></svg>
                        </button>
                    </div>
                </div>
            </section>
        @endif

        {{-- Phones: a 2×2 grid of equal tabs; sm and up: one centred, wrapping row (hc-hr's x-tabs-list). --}}
        <ul class="grid grid-cols-2 gap-2 text-center text-body font-medium text-ink-2 sm:flex sm:flex-wrap sm:justify-center" data-leave-tabs>
            @foreach ($tabLabels as $key => $label)
                <li class="min-w-0" wire:key="leave-tab-{{ $key }}">
                    <button type="button" aria-pressed="{{ $tab === $key ? 'true' : 'false' }}" wire:click="setActiveTab('{{ $key }}')" data-leave-tab="{{ $key }}"
                        @class([
                            'inline-flex min-h-11 w-full cursor-pointer items-center justify-center break-words rounded-control px-4 py-2 sm:w-auto',
                            'bg-primary text-on-brand' => $tab === $key,
                            'hover:bg-hover hover:text-ink' => $tab !== $key,
                        ])>{{ $label }} ({{ $counts[$key] ?? 0 }})</button>
                </li>
            @endforeach
        </ul>

        <div class="mt-4">
            @include('hr::pages.leave._my-requests-table')
        </div>
    @endif

    @include('hr::pages.leave._my-details-modal')

    @include('hr::pages.leave._request-form-modal')

    <x-ui.confirm-modal
        wire:model="showWithdrawModal"
        close="cancelWithdraw"
        :title="__('hr_leave.ui.withdraw_title')"
        :message="__('hr_leave.ui.withdraw_message')"
        confirm="withdraw"
        :confirm-label="__('hr_leave.ui.withdraw')"
        confirm-test="confirm-withdraw-leave"
    />

    <x-ui.confirm-modal
        wire:model="showCancelModal"
        close="closeCancel"
        :title="__('hr_leave.cancel.title')"
        :message="__('hr_leave.cancel.message')"
        confirm="cancelLeave"
        :confirm-label="__('hr_leave.cancel.confirm')"
        confirm-test="confirm-cancel-leave"
    />
</div>
