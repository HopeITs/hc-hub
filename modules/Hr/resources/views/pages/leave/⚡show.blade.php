<?php

use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Title;
use Livewire\Component;
use Modules\Hr\Actions\Leave\DecideLeaveRequest;
use Modules\Hr\Actions\Leave\DeleteLeaveRequest;
use Modules\Hr\Enums\LeaveRequestStatus;
use Modules\Hr\Livewire\Concerns\Leave\ManagesLeaveRequestForm;
use Modules\Hr\Models\Employee;
use Modules\Hr\Models\LeaveRequest;
use Modules\Hr\Support\Leave\LeaveAlternativeEmployees;
use Modules\Hr\Support\Leave\LeaveContext;
use Modules\Hr\Support\Leave\LeaveDecisionAlreadyMade;
use Modules\Hr\Support\Leave\LeaveRequestNextStep;
use Modules\Hr\Support\Leave\LeaveRequestPricing;
use Modules\Hr\Support\Leave\LeaveRequestReview;
use Modules\Hr\Support\Leave\LeaveWindow;

/*
 * One leave request: who, what, when, how much, where it stands and HR's
 * notes. The direct manager (or HR on their behalf) accepts or rejects it
 * here; HR marks a decision as seen or objects to it; the owner edits or
 * withdraws it while pending.
 */
new #[Layout('layouts::desk'), Title('hr_leave.titles.request')] class extends Component {
    use ManagesLeaveRequestForm;

    #[Locked]
    public int $leaveRequestId;

    public bool $showDecideModal = false;

    public string $decision = '';

    public string $rejectReason = '';

    /** The covering colleague the decider keeps or names instead; written with an acceptance only. */
    public string $decisionAlternative = '';

    public bool $showReviewModal = false;

    /** 'seen' or 'object' */
    #[Locked]
    public string $reviewKind = 'seen';

    public string $reviewNote = '';

    public bool $showDeleteModal = false;

    public bool $showCancelModal = false;

    public function mount(int $leaveRequest): void
    {
        $this->leaveRequestId = $leaveRequest;
        Gate::authorize('view', $this->leaveRequest);
    }

    #[Computed]
    public function leaveRequest(): LeaveRequest
    {
        $leaveRequest = LeaveContext::request($this->leaveRequestId);
        $leaveRequest->load([
            'notes' => fn ($query) => $query->select(['id', 'leave_request_id', 'author_employee_id', 'author_role', 'kind', 'body', 'created_at'])->oldest('id'),
            'notes.author:id,first_name_en,first_name_ar,last_name_en,last_name_ar',
            'alternativeEmployee:id,first_name_en,first_name_ar,last_name_en,last_name_ar',
        ]);

        return $leaveRequest;
    }

    /**
     * The balance a pending request draws on, for whoever decides it: what is
     * available, what this request takes, what the other pending requests on
     * the same balance take, and what is left if it is accepted. Hours and
     * days only, never pay. Advisory: it never blocks the decision.
     *
     * @return array{available: float, requested: float, pending: float, after: float, short: bool, perDay: float|null}|null
     */
    #[Computed]
    public function decisionBalance(): ?array
    {
        $leaveRequest = $this->leaveRequest;
        $balance = $leaveRequest->leaveBalance;
        $contract = $balance?->contract;

        if ($leaveRequest->status !== LeaveRequestStatus::Pending->value || $balance === null || $contract === null) {
            return null;
        }

        $pricing = app(LeaveRequestPricing::class);
        $available = $pricing->availableHoursFor($balance);
        $requested = $pricing->deductionHours($leaveRequest);
        $after = round($available - $requested, 2);

        return [
            'available' => $available,
            'requested' => $requested,
            'pending' => $pricing->pendingHoursFor($balance, $leaveRequest),
            'after' => $after,
            'short' => $after < -0.005,
            'perDay' => $pricing->hoursPerDayFor($contract),
        ];
    }

    /**
     * Whom the requester covers for on these dates, for the open decision:
     * colleagues who named them as their alternative. Advisory, like the
     * balance: it never blocks the decision.
     *
     * @return list<array{employee_id: int, name: string, status: string, from: string, to: string}>
     */
    #[Computed]
    public function decisionCoverDuties(): array
    {
        if ($this->leaveRequest->status !== LeaveRequestStatus::Pending->value) {
            return [];
        }

        return app(\Modules\Hr\Support\Leave\ManagerAbsence::class)->coverDuties($this->leaveRequest);
    }

    /**
     * The decision dialog's covering-colleague choices and whether the one the
     * request names is busy in its period; null once the request is decided.
     *
     * @return array{choices: array<int, string>, currentUnavailable: bool}|null
     */
    #[Computed]
    public function decisionAlternatives(): ?array
    {
        $leaveRequest = $this->leaveRequest;

        if ($leaveRequest->status !== LeaveRequestStatus::Pending->value) {
            return null;
        }

        $decide = app(DecideLeaveRequest::class);

        return [
            'choices' => $decide->alternativesFor($leaveRequest)
                ->mapWithKeys(fn (Employee $candidate) => [(int) $candidate->id => (string) $candidate->name])
                ->all(),
            'currentUnavailable' => $decide->alternativeIsUnavailable($leaveRequest),
        ];
    }

    public function openDecide(string $decision): void
    {
        Gate::authorize('decide', $this->leaveRequest);

        $this->resetValidation();
        $this->decision = $decision === 'reject' ? 'reject' : 'accept';
        $this->rejectReason = '';
        $this->decisionAlternative = (string) ($this->leaveRequest->alternative_employee_id ?? '');
        $this->showDecideModal = true;
    }

    public function decide(): void
    {
        $status = $this->decision === 'reject' ? LeaveRequestStatus::Rejected->value : LeaveRequestStatus::Accepted->value;

        try {
            $decided = app(DecideLeaveRequest::class)->handle(Auth::user(), $this->leaveRequestId, $status, $this->rejectReason, $this->decisionAlternative);
        } catch (LeaveDecisionAlreadyMade $exception) {
            $this->closeDecide();
            unset($this->leaveRequest);
            Flux::toast(variant: 'warning', text: app(LeaveRequestNextStep::class)->alreadyDecided($exception->leaveRequest, Auth::user()));

            return;
        }

        $this->closeDecide();
        unset($this->leaveRequest);

        Flux::toast(variant: 'success', text: match (true) {
            $decided->awaitsHrApproval() => __('hr_leave.ui.forwarded_hr_toast'),
            $status === LeaveRequestStatus::Accepted->value => __('hr_leave.ui.accepted_toast'),
            default => __('hr_leave.ui.rejected_toast'),
        });
    }

    public function closeDecide(): void
    {
        $this->showDecideModal = false;
        $this->decision = '';
        $this->rejectReason = '';
        $this->decisionAlternative = '';
    }

    public function openReview(string $kind): void
    {
        $this->reviewKind = $kind === 'object' ? 'object' : 'seen';
        Gate::authorize($this->reviewKind === 'object' ? 'object' : 'review', $this->leaveRequest);

        $this->resetValidation();
        $this->reviewNote = '';
        $this->showReviewModal = true;
    }

    public function review(): void
    {
        $review = app(LeaveRequestReview::class);
        $note = trim($this->reviewNote) === '' ? null : $this->reviewNote;

        try {
            $this->reviewKind === 'object'
                ? $review->object($this->leaveRequestId, Auth::user(), $note)
                : $review->markSeen($this->leaveRequestId, Auth::user(), $note);
        } catch (\Illuminate\Validation\ValidationException $exception) {
            throw \Illuminate\Validation\ValidationException::withMessages(['reviewNote' => collect($exception->errors())->flatten()->all()]);
        }

        $kind = $this->reviewKind;
        $this->closeReview();
        unset($this->leaveRequest);

        Flux::toast(variant: 'success', text: $kind === 'object' ? __('hr_leave.ui.objected_toast') : __('hr_leave.ui.seen_toast'));
    }

    public function closeReview(): void
    {
        $this->showReviewModal = false;
        $this->reviewNote = '';
    }

    public function confirmDelete(): void
    {
        Gate::authorize('delete', $this->leaveRequest);
        $this->showDeleteModal = true;
    }

    public function delete(): void
    {
        $owner = (int) $this->leaveRequest->leaveBalance?->contract?->employee_id === (int) Auth::user()?->employee_id;

        app(DeleteLeaveRequest::class)->handle(Auth::user(), $this->leaveRequestId);

        Flux::toast(variant: 'success', text: __('hr_leave.ui.deleted'));

        $this->redirectRoute($owner ? 'hr.leave.index' : 'hr.leave.team', navigate: true);
    }

    /** HR cancels an accepted leave that has not started; its hours go back to the balance (T4). */
    public function confirmCancel(): void
    {
        Gate::authorize('cancel', $this->leaveRequest);
        $this->showCancelModal = true;
    }

    public function cancel(): void
    {
        app(LeaveRequestReview::class)->cancel($this->leaveRequestId, Auth::user());

        $this->showCancelModal = false;
        unset($this->leaveRequest);

        Flux::toast(variant: 'success', text: __('hr_leave.cancel.done'));
    }

    protected function afterRequestSaved(): void
    {
        unset($this->leaveRequest);
    }
};
?>

@php
    $leaveRequest = $this->leaveRequest;
    $user = auth()->user();
    $contract = $leaveRequest->leaveBalance?->contract;
    $employee = $contract?->employee;
    $perDay = $contract === null ? null : app(\Modules\Hr\Support\Leave\LeaveRequestPricing::class)->hoursPerDayFor($contract);
    $nextStep = app(\Modules\Hr\Support\Leave\LeaveRequestNextStep::class);
    $isPending = $leaveRequest->status === \Modules\Hr\Enums\LeaveRequestStatus::Pending->value;
    $isMine = $user->employee_id !== null && (int) $contract?->employee_id === (int) $user->employee_id;
    $canDecide = $user->can('decide', $leaveRequest);
    $canReview = $user->can('review', $leaveRequest);
    $canObject = $user->can('object', $leaveRequest);
    $canEdit = $user->can('update', $leaveRequest);
    $canDelete = $user->can('delete', $leaveRequest);
    $canCancel = $user->can('cancel', $leaveRequest);
    $muted = 'text-secondary-medium dark:text-ink-muted';
    $back = $isMine ? route('hr.leave.index') : route('hr.leave.team');
@endphp

<div class="flex flex-col gap-6" data-hr-leave-request="{{ $leaveRequest->id }}">
    <x-ui.detail-header :back="$back" :title="__('hr_leave.ui.request_of', ['name' => (string) $employee?->name])" :subtitle="$leaveRequest->leaveBalance?->leaveType?->name">
        <x-slot:actions>
            @if ($canDecide)
                <x-button variant="primary" icon="check" wire:click="openDecide('accept')" data-test="accept-leave">{{ __('hr_leave.ui.accept') }}</x-button>
                <x-button variant="quiet" icon="x-mark" wire:click="openDecide('reject')" data-test="reject-leave">{{ __('hr_leave.ui.reject') }}</x-button>
            @endif
            {{-- Deciding needs a pending request, reviewing a decided one, so these never share the header. --}}
            @if ($canReview)
                <x-button variant="primary" icon="eye" wire:click="openReview('seen')" data-test="review-leave">{{ __('hr_leave.ui.mark_seen') }}</x-button>
            @endif
            @if ($canObject)
                <x-button :variant="$canReview ? 'quiet' : 'primary'" icon="arrow-uturn-left" wire:click="openReview('object')" data-test="object-leave">{{ __('hr_leave.ui.object') }}</x-button>
            @endif
            @if ($canEdit)
                <x-button variant="quiet" icon="pencil-square" wire:click="openEditForm({{ $leaveRequest->id }})" data-test="edit-leave">{{ __('hr_leave.ui.edit') }}</x-button>
            @endif
        </x-slot:actions>

        @if ($canCancel || $canDelete)
            <x-slot:menuDanger>
                @if ($canCancel)
                    <flux:menu.item variant="danger" icon="no-symbol" wire:click="confirmCancel" data-test="cancel-leave">{{ __('hr_leave.cancel.action') }}</flux:menu.item>
                @endif
                @if ($canDelete)
                    <flux:menu.item variant="danger" icon="trash" wire:click="confirmDelete" data-test="delete-leave">{{ $isMine && $isPending ? __('hr_leave.ui.withdraw') : __('common.delete') }}</flux:menu.item>
                @endif
            </x-slot:menuDanger>
        @endif
    </x-ui.detail-header>

    <div class="rounded-lg border border-secondary-soft bg-secondary-soft/40 px-4 py-3 text-sm dark:border-line dark:bg-surface-2" data-next-step>
        <x-hr::leave.status :request="$leaveRequest" class="me-2" />
        {{ $nextStep->describe($leaveRequest, $user) }}
    </div>

    <x-card flush :title="__('hr_leave.ui.details')" data-section="leave-details">
        <dl class="grid gap-x-6 gap-y-3 p-4 sm:grid-cols-2 lg:grid-cols-3">
            <div>
                <dt class="type-label {{ $muted }}">{{ __('hr_leave.fields.employee') }}</dt>
                <dd dir="auto">{{ $employee?->name ?? '—' }}</dd>
            </div>
            <div>
                <dt class="type-label {{ $muted }}">{{ __('hr_leave.fields.leave_balance_id') }}</dt>
                <dd>{{ $leaveRequest->leaveBalance?->leaveType?->name ?? '—' }}</dd>
            </div>
            <div>
                <dt class="type-label {{ $muted }}">{{ __('hr_leave.ui.period') }}</dt>
                <dd class="tabular-nums">{{ \Modules\Hr\Support\Leave\LeaveFormat::period($leaveRequest) }}</dd>
            </div>
            <div>
                <dt class="type-label {{ $muted }}">{{ __('hr_leave.ui.duration') }}</dt>
                <dd>{{ \Modules\Hr\Support\Leave\LeaveFormat::duration($leaveRequest, $perDay) }}</dd>
            </div>
            <div>
                <dt class="type-label {{ $muted }}">{{ __('hr_leave.fields.alternative_employee') }}</dt>
                <dd dir="auto">{{ $leaveRequest->alternativeEmployee?->name ?? '—' }}</dd>
            </div>
            <div>
                <dt class="type-label {{ $muted }}">{{ __('hr_leave.ui.filed_on') }}</dt>
                <dd class="tabular-nums">{{ $leaveRequest->created_at?->format('d-m-Y, H:i') ?? '—' }}</dd>
            </div>
            @if ($leaveRequest->is_exceptional)
                <div>
                    <dt class="type-label {{ $muted }}">{{ __('hr_leave.ui.exceptional') }}</dt>
                    <dd>{{ __('hr_leave.ui.exceptional_december') }}</dd>
                </div>
            @endif
            <div class="sm:col-span-2 lg:col-span-3">
                <dt class="type-label {{ $muted }}">{{ __('hr_leave.fields.reason') }}</dt>
                <dd class="whitespace-pre-line" dir="auto">{{ $leaveRequest->reason ?: '—' }}</dd>
            </div>
            @if (! $isPending)
                <div class="sm:col-span-2 lg:col-span-3">
                    <dt class="type-label {{ $muted }}">{{ __('hr_leave.ui.decision') }}</dt>
                    <dd>{{ $nextStep->decisionSummary($leaveRequest) }}</dd>
                </div>
            @endif
            @if ($leaveRequest->reject_reason)
                <div class="sm:col-span-2 lg:col-span-3">
                    <dt class="type-label {{ $muted }}">{{ __('hr_leave.fields.reject_reason') }}</dt>
                    <dd class="whitespace-pre-line" dir="auto">{{ $leaveRequest->reject_reason }}</dd>
                </div>
            @endif
        </dl>
    </x-card>

    <x-card flush :title="__('hr_leave.ui.notes')" :count="$leaveRequest->notes->count()" data-section="leave-notes">
        @if ($leaveRequest->notes->isEmpty())
            <p class="p-4 text-sm {{ $muted }}">{{ __('hr_leave.ui.no_notes') }}</p>
        @else
            <ul class="flex flex-col gap-3 p-4">
                @foreach ($leaveRequest->notes as $note)
                    <li class="rounded-lg border border-secondary-soft px-3 py-2 text-sm dark:border-line" wire:key="leave-note-{{ $note->id }}">
                        <p class="text-xs {{ $muted }}">
                            <span dir="auto">{{ $note->author?->name ?? '—' }}</span>
                            · {{ __('hr_leave.ui.note_kinds.'.$note->kind) }}
                            · <span class="tabular-nums">{{ $note->created_at?->format('d-m-Y, H:i') }}</span>
                        </p>
                        <p class="mt-1 whitespace-pre-line" dir="auto">{{ $note->body }}</p>
                    </li>
                @endforeach
            </ul>
        @endif
    </x-card>

    @include('hr::pages.leave._request-form-modal')

    <x-ui.modal wire:model="showDecideModal" size="sm" :title="$decision === 'reject' ? __('hr_leave.ui.reject_title') : __('hr_leave.ui.accept_title')" submit="decide" close="closeDecide">
        @if ($showDecideModal)
            <div class="grid gap-y-3">
                <p class="text-sm">{{ __('hr_leave.ui.decide_summary', ['name' => (string) $employee?->name, 'period' => \Modules\Hr\Support\Leave\LeaveFormat::period($leaveRequest), 'duration' => \Modules\Hr\Support\Leave\LeaveFormat::duration($leaveRequest, $perDay)]) }}</p>
                @if ($this->decisionBalance !== null)
                    @php
                        $balanceFigures = $this->decisionBalance;
                        $balanceAmount = fn (float $hours): string => \Modules\Hr\Support\Leave\LeaveFormat::hours($hours, $balanceFigures['perDay']);
                    @endphp
                    {{-- The balance this request draws on: advisory, it never blocks the decision. --}}
                    <section class="rounded-lg border border-secondary-soft bg-secondary-soft/40 px-3 py-2.5 text-sm dark:border-line dark:bg-surface-2" data-decision-balance aria-labelledby="decision-balance-title">
                        <h3 id="decision-balance-title" class="font-semibold">{{ __('hr_leave.ui.decision_balance.title') }}</h3>
                        <dl class="mt-2 grid grid-cols-2 gap-x-4 gap-y-1">
                            <div>
                                <dt class="type-label {{ $muted }}">{{ __('hr_leave.ui.decision_balance.available') }}</dt>
                                <dd>{{ $balanceAmount($balanceFigures['available']) }}</dd>
                            </div>
                            <div>
                                <dt class="type-label {{ $muted }}">{{ __('hr_leave.ui.decision_balance.requested') }}</dt>
                                <dd>{{ $balanceAmount($balanceFigures['requested']) }}</dd>
                            </div>
                            @if ($balanceFigures['pending'] > 0)
                                <div>
                                    <dt class="type-label {{ $muted }}">{{ __('hr_leave.ui.decision_balance.pending_others') }}</dt>
                                    <dd>{{ $balanceAmount($balanceFigures['pending']) }}</dd>
                                </div>
                            @endif
                            <div>
                                <dt class="type-label {{ $muted }}">{{ __('hr_leave.ui.decision_balance.after') }}</dt>
                                <dd @class(['font-semibold', 'text-status-critical' => $balanceFigures['short']]) data-decision-balance-after>
                                    {{ $balanceFigures['short'] ? __('hr_leave.ui.decision_balance.short', ['amount' => $balanceAmount(abs($balanceFigures['after']))]) : $balanceAmount($balanceFigures['after']) }}
                                </dd>
                            </div>
                        </dl>
                    </section>
                @endif
                @if ($this->decisionCoverDuties !== [])
                    {{-- The requester is the named alternative of colleagues away on these dates. Advisory only. --}}
                    <section class="rounded-lg border-s-4 border-secondary-dark bg-secondary-soft/40 px-3 py-2.5 text-sm dark:border-ink dark:bg-surface-2" role="note" data-cover-duty>
                        <p class="flex items-center gap-1.5 font-semibold">
                            <x-tag>{{ __('hr_leave.cover_duty.badge') }}</x-tag>
                            {{ __('hr_leave.cover_duty.title') }}
                        </p>
                        <ul class="mt-1 space-y-0.5">
                            @foreach ($this->decisionCoverDuties as $duty)
                                <li>{{ __('hr_leave.cover_duty.line', [
                                    'name' => $duty['name'],
                                    'status' => __('hr_leave.status.'.$duty['status']),
                                    'from' => \Carbon\Carbon::parse($duty['from'])->format('d-m'),
                                    'to' => \Carbon\Carbon::parse($duty['to'])->format('d-m'),
                                ]) }}</li>
                            @endforeach
                        </ul>
                        <p class="mt-1 text-xs {{ $muted }}">{{ __('hr_leave.cover_duty.advisory') }}</p>
                    </section>
                @endif
                @if ($decision === 'reject')
                    <x-ui.form-textarea wire:model="rejectReason" :label="__('hr_leave.fields.reject_reason')" required maxlength="255" />
                @endif
                @if ($decision !== 'reject' && $this->decisionAlternatives !== null)
                    <div data-decision-alternative>
                        <x-ui.form-select wire:model="decisionAlternative" :label="__('hr_leave.alternative.decision_label')" :placeholder="__('hr_leave.alternative.none')" :help="__('hr_leave.alternative.decision_hint')" searchable>
                            <option value="">{{ __('hr_leave.alternative.none') }}</option>
                            @foreach ($this->decisionAlternatives['choices'] as $optionId => $optionName)
                                <option value="{{ $optionId }}">{{ $optionName }}</option>
                            @endforeach
                        </x-ui.form-select>
                        @if ($this->decisionAlternatives['currentUnavailable'])
                            <p class="form-error" data-decision-alternative-busy>{{ __('hr_leave.alternative.current_unavailable') }}</p>
                        @endif
                    </div>
                @endif
                @error('alternative')
                    <p class="form-error">{{ $message }}</p>
                @enderror
                @error('status')
                    <p class="form-error">{{ $message }}</p>
                @enderror
                @error('reject_reason')
                    <p class="form-error">{{ $message }}</p>
                @enderror
            </div>
        @endif
        <x-slot:actions>
            <x-button type="submit" variant="primary" data-test="confirm-decision">{{ $decision === 'reject' ? __('hr_leave.ui.reject') : __('hr_leave.ui.accept') }}</x-button>
        </x-slot:actions>
    </x-ui.modal>

    <x-ui.modal wire:model="showReviewModal" size="sm" :title="$reviewKind === 'object' ? __('hr_leave.ui.object_title') : __('hr_leave.ui.seen_title')" :description="$reviewKind === 'object' ? __('hr_leave.ui.object_help') : __('hr_leave.ui.seen_help')" submit="review" close="closeReview">
        @if ($showReviewModal)
            <x-ui.form-textarea wire:model="reviewNote" :label="__('hr_leave.ui.note')" :required="$reviewKind === 'object'" maxlength="1000" />
        @endif
        <x-slot:actions>
            <x-button type="submit" variant="primary" data-test="confirm-review">{{ $reviewKind === 'object' ? __('hr_leave.ui.object') : __('hr_leave.ui.mark_seen') }}</x-button>
        </x-slot:actions>
    </x-ui.modal>

    <x-ui.confirm-modal
        wire:model="showDeleteModal"
        :title="__('hr_leave.ui.delete_title')"
        :message="__('hr_leave.ui.delete_message')"
        confirm="delete"
        :confirm-label="__('common.delete')"
        confirm-test="confirm-delete-leave"
    />

    <x-ui.confirm-modal
        wire:model="showCancelModal"
        :title="__('hr_leave.cancel.title')"
        :message="__('hr_leave.cancel.message')"
        confirm="cancel"
        :confirm-label="__('hr_leave.cancel.confirm')"
        confirm-test="confirm-cancel-leave"
    />
</div>
