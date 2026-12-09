<?php

use Flux\Flux;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Renderless;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithFileUploads;
use Modules\Hr\Actions\Contracts\ReservePosition;
use Modules\Hr\Actions\Employees\DeleteEmployee;
use Modules\Hr\Livewire\Concerns\Employees\ManagesEmployeeForm;
use Modules\Hr\Livewire\Concerns\Employees\PicksDraftPosition;
use Modules\Hr\Models\Employee;
use Modules\Hr\Models\RecruitmentJobOffer;
use Modules\Hr\Support\Employees\HrAccess;

/*
| The employee record form, as in HR: a Profile tab and a Contact tab. A new
| record's first save stays here and offers to hold a position with a draft
| contract; both answers open the record's edit page. Saving an existing
| record stays on the tab it was saved from.
*/
new #[Layout('layouts::desk'), Title('hr_employees.titles.form')] class extends Component {
    use ManagesEmployeeForm;
    use PicksDraftPosition;
    use WithFileUploads;

    /** Whether the record being edited is still a draft. */
    #[Locked]
    public bool $isDraft = true;

    /** Opened as "New employee": the first save leads to the draft-position step. */
    #[Locked]
    public bool $isNew = false;

    /** One token per opened form: a double submit of a new record creates one employee. */
    #[Locked]
    public string $submissionToken = '';

    public bool $showDiscardModal = false;

    #[Locked]
    public bool $showDraftPrompt = false;

    public function mount(?Employee $employee = null): void
    {
        if ($employee?->exists) {
            Gate::authorize('update', $employee);
        } else {
            Gate::authorize('create', Employee::class);
            $employee = null;
        }

        $this->fillEmployeeForm($employee);
        $this->isNew = $employee === null;
        $this->isDraft = $employee === null || $employee->isDraft();
        $this->submissionToken = (string) Str::uuid();
    }

    public function save(): void
    {
        $this->saveRecord(complete: true);
    }

    public function saveAsDraft(): void
    {
        abort_unless($this->isDraft, 403);

        $this->saveRecord(complete: false);
    }

    /**
     * Called by the page every few seconds while a draft has unsaved typing.
     *
     * @return array{status: string, message?: string, url?: string}
     */
    #[Renderless]
    public function autosaveDraft(): array
    {
        if (! $this->isDraft || $this->showDraftPrompt) {
            return ['status' => 'complete'];
        }

        abort_unless(auth()->user()->can($this->employeeId === null ? 'employees.create' : 'employees.update'), 403);

        if ($this->employeeId === null && ! HrAccess::canAccessCity(auth()->user(), (int) ($this->form['city_id'] ?? 0))) {
            return ['status' => 'incomplete'];
        }

        $result = Cache::lock($this->submissionKey().':lock', 30)->get(function (): array {
            $this->adoptCreatedRecord();

            return $this->autosaveSilently(fn (): Employee => $this->persistEmployee(complete: false, withPhoto: false));
        });

        if ($result === false) {
            return ['status' => 'busy'];
        }

        if ($result['status'] === 'saved') {
            Cache::put($this->submissionKey(), $this->employeeId, now()->addDay());

            // The autosave leaves the photo out, so a chosen photo keeps the leave guard armed until a real save stores it.
            if ($this->photo === null) {
                $this->dispatch('unsaved-saved');
            }
        }

        return $result;
    }

    public function removePhoto(): void
    {
        $this->photo = null;
        $this->resetValidation('photo');
    }

    public function discardDraft(): void
    {
        abort_unless($this->isDraft && $this->employeeId !== null, 403);

        app(DeleteEmployee::class)->handle(Employee::query()->findOrFail($this->employeeId), discardDraft: true);

        Flux::toast(variant: 'success', text: __('hr_employees.toasts.draft_discarded'));

        $this->redirectRoute('hr.employees.index', ['view' => 'incomplete'], navigate: true);
    }

    /**
     * The step after a new record's first save: hold a position with a
     * draft contract (ReservePosition), then open the record.
     */
    public function createDraftAndContinue(): void
    {
        abort_unless($this->showDraftPrompt && $this->employeeId !== null, 403);

        $employee = Employee::query()->findOrFail($this->employeeId);

        if (! $this->draftCityIsEditable()) {
            $this->draftCityId = (string) $employee->city_id;
        }

        $this->validate(['draftPositionId' => ['required', 'integer']], [], ['draftPositionId' => __('hr_employees.fields.position')]);

        app(ReservePosition::class)->handle(
            $employee,
            (int) $this->draftPositionId,
            $this->draftCityId === '' ? null : (int) $this->draftCityId,
            $this->draftProgramId === '' ? null : (int) $this->draftProgramId,
        );

        Flux::toast(variant: 'success', text: __('hr_employees.toasts.position_reserved'));

        $this->redirectRoute('hr.employees.edit', $employee->id, navigate: true);
    }

    public function skipDraft(): void
    {
        abort_unless($this->employeeId !== null, 403);

        $this->redirectRoute('hr.employees.edit', $this->employeeId, navigate: true);
    }

    /** Only a nationwide HR role holds a position in another city (as in HR). */
    public function draftCityIsEditable(): bool
    {
        return HrAccess::cityIds(auth()->user()) === null;
    }

    protected function saveRecord(bool $complete): void
    {
        try {
            $employee = Cache::lock($this->submissionKey().':lock', 30)->block(10, function () use ($complete): Employee {
                $this->adoptCreatedRecord();

                return $this->persistEmployee($complete);
            });
        } catch (LockTimeoutException) {
            Flux::toast(text: __('hr_employees.form.save_in_progress'));

            return;
        }

        Cache::put($this->submissionKey(), $employee->id, now()->addDay());
        $this->isDraft = $employee->isDraft();
        $this->dispatch('unsaved-saved');

        Flux::toast(variant: 'success', text: $complete ? __('hr_employees.toasts.saved_complete') : __('hr_employees.toasts.saved_draft'));

        if ($this->isNew) {
            $this->activeTab = 'information';
            $this->draftCityId = (string) $employee->city_id;
            $this->draftProgramId = '';
            $this->draftPositionId = '';
            $this->showDraftPrompt = true;
        }
    }

    /**
     * A second submit of the same new form edits the record the first one
     * created instead of creating another.
     */
    protected function adoptCreatedRecord(): void
    {
        if ($this->employeeId === null && ($id = Cache::get($this->submissionKey()))) {
            $this->employeeId = (int) $id;
        }
    }

    protected function submissionKey(): string
    {
        return 'hr-employee-form:'.auth()->id().':'.sha1($this->submissionToken);
    }
};
?>

@use('App\Support\BackUrl')
@use('Modules\Hr\Actions\Employees\CreateEmployeeAccount')
@use('Modules\Hr\Models\Checklist')
@use('Modules\Hr\Support\Entitlements\Entitlements')

@php
    $editing = $employeeId !== null && ! $isNew;
    $saved = $employeeId !== null;
    $title = $editing ? __('hr_employees.form.edit_title') : __('hr_employees.form.create_title');
    $cities = $this->formCityOptions();
    $filled = fn (string ...$fields): bool => collect($fields)->every(fn (string $field): bool => trim((string) ($form[$field] ?? '')) !== '');
    $checklist = [
        'to_save_draft' => [
            ['key' => 'names', 'label' => __('hr_employees.form.names'), 'done' => $filled('first_name_ar', 'first_name_en', 'last_name_ar', 'last_name_en', 'father_name_ar', 'father_name_en', 'mother_name_ar', 'mother_name_en'), 'tab' => 'information'],
            ['key' => 'city', 'label' => __('common.city'), 'done' => $filled('city_id'), 'tab' => 'information'],
            ['key' => 'national_number', 'label' => __('hr_employees.fields.national_number'), 'done' => $filled('national_number'), 'tab' => 'information'],
            ['key' => 'username', 'label' => __('hr_employees.fields.username'), 'done' => $filled('username'), 'tab' => 'contact'],
        ],
        'to_complete' => [
            ['key' => 'gender', 'label' => __('hr_employees.fields.gender'), 'done' => $filled('gender'), 'tab' => 'information'],
            ['key' => 'marital_status', 'label' => __('hr_employees.fields.marital_status'), 'done' => $filled('marital_status'), 'tab' => 'information'],
        ],
    ];
    $workEmail = trim((string) ($form['username'] ?? '')) === '' ? CreateEmployeeAccount::DOMAIN : strtolower(trim((string) $form['username'])).CreateEmployeeAccount::DOMAIN;

    /*
     * HR's section list. Profile and Contact are edited by this form; the
     * other HR sections embed their own component once the record is saved
     * (locked before that), each shown only to who may see it on the record.
     * The hub's extra sections (leave, ID card, access, journeys) follow.
     */
    $linked = $editing && filled($form['username'] ?? null);
    $record = $linked ? Employee::query()->select(['id', 'city_id', 'is_active'])->find($employeeId) : null;
    $user = auth()->user();
    $mayViewRecords = $record !== null && Gate::allows('viewRecords', $record);
    $hrInScope = $record !== null && HrAccess::is($user, 'HR', 'super-admin') && HrAccess::canAccessCity($user, $record->city_id) && Gate::allows('update', $record);
    $sections = collect([
        ['key' => 'information', 'icon' => 'user'],
        ['key' => 'contact', 'icon' => 'contact'],
        ['key' => 'education', 'icon' => 'education', 'component' => 'records', 'kind' => 'education', 'visible' => ! $linked || ($mayViewRecords && $hrInScope)],
        ['key' => 'courses', 'icon' => 'courses', 'component' => 'records', 'kind' => 'course', 'visible' => ! $linked || ($mayViewRecords && $hrInScope)],
        ['key' => 'experience', 'icon' => 'experience', 'component' => 'records', 'kind' => 'experience', 'visible' => ! $linked || ($mayViewRecords && $hrInScope)],
        ['key' => 'relatives', 'icon' => 'relatives', 'component' => 'family', 'kind' => 'relative', 'visible' => ! $linked || $hrInScope],
        ['key' => 'badges', 'icon' => 'badges', 'component' => 'badges', 'visible' => $record !== null && Gate::allows('viewProfileBadges', $record)],
        ['key' => 'checklist', 'icon' => 'checklist', 'component' => 'equipment', 'kind' => 'checklist', 'visible' => ! $linked || Gate::allows('manage', [Checklist::class, $record])],
        ['key' => 'attachments', 'icon' => 'attachment', 'component' => 'family', 'kind' => 'attachment', 'visible' => ! $linked || $hrInScope],
        ['key' => 'items', 'icon' => 'items', 'component' => 'equipment', 'kind' => 'items', 'visible' => ! $linked || Gate::allows('manage', [Checklist::class, $record])],
        ['key' => 'contracts_history', 'icon' => 'contracts', 'component' => 'contracts', 'visible' => ! $linked || $mayViewRecords],
        ['key' => 'leave', 'icon' => 'calendar-days', 'tab' => 'leave', 'visible' => $mayViewRecords],
        ['key' => 'card', 'icon' => 'identification', 'tab' => 'card', 'visible' => $record !== null && Gate::allows('viewCard', $record)],
        ['key' => 'entitlements', 'icon' => 'key', 'component' => 'entitlements', 'visible' => $record !== null && app(Entitlements::class)->canAssign($user, $record)],
        ['key' => 'journeys', 'icon' => 'map', 'component' => 'journeys', 'visible' => $hrInScope],
    ])
        ->filter(fn (array $section): bool => $section['visible'] ?? true)
        ->map(fn (array $section): array => $section + [
            'title' => __('hr_employees.form.sections.'.$section['key']),
            'href' => isset($section['tab']) && $linked ? route('hr.employees.show', ['employee' => $form['username'], 'tab' => $section['tab']]) : null,
            'locked' => ! in_array($section['key'], ['information', 'contact'], true) && ! $linked,
        ])
        ->values();
    $embedded = $linked ? $sections->first(fn (array $section): bool => $section['key'] === $activeTab && isset($section['component'])) : null;
    $activeIndex = $sections->search(fn (array $section): bool => $section['key'] === $activeTab);
@endphp

<section
    class="flex flex-col gap-5"
    data-employee-form
    x-data="{
        dirty: false,
        note: '',
        timer: null,
        touched() {
            this.dirty = true;
            if (! @js($isDraft)) return;
            clearTimeout(this.timer);
            this.timer = setTimeout(() => this.autosave(), 4000);
        },
        async autosave() {
            if (! this.dirty) return;
            const result = await $wire.autosaveDraft();
            if (result.status === 'saved') {
                this.dirty = false;
                this.note = result.message;
                if (! @js($editing) && result.url) history.replaceState(history.state, '', result.url);
            }
        },
    }"
    x-on:input="touched()"
    x-on:change="touched()"
>
    <x-ui.unsaved-guard :watch="['form', 'photo', 'isBoardMember', 'createAccount']" />

    <x-ui.detail-header
        :back="BackUrl::for(route('hr.employees.index'))"
        :breadcrumbs="[
            ['label' => __('hr_employees.titles.index'), 'url' => route('hr.employees.index')],
            ['label' => $title],
        ]"
        :title="$title"
    >
        <x-slot:meta>
            @if ($isDraft)
                <span class="rounded-md bg-status-warn-soft px-2 py-0.5 font-semibold text-status-warn">{{ __('hr_employees.status.incomplete') }}</span>
                <span x-text="note" aria-live="polite" data-autosave-note></span>
            @endif
        </x-slot:meta>
    </x-ui.detail-header>

    @unless ($editing)
        @include('hr::pages.employees._form-offers-awaiting')
    @endunless

    @if ($isDraft)
        <div class="flex flex-col gap-3 rounded-surface border border-line bg-board p-4 sm:flex-row sm:items-start sm:gap-8" data-test="record-status">
            <h2 class="sr-only">{{ __('hr_employees.form.status_title') }}</h2>
            @foreach ($checklist as $group => $items)
                <div class="flex flex-col gap-1.5">
                    <p class="text-body font-bold text-ink">{{ __('hr_employees.form.'.$group) }}</p>
                    <ul class="flex flex-col gap-1 text-small">
                        @foreach ($items as $item)
                            <li wire:key="check-{{ $item['key'] }}">
                                <button type="button" wire:click="$set('activeTab', '{{ $item['tab'] }}')" class="inline-flex items-center gap-1.5 hover:underline" data-test="check-{{ $item['key'] }}" data-done="{{ $item['done'] ? 'true' : 'false' }}">
                                    <flux:icon :name="$item['done'] ? 'check-circle' : 'exclamation-circle'" variant="micro" @class(['size-4', 'text-status-good' => $item['done'], 'text-status-critical' => ! $item['done']]) />
                                    <span class="text-ink">{{ $item['label'] }}</span>
                                </button>
                            </li>
                        @endforeach
                    </ul>
                </div>
            @endforeach
            @if ($editing)
                <x-hr::button variant="quiet" class="sm:ms-auto" wire:click="$set('showDiscardModal', true)" data-test="discard-draft">
                    <flux:icon.trash variant="micro" class="size-4" />
                    {{ __('hr_employees.actions.discard_draft') }}
                </x-hr::button>
            @endif
        </div>
    @endif

    <div class="flex flex-col gap-4 lg:flex-row lg:items-start lg:gap-8" data-test="form-sections">
        <div class="flex flex-col gap-1.5 lg:hidden">
            <label for="hr-section-picker" class="flex items-center justify-between text-small font-bold text-ink">
                <span>{{ __('hr_employees.form.section_picker') }}</span>
                <span class="font-medium text-ink-muted">{{ __('hr_employees.form.section_position', ['current' => $activeIndex === false ? 1 : $activeIndex + 1, 'total' => $sections->count()]) }}</span>
            </label>
            <select id="hr-section-picker" class="hr-field font-semibold" x-on:change.stop="$event.target.selectedOptions[0].dataset.href ? Livewire.navigate($event.target.selectedOptions[0].dataset.href) : $wire.set('activeTab', $event.target.value)">
                @foreach ($sections as $section)
                    <option value="{{ $section['key'] }}" @if ($section['href'] !== null) data-href="{{ $section['href'] }}" @endif @selected($section['key'] === $activeTab) @disabled($section['locked'])>{{ $section['title'] }}</option>
                @endforeach
            </select>
        </div>

        <div class="hidden flex-none flex-col gap-2 lg:flex">
            <x-hr::tab.list>
                @foreach ($sections as $section)
                    <x-hr::tab.item
                        :title="$section['title']"
                        :icon="$section['icon']"
                        :active="$section['key'] === $activeTab"
                        :disabled="$section['locked']"
                        :href="$section['href']"
                        :tab="$section['key']"
                        data-test="section-{{ $section['key'] }}"
                    />
                @endforeach
            </x-hr::tab.list>
        </div>

        <x-hr::tab.container>
            <form wire:submit="save" novalidate @class(['hidden' => $embedded !== null])>
                @include('hr::pages.employees._form-information')
                @include('hr::pages.employees._form-contact')

                <div class="flex flex-wrap items-center justify-end gap-2" data-test="form-buttons">
                    @if ($errors->any())
                        <p class="hr-err me-auto !mt-0" role="alert">{{ trans_choice('common.fields_need_attention', $errors->count(), ['count' => $errors->count()]) }}</p>
                    @endif
                    <x-hr::button type="submit" variant="primary" wire:loading.attr="disabled" data-test="save-employee">{{ match (true) { ! $isDraft => __('hr_employees.actions.save'), $editing => __('hr_employees.actions.complete_record'), default => __('hr_employees.actions.save_complete') } }}</x-hr::button>
                    @if ($isDraft)
                        <x-hr::button variant="quiet" wire:click="saveAsDraft" wire:loading.attr="disabled" data-test="save-draft">{{ __('hr_employees.actions.save_draft') }}</x-hr::button>
                    @endif
                    @if (! $editing)
                        <x-hr::button variant="secondary" :href="BackUrl::for(route('hr.employees.index'))" wire:navigate data-test="cancel">{{ __('common.cancel') }}</x-hr::button>
                    @endif
                </div>
            </form>

            @if ($embedded !== null)
                <div wire:key="employee-form-tab-{{ $embedded['key'] }}" data-tab-panel="{{ $embedded['key'] }}">
                    @switch ($embedded['component'])
                        @case ('records')
                            <livewire:hr::employees.form-records :employee-id="$employeeId" :kind="$embedded['kind']" :key="'form-records-'.$embedded['kind'].'-'.$employeeId" />
                            @break
                        @case ('family')
                            <livewire:hr::employees.form-family :employee-id="$employeeId" :kind="$embedded['kind']" :key="'form-family-'.$embedded['kind'].'-'.$employeeId" />
                            @break
                        @case ('equipment')
                            <livewire:hr::employees.form-equipment :employee-id="$employeeId" :kind="$embedded['kind']" :key="'form-equipment-'.$embedded['kind'].'-'.$employeeId" />
                            @break
                        @case ('badges')
                            <livewire:hr::employees.form-badges :employee-id="$employeeId" :key="'form-badges-'.$employeeId" />
                            @break
                        @case ('contracts')
                            <livewire:hr::employees.form-contracts :employee-id="$employeeId" :key="'form-contracts-'.$employeeId" />
                            @break
                        @case ('entitlements')
                            <livewire:hr::employees.entitlements :employee-id="$employeeId" :key="'form-entitlements-'.$employeeId" />
                            @break
                        @case ('journeys')
                            <livewire:hr::employees.journeys :employee-id="$employeeId" :key="'form-journeys-'.$employeeId" lazy />
                            @break
                    @endswitch
                </div>
            @endif
        </x-hr::tab.container>
    </div>

    <x-ui.confirm-modal
        wire:model="showDiscardModal"
        :title="__('hr_employees.confirm.discard_title')"
        :message="__('hr_employees.confirm.discard_body')"
        confirm="discardDraft"
        :confirm-label="__('hr_employees.actions.discard_draft')"
        confirm-test="confirm-discard-draft"
    />

    <x-ui.modal wire:model="showDraftPrompt" size="md" :title="__('hr_employees.form.draft_prompt_title')" :description="__('hr_employees.form.draft_prompt_description')" submit="createDraftAndContinue" close="skipDraft" :cancel-label="__('hr_employees.actions.skip_for_now')" required-note>
        @if ($showDraftPrompt)
            <div class="grid gap-x-4 gap-y-3" data-test="draft-prompt">
                <x-ui.form-select wire:model.live="draftCityId" :label="__('common.city')" :placeholder="__('common.select')" required :disabled="! $this->draftCityIsEditable()">
                    @foreach ($this->draftCityOptions as $value => $label)
                        <option value="{{ $value }}">{{ $label }}</option>
                    @endforeach
                </x-ui.form-select>
                <x-ui.form-select wire:model.live="draftProgramId" :label="__('common.program')" :placeholder="__('common.select')" :disabled="$draftCityId === ''" wire:key="draft-program-{{ $draftCityId }}">
                    @foreach ($this->draftProgramOptions as $value => $label)
                        <option value="{{ $value }}">{{ $label }}</option>
                    @endforeach
                </x-ui.form-select>
                <x-ui.form-select wire:model="draftPositionId" :label="__('hr_employees.fields.position')" :placeholder="__('common.select')" :disabled="$draftProgramId === ''" required wire:key="draft-position-{{ $draftCityId }}-{{ $draftProgramId }}">
                    @foreach ($this->draftPositionOptions as $value => $label)
                        <option value="{{ $value }}">{{ $label }}</option>
                    @endforeach
                </x-ui.form-select>
            </div>
        @endif

        <x-slot:actions>
            <x-ui.button type="submit" tone="primary" data-test="create-draft-continue">{{ __('hr_employees.actions.create_draft_continue') }}</x-ui.button>
        </x-slot:actions>
    </x-ui.modal>
</section>
