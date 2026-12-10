<?php

use Flux\Flux;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Modules\Core\Models\User;
use Modules\Hr\Models\Employee;
use Modules\Hr\Models\Interest;
use Modules\Hr\Support\AboutMe\AboutMeMatchNotifier;
use Modules\Hr\Support\AboutMe\InterestMatches;
use Modules\Hr\Support\AboutMe\InterestSync;
use Modules\Hr\Support\Employees\ProfileEditNotifier;

/*
 * "About me" on a profile (ported from hc-hr, 2026-12-03): a personal space
 * for a few lines about oneself, what to ask them about, and interests and
 * hobbies. Mounted by ⚡show at the top of the overview.
 *
 * Only the person edits it. Colleagues see it when the person shares it
 * (employees.about_shared); HR who may update the record always see it, and
 * the person always does. Interests are shared tags, so the page can say
 * "you both like chess" and who else does. Sharing starts off.
 */
new class extends Component {
    #[Locked]
    public int $employeeId;

    public bool $editing = false;

    public string $aboutMe = '';

    public string $askMeAbout = '';

    public string $funFact = '';

    /** @var list<string> */
    public array $tags = [];

    public string $newTag = '';

    public bool $shared = false;

    public bool $notifyMatches = false;

    public function mount(int $employeeId): void
    {
        $this->employeeId = $employeeId;
    }

    public function edit(): void
    {
        $employee = $this->employee();
        abort_unless($this->isSelf($employee), 403);

        $this->aboutMe = (string) $employee->about_me;
        $this->askMeAbout = (string) $employee->ask_me_about;
        $this->funFact = (string) $employee->fun_fact;
        $this->tags = array_values($employee->interestTags->map(fn (Interest $interest): string => $interest->label)->all());
        $this->shared = (bool) $employee->about_shared;
        $this->notifyMatches = (bool) $employee->about_notify_matches;
        $this->newTag = '';
        $this->resetValidation();
        $this->editing = true;
    }

    public function cancel(): void
    {
        $this->editing = false;
    }

    public function addTag(): void
    {
        $label = trim(preg_replace('/\s+/u', ' ', $this->newTag) ?? '');
        $this->newTag = '';

        if ($label === '') {
            return;
        }

        $this->resetErrorBag('newTag');

        if (mb_strlen($label) > InterestSync::MAX_LABEL) {
            $this->addError('newTag', __('hr_about_me.errors.too_long', ['max' => InterestSync::MAX_LABEL]));

            return;
        }

        $this->pushTag($label);
    }

    public function removeTag(int $index): void
    {
        unset($this->tags[$index]);
        $this->tags = array_values($this->tags);
    }

    /** A suggestion chip: add it, or take it off when it is already there. */
    public function toggleSuggestion(int $interestId): void
    {
        $interest = Interest::query()->where('is_suggested', true)->find($interestId);

        if (! $interest instanceof Interest) {
            return;
        }

        $key = Interest::normalize($interest->label);
        $position = collect($this->tags)->search(fn (string $tag): bool => Interest::normalize($tag) === $key);

        if ($position !== false) {
            $this->removeTag((int) $position);

            return;
        }

        $this->pushTag($interest->label);
    }

    public function save(InterestSync $sync, AboutMeMatchNotifier $notifier, ProfileEditNotifier $profileNotifier): void
    {
        $employee = $this->employee();
        abort_unless($this->isSelf($employee), 403);

        $data = $this->validate([
            'aboutMe' => ['nullable', 'string', 'max:600'],
            'askMeAbout' => ['nullable', 'string', 'max:200'],
            'funFact' => ['nullable', 'string', 'max:200'],
            'shared' => ['boolean'],
            'notifyMatches' => ['boolean'],
        ]);

        $before = $this->snapshot($employee);
        $wasShared = (bool) $employee->about_shared;

        $employee->forceFill([
            'about_me' => trim((string) $data['aboutMe']) ?: null,
            'ask_me_about' => trim((string) $data['askMeAbout']) ?: null,
            'fun_fact' => trim((string) $data['funFact']) ?: null,
            'about_shared' => (bool) $data['shared'],
            'about_notify_matches' => (bool) $data['notifyMatches'],
        ])->save();

        $added = $sync->set($employee, $this->tags);

        // The employee's own edit is reported to HR of their city, like the other profile sections.
        $employee->load('interestTags');
        $after = $this->snapshot($employee);
        $changes = [];

        foreach ($after as $column => $value) {
            if ($value !== $before[$column]) {
                $changes[$column] = [$before[$column], $value];
            }
        }

        $actor = Auth::user();
        $profileNotifier->fieldsChanged($actor instanceof User ? $actor : null, $employee, $changes);

        // Newly shared counts as everything being new; otherwise only what was added.
        if (! $wasShared && $employee->about_shared) {
            $added = $employee->interestTags()->get();
        }

        $notifier->added($employee, $added);

        $this->editing = false;
        Flux::toast(variant: 'success', text: __('hr_about_me.saved'));
    }

    public function with(): array
    {
        $employee = $this->employee();
        $isSelf = $this->isSelf($employee);
        $canSee = $isSelf || $employee->about_shared || $this->isHr($employee);
        $matches = app(InterestMatches::class);
        $viewer = Auth::user()?->employee;

        $interests = $canSee ? $employee->interestTags->sortBy('id')->values() : collect();
        $inCommon = $canSee && ! $isSelf && $viewer instanceof Employee ? $matches->inCommon($viewer, $employee)->pluck('id')->all() : [];
        $colleagues = $canSee && $isSelf && ! $this->editing
            ? $matches->colleaguesFor($employee, $interests->pluck('id'), 6)
            : collect();

        return [
            'employee' => $employee,
            'isSelf' => $isSelf,
            'canSee' => $canSee,
            'interests' => $interests,
            'inCommon' => $inCommon,
            'colleagues' => $colleagues,
            'suggestions' => $this->editing
                ? Interest::query()->where('is_suggested', true)->orderBy('id')->get()
                : collect(),
            'isEmpty' => ! $employee->about_me && ! $employee->ask_me_about && ! $employee->fun_fact && $interests->isEmpty(),
        ];
    }

    private function employee(): Employee
    {
        return Employee::query()->with('interestTags')->findOrFail($this->employeeId);
    }

    /** @return array<string, string> */
    private function snapshot(Employee $employee): array
    {
        return [
            'about_me' => (string) $employee->about_me,
            'ask_me_about' => (string) $employee->ask_me_about,
            'fun_fact' => (string) $employee->fun_fact,
            'about_shared' => $employee->about_shared ? __('common.yes') : __('common.no'),
            'interests' => $employee->interestTags->sortBy('id')->map(fn (Interest $interest): string => $interest->label)->implode(', '),
        ];
    }

    private function isSelf(Employee $employee): bool
    {
        $user = Auth::user();

        return $user instanceof User && $user->employee_id !== null && (int) $user->employee_id === (int) $employee->id;
    }

    /** HR who maintain the record may read the space even when it is not shared. */
    private function isHr(Employee $employee): bool
    {
        $user = Auth::user();

        return $user instanceof User && Gate::forUser($user)->allows('update', $employee);
    }

    private function pushTag(string $label): void
    {
        $key = Interest::normalize($label);

        if ($key === '' || collect($this->tags)->contains(fn (string $tag): bool => Interest::normalize($tag) === $key)) {
            return;
        }

        if (count($this->tags) >= InterestSync::MAX_PER_PERSON) {
            $this->addError('newTag', __('hr_about_me.errors.too_many', ['max' => InterestSync::MAX_PER_PERSON]));

            return;
        }

        $this->tags[] = $label;
    }
};
?>

@php
    $muted = 'text-secondary-medium dark:text-ink-muted';
    $ink = 'text-secondary-dark dark:text-ink';
    $chip = 'rounded-full px-3 py-1.5 text-xs font-semibold transition';
    $chipOff = 'bg-secondary-soft '.$muted.' hover:bg-secondary-light dark:bg-surface-2';
    $chipOn = 'border border-secondary-dark bg-white '.$ink.' dark:border-ink dark:bg-surface';
@endphp

<div data-test="about-me">
    @if ($canSee)
        <x-ui.panel :title="__('hr_about_me.title')" :subtitle="$isSelf ? __('hr_about_me.lead') : null" data-section="about-me">
            @if ($isSelf && ! $editing)
                <x-slot:toolbar>
                    <x-button variant="quiet" size="sm" icon="pencil-square" wire:click="edit" data-test="edit-about-me">{{ __('common.edit_name', ['name' => __('hr_about_me.title')]) }}</x-button>
                </x-slot:toolbar>
            @endif

            <div class="p-4">
                @if ($editing)
                    <form wire:submit="save" class="flex flex-col gap-5" data-test="about-me-form">
                        <x-ui.form-textarea wire:model="aboutMe" :label="__('hr_about_me.fields.about')" rows="3" maxlength="600" :placeholder="__('hr_about_me.fields.about_placeholder')" />

                        <div class="grid items-end gap-4 sm:grid-cols-2">
                            <x-ui.form-input wire:model="askMeAbout" :label="__('hr_about_me.fields.ask')" maxlength="200" :placeholder="__('hr_about_me.fields.ask_placeholder')" />
                            <x-ui.form-input wire:model="funFact" :label="__('hr_about_me.fields.fun')" maxlength="200" :placeholder="__('hr_about_me.fields.fun_placeholder')" />
                        </div>

                        <div>
                            <div class="flex items-end gap-2">
                                <div class="min-w-0 flex-1">
                                    <x-ui.form-input wire:model="newTag" wire:keydown.enter.prevent="addTag" :label="__('hr_about_me.fields.interests')" maxlength="60" :placeholder="__('hr_about_me.fields.interests_placeholder')" data-test="about-me-new-tag" />
                                </div>
                                <x-button variant="quiet" type="button" wire:click="addTag">{{ __('hr_about_me.add') }}</x-button>
                            </div>

                            <div class="mt-3 flex flex-wrap gap-2" data-test="about-me-tags">
                                @foreach ($tags as $i => $tag)
                                    <span class="inline-flex items-center gap-1 rounded-full bg-secondary-dark py-1 ps-3 pe-1 text-xs font-semibold text-white dark:bg-ink dark:text-surface" wire:key="tag-{{ $i }}-{{ md5($tag) }}" dir="auto">
                                        {{ $tag }}
                                        <button type="button" wire:click="removeTag({{ $i }})" class="grid size-5 place-items-center rounded-full hover:bg-white/20" aria-label="{{ __('hr_about_me.remove', ['tag' => $tag]) }}">
                                            <flux:icon.x-mark class="size-3" />
                                        </button>
                                    </span>
                                @endforeach
                            </div>

                            <p class="mt-4 mb-2 text-xs font-semibold {{ $muted }}">{{ __('hr_about_me.suggestions') }}</p>
                            <div class="flex flex-wrap gap-2">
                                @foreach ($suggestions as $suggestion)
                                    @php($picked = collect($tags)->contains(fn (string $tag): bool => Interest::normalize($tag) === Interest::normalize($suggestion->label)))
                                    <button type="button" wire:click="toggleSuggestion({{ $suggestion->id }})" wire:key="sg-{{ $suggestion->id }}" aria-pressed="{{ $picked ? 'true' : 'false' }}" @class([$chip, $chipOn => $picked, $chipOff => ! $picked])>{{ $suggestion->label }}</button>
                                @endforeach
                            </div>
                        </div>

                        <div class="flex flex-col gap-3 rounded-lg bg-secondary-soft p-4 dark:bg-surface-2">
                            <flux:checkbox wire:model="shared" :label="__('hr_about_me.fields.shared')" :description="__('hr_about_me.fields.shared_hint')" data-test="about-me-shared" />
                            <flux:checkbox wire:model="notifyMatches" :label="__('hr_about_me.fields.notify')" :description="__('hr_about_me.fields.notify_hint')" data-test="about-me-notify" />
                        </div>

                        <div class="flex flex-wrap gap-2">
                            <x-button type="submit" variant="primary" data-test="save-about-me">{{ __('common.save') }}</x-button>
                            <x-button type="button" variant="ghost" wire:click="cancel">{{ __('common.cancel') }}</x-button>
                        </div>
                    </form>
                @else
                    @if ($isSelf)
                        <p class="mb-4 flex items-center gap-2 text-sm {{ $muted }}" data-test="about-me-sharing">
                            @if ($employee->about_shared)
                                <flux:icon.eye class="size-4" />
                            @else
                                <flux:icon.shield-check class="size-4" />
                            @endif
                            {{ $employee->about_shared ? __('hr_about_me.sharing.on') : __('hr_about_me.sharing.off') }}
                        </p>
                    @elseif (! $employee->about_shared)
                        <p class="mb-4 text-sm {{ $muted }}">{{ __('hr_about_me.sharing.hr_only') }}</p>
                    @endif

                    @if ($isEmpty)
                        <p class="text-sm {{ $muted }}" data-test="about-me-empty">{{ $isSelf ? __('hr_about_me.empty_self') : __('hr_about_me.empty_other') }}</p>
                    @else
                        <div class="flex flex-col gap-4">
                            @if ($employee->about_me)
                                <p class="text-sm whitespace-pre-line {{ $ink }}" dir="auto">{{ $employee->about_me }}</p>
                            @endif

                            @if ($employee->ask_me_about || $employee->fun_fact)
                                <dl class="grid gap-3 sm:grid-cols-2">
                                    @foreach (['ask' => $employee->ask_me_about, 'fun' => $employee->fun_fact] as $factKey => $factValue)
                                        @if ($factValue)
                                            <div class="rounded-lg bg-secondary-soft p-3 dark:bg-surface-2">
                                                <dt class="text-xs {{ $muted }}">{{ __('hr_about_me.fields.'.$factKey) }}</dt>
                                                <dd class="mt-1 text-sm font-semibold {{ $ink }}" dir="auto">{{ $factValue }}</dd>
                                            </div>
                                        @endif
                                    @endforeach
                                </dl>
                            @endif

                            @if ($interests->isNotEmpty())
                                <div>
                                    <p class="mb-2 text-xs font-semibold {{ $muted }}">{{ __('hr_about_me.fields.interests') }}</p>
                                    <div class="flex flex-wrap gap-2" data-test="about-me-interests">
                                        @foreach ($interests as $interest)
                                            <a href="{{ route('hr.employees.interests', $interest) }}" wire:navigate wire:key="int-{{ $interest->id }}" @class([$chip, $chipOn => in_array($interest->id, $inCommon, true), $chipOff => ! in_array($interest->id, $inCommon, true)])>{{ $interest->label }}</a>
                                        @endforeach
                                    </div>
                                    @if (count($inCommon) > 0)
                                        <p class="mt-3 text-xs font-semibold {{ $ink }}" data-test="about-me-in-common">{{ trans_choice('hr_about_me.in_common', count($inCommon), ['count' => count($inCommon)]) }}</p>
                                    @endif
                                </div>
                            @endif
                        </div>
                    @endif

                    @if ($isSelf)
                        <div class="mt-5 border-t border-panel-border pt-4" data-test="about-me-colleagues">
                            @if ($colleagues->isEmpty())
                                <p class="text-sm {{ $muted }}">{{ $interests->isEmpty() ? __('hr_about_me.colleagues.add_first') : __('hr_about_me.colleagues.none') }}</p>
                            @else
                                <p class="mb-3 text-xs font-semibold {{ $muted }}">{{ __('hr_about_me.colleagues.title') }}</p>
                                <ul class="grid gap-2 sm:grid-cols-2">
                                    @foreach ($colleagues as $row)
                                        <li wire:key="co-{{ $row['employee']->id }}">
                                            <a href="{{ route('hr.employees.show', $row['employee']->username) }}" wire:navigate class="block rounded-lg bg-secondary-soft p-3 hover:bg-secondary-light dark:bg-surface-2">
                                                <span class="block text-sm font-semibold {{ $ink }}" dir="auto">{{ $row['employee']->name }}</span>
                                                <span class="block text-xs {{ $muted }}">{{ $row['shared']->map(fn (Interest $interest): string => $interest->label)->implode(' · ') }}</span>
                                            </a>
                                        </li>
                                    @endforeach
                                </ul>
                            @endif
                            <a href="{{ route('hr.employees.interests') }}" wire:navigate class="mt-3 inline-block text-xs font-semibold underline {{ $ink }}">{{ __('hr_about_me.browse.link') }}</a>
                        </div>
                    @endif
                @endif
            </div>
        </x-ui.panel>
    @endif
</div>
