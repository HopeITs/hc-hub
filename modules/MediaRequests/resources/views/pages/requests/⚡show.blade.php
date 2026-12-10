<?php

use App\Models\Activity;
use App\Support\BackUrl;
use Flux\Flux;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithFileUploads;
use Modules\MediaRequests\Enums\MediaRequestStatus;
use Modules\MediaRequests\Exceptions\InvalidMediaRequestTransition;
use Modules\MediaRequests\Livewire\Concerns\ProofreadsText;
use Modules\MediaRequests\Models\MediaRequest;
use Modules\MediaRequests\Support\MediaLeadTime;
use Modules\MediaRequests\Support\MediaNaming;
use Modules\MediaRequests\Support\MediaRequestFiles;
use Modules\MediaRequests\Support\MediaRequestWorkflow;
use Modules\MediaRequests\Support\MediaTeam;

/*
 * One request: who holds it, the facts and answers, its files, the
 * conversation, the history, and exactly the steps this person may take now.
 *
 * Every step calls MediaRequestWorkflow, which checks the policy for this
 * request and status itself; the @can in the view only decides what to show.
 * A step taken on a stale screen, or one the person may not take, ends in a
 * message and a refresh, never an error page.
 */
new #[Layout('layouts::desk'), Title('media_requests.show.title')] class extends Component {
    use ProofreadsText;
    use WithFileUploads;

    /** The policy ability each workflow step needs. */
    private const array Abilities = [
        'approveProgram' => 'approveProgram',
        'approveMedia' => 'approveMedia',
        'assign' => 'assign',
        'claim' => 'claim',
        'start' => 'start',
        'shareDraft' => 'work',
        'sendResult' => 'work',
        'approveInternal' => 'reviewInternal',
        'returnToDesigner' => 'reviewInternal',
        'approveResult' => 'reviewResult',
        'requestChanges' => 'reviewResult',
        'markReady' => 'markReady',
        'deliver' => 'deliver',
        'approveText' => 'reviewText',
        'publish' => 'publish',
        'askInfo' => 'askInfo',
        'reply' => 'reply',
        'reject' => 'reject',
        'hold' => 'hold',
        'resume' => 'resume',
        'cancel' => 'cancel',
        'nudge' => 'nudge',
    ];

    /** Steps taken with one click: nothing to ask. */
    private const array OneClick = ['claim', 'start', 'approveInternal', 'approveResult', 'markReady', 'resume', 'nudge'];

    /** Fields each dialog shows that the workflow reports under another key. */
    private const array ErrorKeys = ['archive_link' => 'archiveLink'];

    #[Locked]
    public int $requestId;

    /** The step whose dialog is open. */
    #[Locked]
    public ?string $step = null;

    public bool $showStepModal = false;

    public string $note = '';

    public string $link = '';

    public string $priority = 'normal';

    public string $plannedFor = '';

    public string $assigneeId = '';

    public string $archiveLink = '';

    public string $archiveName = '';

    public string $postText = '';

    /** @var list<string> */
    public array $checks = [];

    /** @var array<int, \Livewire\Features\SupportFileUploads\TemporaryUploadedFile> */
    public array $files = [];

    public string $body = '';

    /**
     * @return array<int, string>
     */
    protected function proofreadableFields(): array
    {
        return ['postText'];
    }

    protected function mayProofread(): bool
    {
        return $this->step === 'approveText' && Gate::allows('reviewText', $this->record);
    }

    public function mount(MediaRequest $mediaRequest): void
    {
        Gate::authorize('view', $mediaRequest);

        $this->requestId = $mediaRequest->id;
    }

    #[Computed]
    public function record(): MediaRequest
    {
        return MediaRequest::query()
            ->with(['requester', 'assignee', 'program', 'city', 'comments.author'])
            ->findOrFail($this->requestId);
    }

    /**
     * The reason, question or change request that applies now, read from the
     * latest matching activity: the rejection reason, the question a needs-info
     * request waits on, or the changes asked for while the work is back in progress.
     *
     * @return array{kind: string, note: string, by: ?string}|null
     */
    #[Computed]
    public function sideNote(): ?array
    {
        $record = $this->record;

        [$kind, $events] = match ($record->status) {
            MediaRequestStatus::Rejected => ['rejected', ['media_request.rejected']],
            MediaRequestStatus::NeedsInfo => ['info_requested', ['media_request.info_requested']],
            MediaRequestStatus::InProgress => ['changes_requested', ['media_request.changes_requested', 'media_request.result_sent']],
            default => [null, []],
        };

        if ($kind === null) {
            return null;
        }

        $activity = Activity::query()
            ->with('actor')
            ->where('subject_type', $record->getMorphClass())
            ->where('subject_id', $record->id)
            ->whereIn('event', $events)
            ->latest('id')
            ->first();

        $note = trim((string) ($activity?->properties['note'] ?? ''));

        if ($activity === null || $activity->event !== 'media_request.'.$kind || $note === '') {
            return null;
        }

        return ['kind' => $kind, 'note' => $note, 'by' => $activity->actor?->name];
    }

    /**
     * Take a step: one click runs it, the others open their dialog first.
     */
    public function act(string $step): void
    {
        $this->guard(function () use ($step): void {
            abort_unless(isset(self::Abilities[$step]), 404);
            Gate::authorize(self::Abilities[$step], $this->record);

            if (in_array($step, self::OneClick, true)) {
                $this->perform($step);

                return;
            }

            $this->openStep($step);
        });
    }

    public function takeStep(): void
    {
        $step = (string) $this->step;

        $this->guard(function () use ($step): void {
            abort_unless(isset(self::Abilities[$step]), 404);
            Gate::authorize(self::Abilities[$step], $this->record);

            $this->perform($step);
        });
    }

    public function closeStep(): void
    {
        $this->showStepModal = false;
        $this->step = null;
        $this->resetErrorBag();
    }

    public function sendComment(): void
    {
        $this->guard(function (): void {
            app(MediaRequestWorkflow::class)->comment($this->record, Auth::user(), $this->body);

            $this->body = '';
            unset($this->record);
            Flux::toast(variant: 'success', text: __('media_requests.toasts.comment_sent'));
        });
    }

    /**
     * Open the dialog of a step with what it can already fill in.
     */
    private function openStep(string $step): void
    {
        $record = $this->record;
        $this->resetErrorBag();
        $this->reset(['note', 'link', 'files', 'checks', 'archiveLink', 'archiveName', 'postText', 'assigneeId']);

        $this->priority = $record->priority ?? 'normal';
        $this->plannedFor = $this->suggestedDate($record);

        if ($step === 'approveMedia') {
            $this->assigneeId = (string) (app(MediaTeam::class)->suggestedAssignee($record)?->employee_id ?? '');
        }

        if ($step === 'deliver' && ! $record->isPack()) {
            $this->archiveName = app(MediaNaming::class)->archiveName($record);
        }

        if ($step === 'approveText') {
            $this->postText = (string) ($record->answer('finalText') ?? $record->answer('postText') ?? '');
        }

        $this->step = $step;
        $this->showStepModal = true;
    }

    /**
     * The planned day cannot be in the past: a late request starts at the earliest day the team can do it.
     */
    private function suggestedDate(MediaRequest $record): string
    {
        $planned = ($record->planned_for ?? $record->needed_by)?->toDateString();

        if ($planned !== null && $planned >= today()->toDateString()) {
            return $planned;
        }

        return app(MediaLeadTime::class)->earliest($record->service, $record->type, $record->answers ?? [])?->toDateString() ?? today()->toDateString();
    }

    /**
     * The team for this request's field first, the media managers last.
     *
     * @return Collection<int, \Modules\Core\Models\User>
     */
    #[Computed]
    public function assignees(): Collection
    {
        $team = app(MediaTeam::class);
        $members = $team->membersFor($team->specialty($this->record->service, $this->record->type), $this->record);

        return $members->reject(fn ($member): bool => $team->canManage($member))->whenEmpty(fn () => $members)->values();
    }

    private function perform(string $step): void
    {
        $workflow = app(MediaRequestWorkflow::class);
        $user = Auth::user();
        $record = $this->record;
        $note = $this->note;

        match ($step) {
            'approveProgram' => $workflow->approveProgram($record, $user, $note),
            'approveMedia' => $workflow->approveMedia($record, $user, $this->priority, $this->plannedFor !== '' ? $this->plannedFor : null, $this->assigneeId !== '' ? (int) $this->assigneeId : null),
            'assign' => $workflow->assign($record, $user, (int) $this->assigneeId),
            'claim' => $workflow->claim($record, $user),
            'start' => $workflow->start($record, $user),
            'shareDraft' => $this->shareWithFiles($record, $user, 'draft'),
            'sendResult' => $this->shareWithFiles($record, $user, 'result'),
            'approveInternal' => $workflow->approveInternal($record, $user),
            'returnToDesigner' => $workflow->returnToDesigner($record, $user, $note),
            'approveResult' => $workflow->approveResult($record, $user),
            'requestChanges' => $workflow->requestChanges($record, $user, $note),
            'markReady' => $workflow->markReady($record, $user),
            'deliver' => $workflow->deliver($record, $user, $this->archiveLink !== '' ? $this->archiveLink : null, $this->archiveName !== '' ? $this->archiveName : null),
            'approveText' => $workflow->approveText($record, $user, $this->postText),
            'publish' => $workflow->publish($record, $user, $this->link),
            'askInfo' => $workflow->askInfo($record, $user, $note),
            'reply' => $workflow->reply($record, $user, $note),
            'reject' => $workflow->reject($record, $user, $note),
            'hold' => $workflow->hold($record, $user, $note),
            'resume' => $workflow->resume($record, $user),
            'cancel' => $workflow->cancel($record, $user, $note),
            'nudge' => $workflow->nudge($record, $user),
        };

        $this->closeStep();
        $this->reset(['note', 'link', 'files', 'checks', 'archiveLink', 'archiveName', 'postText', 'assigneeId']);
        unset($this->record);

        Flux::toast(variant: 'success', text: $step === 'nudge'
            ? __('media_requests.toasts.nudged')
            : __('media_requests.toasts.moved', ['status' => $this->record->status->label($this->record->type)]));
    }

    /**
     * A draft or a result: the link, stored files, or both. The pre-send
     * checklist of a design or a LinkedIn post is ticked first.
     *
     * @param  'draft'|'result'  $group
     */
    private function shareWithFiles(MediaRequest $record, $user, string $group): void
    {
        $this->validate([
            'link' => ['nullable', 'url:http,https', 'max:500', 'required_without:files'],
            'files' => ['array', 'max:'.(int) config('media-requests.files.max_per_upload', 10)],
        ], [
            'link.required_without' => __('media_requests.errors.link_or_file'),
        ], [
            'link' => __('media_requests.fields.link'),
        ]);

        $missing = array_diff(array_keys($this->checklist), $this->checks);

        if ($group === 'result' && $missing !== []) {
            throw ValidationException::withMessages(['checks' => __('media_requests.errors.checklist')]);
        }

        $names = $this->files === [] ? [] : app(MediaRequestFiles::class)->attach($record, $user, $group, $this->files);
        $workflow = app(MediaRequestWorkflow::class);
        $link = $this->link !== '' ? $this->link : null;
        $note = $this->note !== '' ? $this->note : null;

        $group === 'draft'
            ? $workflow->shareDraft($record, $user, $link, $names, $note)
            : $workflow->sendResult($record, $user, $link, $names, $note);
    }

    /**
     * What to check before a design or a LinkedIn post's photos go out: key => label.
     *
     * @return array<string, string>
     */
    #[Computed]
    public function checklist(): array
    {
        $record = $this->record;

        return match (true) {
            $record->isLinkedIn() => ['logo' => __('media_requests.checklist.logo'), 'photos' => __('media_requests.checklist.photos')],
            $record->service === '001' => [
                'text' => __('media_requests.checklist.text'),
                'logo' => __('media_requests.checklist.logo'),
                'facts' => __('media_requests.checklist.facts'),
                'versions' => __('media_requests.checklist.versions'),
            ],
            default => [],
        };
    }

    /**
     * Run one thing the person asked for and turn the ways it can fail into a message.
     */
    private function guard(\Closure $action): void
    {
        $this->resetErrorBag();

        try {
            $action();
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages(
                collect($exception->errors())->mapWithKeys(fn (array $messages, string $key): array => [self::ErrorKeys[$key] ?? $key => $messages])->all()
            );
        } catch (InvalidMediaRequestTransition $exception) {
            $this->refreshAfterFailure(__('media_requests.errors.stale'));
        } catch (AuthorizationException) {
            $this->refreshAfterFailure(__('media_requests.errors.forbidden'));
        }
    }

    private function refreshAfterFailure(string $message): void
    {
        $this->closeStep();
        unset($this->record);
        Flux::toast(variant: 'danger', text: $message);
    }
};
?>

@use('Modules\MediaRequests\Support\MediaCatalog')

@php
    $r = $this->record;
    $catalog = app(MediaCatalog::class);
    $naming = app(MediaNaming::class);
    $team = app(MediaTeam::class);
    $date = fn (?\DateTimeInterface $value): string => $value?->translatedFormat(__('formats.date')) ?? '—';
    $serviceKey = $catalog->serviceKey($r->service);
    $chipTone = match (true) {
        $r->status === \Modules\MediaRequests\Enums\MediaRequestStatus::Cancelled => 'neutral',
        default => ['wait' => 'neutral', 'work' => 'active', 'attn' => 'warn', 'done' => 'good', 'stop' => 'critical'][$r->status->tone()] ?? 'neutral',
    };
    $owner = $r->owner();
    $holder = match ($owner) {
        'assignee' => $r->assignee?->name,
        'requester' => $r->requester?->name,
        'program_manager' => $team->programApprover($r->program)?->name,
        default => null,
    };
    $user = auth()->user();
    $hasMenu = Gate::any(['assign', 'askInfo', 'hold', 'nudge'], $r);
    $hasDanger = Gate::any(['reject', 'cancel'], $r);
    // Phase 7 (UI_SWITCH_MEDIA): the status and the actions on hc-hr's own <x-status> and <x-button>.
    $hcLook = (bool) config('ui-switch.media');
@endphp

<section class="wizard-in @container/record flex flex-col gap-5" data-media-request="{{ $r->id }}">
    <x-ui.detail-header
        :back="BackUrl::for(route('media-requests.index'))"
        :breadcrumbs="[
            ['label' => __('media_requests.title'), 'url' => route('media-requests.index')],
            ['label' => $r->reference],
        ]"
        :title="$r->reference"
        :subtitle="$naming->displayName($r)"
    >
        <x-slot:meta>
            @if ($hcLook)
                <x-status :tone="$r->status->tone()" :label="$r->status->label($r->type)" data-test="request-status" />
            @else
                <x-ui.chip :tone="$chipTone" data-test="request-status">{{ $r->status->label($r->type) }}</x-ui.chip>
            @endif
            <span data-test="request-holder">
                @if ($owner !== null)
                    {{ __('media_requests.show.with', ['who' => $holder ?? __('media_requests.owners.'.$owner)]) }}
                @else
                    {{ __('media_requests.show.closed') }}
                @endif
            </span>
            <span>{{ __('media_requests.services.'.$serviceKey) }} · {{ __('media_requests.types.'.$r->type) }}</span>
            @if ($r->needed_by)
                <span class="tabular-nums">{{ __('media_requests.fields.needed_by') }}: {{ $date($r->needed_by) }}</span>
            @endif
        </x-slot:meta>

        <x-slot:actions>
            @can('update', $r)
                @if ($hcLook)
                    <x-button variant="outline" icon="pen" :href="route('media-requests.edit', $r)" data-test="edit-request">{{ __('media_requests.actions.edit') }}</x-button>
                @else
                    <x-ui.button icon="pencil-square" :href="route('media-requests.edit', $r)" wire:navigate data-test="edit-request">{{ __('media_requests.actions.edit') }}</x-ui.button>
                @endif
            @endcan
        </x-slot:actions>

        @if ($hasMenu)
            <x-slot:menu>
                @can('assign', $r)
                    <flux:menu.item icon="user-plus" wire:click="act('assign')" data-test="act-assign">{{ __($r->assignee_id ? 'media_requests.steps.assign.reassign' : 'media_requests.steps.assign.title') }}</flux:menu.item>
                @endcan
                @can('askInfo', $r)
                    <flux:menu.item icon="question-mark-circle" wire:click="act('askInfo')" data-test="act-askInfo">{{ __('media_requests.steps.askInfo.title') }}</flux:menu.item>
                @endcan
                @can('hold', $r)
                    <flux:menu.item icon="pause" wire:click="act('hold')" data-test="act-hold">{{ __('media_requests.steps.hold.title') }}</flux:menu.item>
                @endcan
                @can('nudge', $r)
                    <flux:menu.item icon="bell-alert" wire:click="act('nudge')" data-test="act-nudge">{{ __('media_requests.steps.nudge.title') }}</flux:menu.item>
                @endcan
            </x-slot:menu>
        @endif

        @if ($hasDanger)
            <x-slot:menuDanger>
                @can('reject', $r)
                    <flux:menu.item variant="danger" icon="no-symbol" wire:click="act('reject')" data-test="act-reject">{{ __('media_requests.steps.reject.title') }}</flux:menu.item>
                @endcan
                @can('cancel', $r)
                    <flux:menu.item variant="danger" icon="x-mark" wire:click="act('cancel')" data-test="act-cancel">{{ __('media_requests.steps.cancel.title') }}</flux:menu.item>
                @endcan
            </x-slot:menuDanger>
        @endif
    </x-ui.detail-header>

    @if ($team->onSite($r) && $r->city && $r->isOpen())
        @php
            $coverNames = \Modules\Core\Models\City::query()->whereIn('slug', $team->areaTeams($r))->get()
                ->sortBy(fn ($city): int|false => array_search(strtoupper($city->slug), $team->areaTeams($r), true))
                ->map(fn ($city): string => $city->name)->implode(' / ');
            $canPlace = Gate::any(['assign', 'approveMedia'], $r);
            $isRequester = $user->employee_id !== null && $user->employee_id === $r->requester_id;
        @endphp
        @if ($team->underAgreement($r))
            <x-ui.alert tone="warning" data-test="coverage-agreement">{{ __('media_requests.coverage.agreement', ['city' => $r->city->name]) }}</x-ui.alert>
        @elseif ($canPlace && $team->members()->doesntContain(fn ($member): bool => $team->coversArea($member, $r)))
            <x-ui.alert tone="warning" data-test="coverage-none">{{ __('media_requests.coverage.none', ['city' => $r->city->name, 'teams' => $coverNames]) }}</x-ui.alert>
        @elseif ($canPlace || $isRequester)
            <x-ui.alert tone="info" data-test="coverage-note">{{ __('media_requests.coverage.note', ['city' => $r->city->name, 'teams' => $coverNames]) }}</x-ui.alert>
        @endif
    @endif

    @if ($this->sideNote)
        <x-ui.alert :tone="$this->sideNote['kind'] === 'rejected' ? 'danger' : 'warning'" :title="__('media_requests.show.note.'.$this->sideNote['kind'])" data-test="side-note">
            <p class="whitespace-pre-line">{{ $this->sideNote['note'] }}</p>
            @if ($this->sideNote['by'])
                <p class="mt-1 text-xs">{{ __('media_requests.show.note.by', ['who' => $this->sideNote['by']]) }}</p>
            @endif
        </x-ui.alert>
    @endif

    <div class="grid gap-5 @4xl/record:grid-cols-3">
        <div class="flex min-w-0 flex-col gap-5 @4xl/record:col-span-2">
            @include('media-requests::pages.requests._show-facts', ['r' => $r, 'date' => $date, 'catalog' => $catalog])
            @include('media-requests::pages.requests._show-answers', ['r' => $r, 'catalog' => $catalog])
            @include('media-requests::pages.requests._show-files', ['r' => $r])
            @include('media-requests::pages.requests._show-discussion', ['r' => $r])
        </div>

        <div class="flex min-w-0 flex-col gap-5">
            @include('media-requests::pages.requests._show-actions', ['r' => $r, 'owner' => $owner, 'holder' => $holder])
        </div>
    </div>

    <x-ui.panel :title="__('media_requests.show.history')">
        <div class="p-4">
            <livewire:activity.timeline :subjects="['media_request' => [$r->id]]" :key="'media-request-activity-'.$r->id" />
        </div>
    </x-ui.panel>

    <x-ui.modal wire:model="showStepModal" size="md" :title="$step !== null ? __('media_requests.steps.'.$step.'.title') : ''" :description="$step !== null ? __('media_requests.steps.'.$step.'.intro') : null" submit="takeStep" close="closeStep">
        @if ($showStepModal && $step !== null)
            @include('media-requests::pages.requests._show-step-modal', ['r' => $r, 'step' => $step])
        @endif
    </x-ui.modal>
</section>
