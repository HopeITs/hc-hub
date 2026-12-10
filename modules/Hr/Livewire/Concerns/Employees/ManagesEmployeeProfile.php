<?php

declare(strict_types=1);

namespace Modules\Hr\Livewire\Concerns\Employees;

use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Modules\Hr\Actions\Contracts\ReservePosition;
use Modules\Hr\Enums\MaritalStatus;
use Modules\Hr\Models\Employee;
use Modules\Hr\Models\Position;
use Modules\Hr\Support\Employees\DigitalId;
use Modules\Hr\Support\Employees\ProfileEditNotifier;

/**
 * The small edits made from the profile page itself: the contact, skills and
 * family-status sections, the ID card, and holding a position for a new
 * employee. The employee edits every section here directly, with no approval,
 * and HR of their city is told what changed (ProfileEditNotifier); identity,
 * contracts and pay are no section at all.
 *
 * @property-read Employee $employee  #[Computed] employee() in ReadsEmployeeProfile
 */
trait ManagesEmployeeProfile
{
    use PicksDraftPosition;

    /** The profile sections edited in place, and the columns each holds. */
    public const SECTIONS = [
        'personal-contact' => ['personal_phone', 'personal_email', 'address_ar', 'address_en'],
        'work-contact' => ['work_phone', 'whatsapp_work', 'telegram_work'],
        'skills' => ['skills', 'interests'],
        'family-status' => ['marital_status', 'children'],
    ];

    public bool $showSectionModal = false;

    public string $editingSection = '';

    /** @var array<string, string|null> */
    public array $sectionFields = [];

    /** A hash of the section as it was opened: a save over someone else's change is refused. */
    public string $sectionVersion = '';

    public bool $showDraftModal = false;

    /**
     * HR in scope edits every section; so does the employee, on their own
     * profile, while they are active.
     */
    public function canEditSection(string $section): bool
    {
        if (! array_key_exists($section, self::SECTIONS)) {
            return false;
        }

        return $this->canEdit || ($this->isSelf && $this->employee->is_active);
    }

    public function openSection(string $section): void
    {
        abort_unless($this->canEditSection($section), 404);

        $this->resetValidation();
        $this->editingSection = $section;
        $this->sectionFields = $this->sectionValues($this->employee, $section);
        $this->sectionVersion = $this->versionOf($this->sectionFields);
        $this->showSectionModal = true;
    }

    public function closeSection(): void
    {
        $this->showSectionModal = false;
        $this->editingSection = '';
        $this->sectionFields = [];
        $this->sectionVersion = '';
        $this->resetValidation();
    }

    public function saveSection(): void
    {
        $section = $this->editingSection;
        abort_unless($this->canEditSection($section), 404);

        foreach (['personal_phone', 'work_phone', 'children'] as $phone) {
            if (filled($this->sectionFields[$phone] ?? null)) {
                $this->sectionFields[$phone] = $this->westernDigits((string) $this->sectionFields[$phone]);
            }
        }

        $rules = array_intersect_key([
            'personal_phone' => ['nullable', 'regex:/^09\d{8}$/'],
            'work_phone' => ['nullable', 'regex:/^09\d{8}$/'],
            'personal_email' => ['nullable', 'email', 'max:255'],
            'address_ar' => ['nullable', 'string', 'max:255'],
            'address_en' => ['nullable', 'string', 'max:255'],
            'skills' => ['nullable', 'string', 'max:255'],
            'interests' => ['nullable', 'string', 'max:255'],
            'whatsapp_work' => ['nullable', 'string', 'max:255'],
            'telegram_work' => ['nullable', 'string', 'max:255'],
            'marital_status' => ['required', Rule::enum(MaritalStatus::class)],
            'children' => ['nullable', 'integer', 'min:0', 'max:30'],
        ], array_flip(self::SECTIONS[$section]));

        $prefixed = [];
        $attributes = [];

        foreach ($rules as $field => $fieldRules) {
            $prefixed['sectionFields.'.$field] = $fieldRules;
            $attributes['sectionFields.'.$field] = __('hr_employees.fields.'.$field);
        }

        $validated = $this->validate($prefixed, [
            'sectionFields.personal_phone.regex' => __('hr_employees.validation.phone_format'),
            'sectionFields.work_phone.regex' => __('hr_employees.validation.phone_format'),
        ], $attributes)['sectionFields'] ?? [];

        $entries = array_map(fn (mixed $value): ?string => blank($value) ? null : trim((string) $value), $validated);

        $stale = false;

        DB::transaction(function () use ($section, $entries, &$stale): void {
            $current = Employee::query()->whereKey($this->employeeId)->lockForUpdate()->firstOrFail();

            if ($this->versionOf($this->sectionValues($current, $section)) !== $this->sectionVersion) {
                $stale = true;

                return;
            }

            $current->forceFill($entries);
            $changes = [];

            foreach (array_keys($current->getDirty()) as $column) {
                $changes[$column] = [$current->getOriginal($column), $current->getAttribute($column)];
            }

            $current->save();

            // The employee's own edit is reported to HR of their city, once per save, after the commit.
            app(ProfileEditNotifier::class)->fieldsChanged(Auth::user(), $current, $changes);
        });

        if ($stale) {
            $this->addError('section', __('hr_employees.profile.section_stale'));

            return;
        }

        unset($this->employee);
        $this->closeSection();

        Flux::toast(variant: 'success', text: __('hr_employees.toasts.section_saved'));
    }

    public function reissueCard(int $expectedIndex): void
    {
        abort_unless($this->canManageCard, 403);

        try {
            $index = DigitalId::reissue($this->employee, $expectedIndex);
        } catch (ValidationException $exception) {
            Flux::toast(variant: 'danger', text: $exception->validator->errors()->first());

            return;
        }

        RateLimiter::clear($this->cardReportKey());
        unset($this->employee);

        Flux::toast(variant: 'success', text: __('hr_employees.card.done.reissued', ['index' => $index]));
    }

    public function setCardEnabled(bool $enabled): void
    {
        abort_unless($this->canManageCard, 403);

        try {
            $enabled ? DigitalId::enable($this->employee) : DigitalId::disable($this->employee);
        } catch (ValidationException $exception) {
            Flux::toast(variant: 'danger', text: $exception->validator->errors()->first());

            return;
        }

        unset($this->employee);

        Flux::toast(variant: 'success', text: __($enabled ? 'hr_employees.card.done.enabled' : 'hr_employees.card.done.disabled'));
    }

    /**
     * The employee tells HR their card is lost: once an hour at most.
     */
    public function reportCardLost(): void
    {
        Gate::authorize('reportCardLost', $this->employee);

        $key = $this->cardReportKey();

        if (RateLimiter::tooManyAttempts($key, 1)) {
            Flux::toast(text: __('hr_employees.card.done.already_reported'));

            return;
        }

        RateLimiter::hit($key, 3600);
        event('hr.employee.card-reported-lost', [$this->employee, auth()->user()]);

        Flux::toast(variant: 'success', text: __('hr_employees.card.done.reported'));
    }

    public function openDraft(): void
    {
        abort_unless($this->canEdit, 404);

        $this->resetValidation();
        $this->draftCityId = (string) $this->employee->city_id;
        $this->draftProgramId = '';
        $this->draftPositionId = '';
        $this->showDraftModal = true;
    }

    public function closeDraft(): void
    {
        $this->showDraftModal = false;
        $this->resetValidation();
    }

    public function saveDraft(): void
    {
        abort_unless($this->canEdit, 404);

        $this->validate(['draftPositionId' => ['required', 'integer']], [], ['draftPositionId' => __('hr_employees.fields.position')]);

        app(ReservePosition::class)->handle(
            $this->employee,
            (int) $this->draftPositionId,
            $this->draftCityId === '' ? null : (int) $this->draftCityId,
            $this->draftProgramId === '' ? null : (int) $this->draftProgramId,
        );

        $this->closeDraft();
        unset($this->contracts, $this->currentContract);

        Flux::toast(variant: 'success', text: __('hr_employees.toasts.position_reserved'));
    }

    /**
     * @return array<string, string|null>
     */
    private function sectionValues(Employee $employee, string $section): array
    {
        $values = [];

        foreach (self::SECTIONS[$section] as $column) {
            $value = $employee->getAttribute($column);
            $values[$column] = $value === null ? null : (string) $value;
        }

        return $values;
    }

    /**
     * @param  array<string, string|null>  $values
     */
    private function versionOf(array $values): string
    {
        return hash('sha256', (string) json_encode($values));
    }

    private function westernDigits(string $value): string
    {
        return trim(strtr($value, ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9']));
    }

    private function cardReportKey(): string
    {
        return 'hr-card-report-lost:'.$this->employeeId;
    }
}
