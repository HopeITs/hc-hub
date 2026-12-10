<?php

use App\Support\BackUrl;
use Flux\Flux;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithFileUploads;
use Modules\Core\Models\City;
use Modules\Core\Models\Program;
use Modules\MediaRequests\Exceptions\InvalidMediaRequestTransition;
use Modules\MediaRequests\Livewire\Concerns\ProofreadsText;
use Modules\MediaRequests\Models\MediaRequest;
use Modules\MediaRequests\Support\MediaCatalog;
use Modules\MediaRequests\Support\MediaLeadTime;
use Modules\MediaRequests\Support\MediaNaming;
use Modules\MediaRequests\Support\MediaRequestFiles;
use Modules\MediaRequests\Support\MediaRequestWorkflow;
use Modules\MediaRequests\Support\MediaTeam;

/*
 * The request form, create and edit, in four steps:
 *
 *   1 service and type   (create only)
 *   2 the questions of that type; follow-ups appear as you answer
 *   3 program, city, short name, needed-by date
 *   4 optional questions, brief, delivery and files
 *
 * Nothing is saved before the last step, and only through
 * MediaRequestWorkflow::submit() / update(). Every rule is checked again on
 * save, so skipping steps in the browser gets nowhere.
 */
new #[Layout('layouts::desk'), Title('media_requests.form.create_title')] class extends Component {
    use ProofreadsText;
    use WithFileUploads;

    #[Locked]
    public ?int $requestId = null;

    public int $step = 1;

    public ?string $service = null;

    public ?string $type = null;

    /** @var array<string, mixed> */
    public array $answers = [];

    public string $programId = '';

    public string $cityId = '';

    public string $requestName = '';

    public string $description = '';

    public string $neededBy = '';

    public string $rushReason = '';

    public string $deliveryChannel = '';

    public string $deliveryContact = '';

    /** Media team only: the request is entered for someone else, who becomes its requester. */
    public string $forEmployeeId = '';

    /** @var array<int, \Livewire\Features\SupportFileUploads\TemporaryUploadedFile> */
    public array $uploads = [];

    /**
     * @return array<int, string>
     */
    protected function proofreadableFields(): array
    {
        return ['description'];
    }

    public function mount(?MediaRequest $mediaRequest = null): void
    {
        if ($mediaRequest?->exists) {
            Gate::authorize('update', $mediaRequest);

            $this->requestId = $mediaRequest->id;
            $this->service = $mediaRequest->service;
            $this->type = $mediaRequest->type;
            $this->answers = $mediaRequest->answers ?? [];
            $this->programId = (string) $mediaRequest->program_id;
            $this->cityId = (string) $mediaRequest->city_id;
            $this->requestName = (string) $mediaRequest->title;
            $this->description = (string) $mediaRequest->description;
            $this->neededBy = (string) $mediaRequest->needed_by?->toDateString();
            $this->rushReason = (string) $mediaRequest->rush_reason;
            $this->deliveryChannel = (string) $mediaRequest->delivery_channel;
            $this->deliveryContact = (string) $mediaRequest->delivery_contact;
            $this->step = 2;

            return;
        }

        Gate::authorize('create', MediaRequest::class);
    }

    /**
     * A type was chosen: that is the choice made, so go on to its questions.
     */
    public function pick(string $service, string $type): void
    {
        if ($this->requestId !== null || ! app(MediaCatalog::class)->isValidType($service, $type)) {
            return;
        }

        if ($service !== $this->service || $type !== $this->type) {
            $this->answers = app(MediaCatalog::class)->defaults($service, $type);
        }

        $this->service = $service;
        $this->type = $type;
        $this->resetErrorBag();
        $this->step = 2;
    }

    public function next(): void
    {
        $this->validateStep($this->step);

        $this->step = min(4, $this->step + 1);
    }

    public function back(): void
    {
        $this->step = max($this->minimumStep(), $this->step - 1);
    }

    /**
     * Jump back to a finished step; never forward past one that is not valid yet.
     */
    public function goTo(int $step): void
    {
        if ($step >= $this->minimumStep() && $step < $this->step) {
            $this->step = $step;
        }
    }

    public function save(): void
    {
        if ($this->step < 4) {
            $this->next();

            return;
        }

        foreach ([1, 2, 3, 4] as $step) {
            if ($step === 1 && $this->requestId !== null) {
                continue;
            }

            try {
                $this->validateStep($step);
            } catch (ValidationException $exception) {
                $this->step = $step;

                throw $exception;
            }
        }

        $user = Auth::user();
        $workflow = app(MediaRequestWorkflow::class);
        $data = $this->payload();

        try {
            if ($this->requestId !== null) {
                $existing = MediaRequest::query()->findOrFail($this->requestId);
                Gate::authorize('update', $existing);

                $request = $workflow->update($existing, $user, $data);
            } else {
                Gate::authorize('create', MediaRequest::class);

                $request = $workflow->submit($user, $data + [
                    'service' => $this->service,
                    'type' => $this->type,
                    'requester_id' => $this->forEmployeeId !== '' ? (int) $this->forEmployeeId : null,
                ]);
            }

            if ($this->uploads !== []) {
                app(MediaRequestFiles::class)->attach($request, $user, 'brief', $this->uploads);
            }
        } catch (AuthorizationException) {
            Flux::toast(variant: 'danger', text: __('media_requests.errors.forbidden'));

            return;
        } catch (InvalidMediaRequestTransition $exception) {
            Flux::toast(variant: 'danger', text: $exception->getMessage());

            return;
        }

        Flux::toast(variant: 'success', text: __($this->requestId !== null ? 'media_requests.toasts.saved' : 'media_requests.toasts.submitted', ['reference' => $request->reference]));

        $this->redirectRoute('media-requests.show', ['mediaRequest' => $request->id], navigate: true);
    }

    /**
     * What the workflow stores: only visible, valid answers.
     *
     * @return array<string, mixed>
     */
    private function payload(): array
    {
        $catalog = app(MediaCatalog::class);
        $answers = $catalog->clean($this->service, $this->type, $this->answers);

        return [
            'item_code' => app(MediaNaming::class)->itemCode((string) $this->service, (string) $this->type, $answers),
            'program_id' => (int) $this->programId,
            'city_id' => (int) $this->cityId,
            'title' => trim($this->requestName),
            'description' => trim($this->description) !== '' ? trim($this->description) : null,
            'answers' => $answers,
            'needed_by' => $this->neededBy,
            'rush_reason' => $this->isRush() ? trim($this->rushReason) : null,
            'delivery_channel' => $this->deliveryChannel !== '' ? $this->deliveryChannel : null,
            'delivery_contact' => trim($this->deliveryContact) !== '' ? trim($this->deliveryContact) : null,
        ];
    }

    private function minimumStep(): int
    {
        return $this->requestId !== null ? 2 : 1;
    }

    private function isRush(): bool
    {
        return app(MediaLeadTime::class)->isRush($this->neededBy, $this->service, $this->type, $this->answers);
    }

    private function validateStep(int $step): void
    {
        $catalog = app(MediaCatalog::class);

        match ($step) {
            1 => $catalog->isValidType($this->service, $this->type)
                ?: throw ValidationException::withMessages(['service' => __('media_requests.errors.pick')]),
            2 => $this->throwMissing($catalog->missing($this->service, $this->type, $this->answers, 'details')),
            3 => $this->validateWhenAndWho(),
            4 => $this->validateExtras($catalog),
            default => null,
        };
    }

    private function validateWhenAndWho(): void
    {
        $this->validate([
            'programId' => ['required', 'integer', 'exists:programs,id'],
            'cityId' => ['required', 'integer', 'exists:cities,id'],
            'requestName' => ['required', 'string', 'max:80', 'regex:'.MediaCatalog::TITLE_PATTERN],
            'neededBy' => ['required', 'date', 'after_or_equal:today', app(MediaLeadTime::class)->workDayRule()],
            'rushReason' => [$this->isRush() ? 'required' : 'nullable', 'string', 'max:1000'],
            'forEmployeeId' => ['nullable', 'integer', 'exists:employees,id'],
        ], [
            'requestName.regex' => __('media_requests.errors.name_english'),
            'rushReason.required' => __('media_requests.errors.reason'),
            'neededBy.after_or_equal' => __('media_requests.errors.date'),
        ], [
            'programId' => __('media_requests.fields.program'),
            'cityId' => __('media_requests.fields.city'),
            'requestName' => __('media_requests.fields.name'),
            'neededBy' => __('media_requests.fields.needed_by'),
            'rushReason' => __('media_requests.fields.rush_reason'),
        ]);
    }

    private function validateExtras(MediaCatalog $catalog): void
    {
        $this->throwMissing($catalog->missing($this->service, $this->type, $this->answers, 'extra'));

        $types = implode(',', \App\Enums\FileType::values());

        $this->validate([
            'description' => ['nullable', 'string', 'max:5000'],
            'deliveryChannel' => ['nullable', 'in:'.implode(',', (array) config('media-requests.delivery_channels'))],
            'deliveryContact' => ['nullable', 'string', 'max:190'],
            'uploads' => ['array', 'max:'.(int) config('media-requests.files.max_per_upload', 10)],
            'uploads.*' => ['file', 'max:'.(int) config('media-requests.files.max_kb', 51200), 'mimes:'.$types],
        ], [], [
            'description' => __('media_requests.fields.description'),
            'deliveryContact' => __('media_requests.fields.delivery_contact'),
        ]);
    }

    /**
     * @param  array<string, string>  $missing
     */
    private function throwMissing(array $missing): void
    {
        if ($missing !== []) {
            throw ValidationException::withMessages(
                collect($missing)->mapWithKeys(fn (string $message, string $key): array => ['answers.'.$key => $message])->all()
            );
        }
    }
};
?>

@php
    $catalog = app(MediaCatalog::class);
    $leadTime = app(MediaLeadTime::class);
    $team = app(MediaTeam::class);
    $editing = $requestId !== null;
    $heading = $editing ? __('media_requests.form.edit_title') : __('media_requests.form.create_title');
    $back = $editing ? route('media-requests.show', $requestId) : route('media-requests.index');
    $steps = [1 => 'service', 2 => 'details', 3 => 'when', 4 => 'extras'];
    $earliest = $service !== null ? $leadTime->earliest($service, $type, $answers) : null;
    $rush = $service !== null && $leadTime->isRush($neededBy, $service, $type, $answers);
    // Phase 7 (UI_SWITCH_MEDIA): the save bar on hc-hr's own <x-button>.
    $hcLook = (bool) config('ui-switch.media');
@endphp

<section class="@container/form flex flex-col gap-5" data-media-request-form>
    <x-ui.detail-header
        :back="BackUrl::for($back)"
        :breadcrumbs="[
            ['label' => __('media_requests.title'), 'url' => route('media-requests.index')],
            ['label' => $heading],
        ]"
        :title="$heading"
    />

    <div class="wizard-card">
        <div class="wizard-card-steps">
            @php
                $stepItems = [];
                foreach ($steps as $number => $key) {
                    if ($editing && $number === 1) {
                        continue;
                    }

                    $stepItems[] = [
                        'number' => $editing ? $number - 1 : $number,
                        'label' => __('media_requests.form.steps.'.$key),
                        'state' => $number < $step ? 'done' : ($number === $step ? 'current' : 'todo'),
                        'action' => 'goTo('.$number.')',
                        'test' => 'form-step-'.$number,
                    ];
                }
            @endphp

            <x-ui.step-indicator :label="__('media_requests.form.steps_label')" :steps="$stepItems" data-test="form-steps" />
        </div>

        <form wire:submit="save" novalidate>
            <div class="wizard-card-body wizard-in flex flex-col gap-5" wire:key="wizard-step-{{ $step }}">
                @if ($step === 1)
                    @include('media-requests::pages.requests._form-service', ['catalog' => $catalog])
                @elseif ($step === 2)
                    @include('media-requests::pages.requests._form-details', ['catalog' => $catalog])
                @elseif ($step === 3)
                    @include('media-requests::pages.requests._form-when', ['catalog' => $catalog, 'team' => $team, 'earliest' => $earliest, 'rush' => $rush, 'leadTime' => $leadTime, 'editing' => $editing])
                @else
                    @include('media-requests::pages.requests._form-extras', ['catalog' => $catalog])
                @endif
            </div>

            <x-ui.save-bar :watch="['service', 'type', 'answers', 'programId', 'cityId', 'requestName', 'description', 'neededBy', 'rushReason', 'deliveryChannel', 'deliveryContact']">
                @if ($hcLook)
                    {{-- hc-hr: cancel and back outlined, the one forward step on the red button; words only, no arrows. --}}
                    <x-button variant="outline" :href="$back">{{ __('common.cancel') }}</x-button>
                    @if ($step > ($editing ? 2 : 1))
                        <x-button variant="outline" wire:click="back" data-test="form-back">{{ __('common.back') }}</x-button>
                    @endif
                    @if ($step > 1 || $editing)
                        @if ($step < 4)
                            <x-button type="submit" class="ms-auto min-w-44" target="save" data-test="form-next">{{ __('common.next') }}</x-button>
                        @else
                            <x-button type="submit" icon="check" class="ms-auto min-w-44" target="save,uploads" data-test="form-save">{{ __($editing ? 'media_requests.form.save' : 'media_requests.form.send') }}</x-button>
                        @endif
                    @endif
                @else
                <x-ui.button :href="$back" wire:navigate>{{ __('common.cancel') }}</x-ui.button>
                @if ($step > ($editing ? 2 : 1))
                    <x-ui.button type="button" wire:click="back" icon="arrow-left" class="[&_svg]:rtl:-scale-x-100" data-test="form-back">{{ __('common.back') }}</x-ui.button>
                @endif
                @if ($step > 1 || $editing)
                    @if ($step < 4)
                        <x-ui.button type="submit" tone="primary" icon-trailing="arrow-right" class="ms-auto min-w-44 [&_svg]:rtl:-scale-x-100" wire:loading.attr="disabled" wire:target="save" data-test="form-next">{{ __('common.next') }}</x-ui.button>
                    @else
                        <x-ui.button type="submit" tone="primary" icon="check" class="ms-auto min-w-44" wire:loading.attr="disabled" wire:target="save,uploads" data-test="form-save">{{ __($editing ? 'media_requests.form.save' : 'media_requests.form.send') }}</x-ui.button>
                    @endif
                @endif
                @endif
            </x-ui.save-bar>
        </form>
    </div>
</section>
