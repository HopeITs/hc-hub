<?php

use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;
use Modules\Hr\Actions\Employees\SaveEmployeeRecord;
use Modules\Hr\Enums\ContractPlace;
use Modules\Hr\Enums\ContractType;
use Modules\Hr\Enums\EducationStatus;
use Modules\Hr\Enums\EducationType;
use Modules\Hr\Livewire\Concerns\Employees\ReadsEmployeeProfile;
use Modules\Hr\Support\Employees\HrMedia;
use Modules\Hr\Support\Employees\ProfileEditNotifier;

/*
 * One repeater tab of the employee form, laid out as HR's education, courses
 * and experience tabs: every row of the kind is shown at once, rows are added
 * and removed in place, and one Save writes them. Reads and permissions are
 * the profile page's (ReadsEmployeeProfile): HR in scope edits every row; an
 * active employee may only add new rows to their own record; everyone else is
 * refused. Saving goes through SaveEmployeeRecord like the profile's dialog.
 */
new class extends Component {
    use ReadsEmployeeProfile;
    use WithFileUploads;

    /** Where a course was organised: stored values, labels are translated. */
    public const COURSE_ORGANIZATIONS = ['Hope Center', 'Personal', 'Other'];

    #[Locked]
    public string $kind = 'education';

    /** @var list<array<string, mixed>> */
    public array $rows = [];

    /** @var array<int, TemporaryUploadedFile|null> */
    public array $files = [];

    public function mount(int $employeeId, string $kind): void
    {
        abort_unless(array_key_exists($kind, $this->defaults()), 404);

        $this->employeeId = $employeeId;
        $this->kind = $kind;
        $this->resolveAccess();

        abort_unless($this->canViewRecords && ($this->canEdit || $this->canAddOwn()), 404);

        $this->rows = $this->savedRows();
    }

    public function canAddOwn(): bool
    {
        return $this->isSelf && SaveEmployeeRecord::mayAddOwn(Auth::user(), $this->employee, $this->kind);
    }

    public function addRow(): void
    {
        abort_unless($this->canEdit || $this->canAddOwn(), 404);

        $this->rows[] = $this->defaults()[$this->kind];
    }

    public function removeRow(int $index): void
    {
        abort_unless(isset($this->rows[$index]), 404);

        $id = $this->rows[$index]['id'] ?? null;

        if ($id !== null) {
            abort_unless($this->canEdit, 404);

            app(SaveEmployeeRecord::class)->delete($this->employee, $this->kind, (int) $id);
            Flux::toast(variant: 'success', text: __('hr_employees.toasts.record_deleted'));
        }

        unset($this->rows[$index], $this->files[$index]);
        $this->rows = array_values($this->rows);
        $this->files = array_values($this->files);
        $this->resetValidation();
    }

    public function save(): void
    {
        abort_unless($this->canEdit || $this->canAddOwn(), 404);

        $validated = $this->validate($this->rules(), [], $this->attributeNames());
        $ownAdd = ! $this->canEdit;

        foreach ($validated['rows'] as $index => $row) {
            $id = $row['id'] ?? null;

            if ($id !== null && $ownAdd) {
                continue;
            }

            unset($row['id']);
            $data = array_map(fn (mixed $value): mixed => $value === '' ? null : $value, $row);

            if ($this->kind === 'education') {
                $data['specialization'] ??= '';
            }

            $file = ($this->files[$index] ?? null) instanceof TemporaryUploadedFile ? $this->files[$index] : null;

            app(SaveEmployeeRecord::class)->handle($this->employee, $this->kind, $id === null ? null : (int) $id, $data, $file);

            if ($id === null && $ownAdd) {
                app(ProfileEditNotifier::class)->entryAdded(Auth::user(), $this->employee, $this->kind, $data);
            }
        }

        $this->files = [];
        $this->rows = $this->savedRows();
        $this->resetValidation();

        Flux::toast(variant: 'success', text: __($ownAdd ? 'hr_employees.toasts.record_added_own' : 'hr_employees.toasts.record_saved'));
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    protected function defaults(): array
    {
        return [
            'education' => ['id' => null, 'name' => '', 'specialization' => '', 'degree' => '', 'status' => (string) EducationStatus::Graduated->value, 'notes' => ''],
            'experience' => ['id' => null, 'job_title' => '', 'company' => '', 'start_date' => '', 'end_date' => '', 'place' => (string) ContractPlace::Onsite->value, 'type' => (string) ContractType::FullTime->value],
            'course' => ['id' => null, 'category_id' => '', 'title' => '', 'organization' => '', 'place' => '', 'granted_by' => '', 'notes' => '', 'end_date' => '', 'has_certificate' => false, 'duration' => '', 'status' => '5'],
        ];
    }

    /**
     * The saved rows of this kind, as form values.
     *
     * @return list<array<string, mixed>>
     */
    protected function savedRows(): array
    {
        $fields = array_keys($this->defaults()[$this->kind]);
        $relation = SaveEmployeeRecord::KINDS[$this->kind][0];
        $order = ['education' => ['degree', 'desc'], 'experience' => ['start_date', 'desc'], 'course' => ['end_date', 'desc']][$this->kind];

        return $this->employee->{$relation}()->orderBy(...$order)->orderBy('id')->get()
            ->map(function ($row) use ($fields): array {
                $values = [];

                foreach ($fields as $field) {
                    $value = $row->getAttribute($field);

                    $values[$field] = match (true) {
                        $field === 'id' => (int) $value,
                        $value instanceof \DateTimeInterface => $value->format('Y-m-d'),
                        is_bool($value) => $value,
                        default => (string) ($value ?? ''),
                    };
                }

                return $values;
            })
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    protected function rules(): array
    {
        $supportingFile = ['nullable', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:5120'];

        return ['rows.*.id' => ['nullable', 'integer'], 'files.*' => $supportingFile] + match ($this->kind) {
            'education' => [
                'rows.*.name' => ['required', 'string', 'max:255'],
                'rows.*.specialization' => ['nullable', 'string', 'max:255'],
                'rows.*.degree' => ['required', Rule::enum(EducationType::class)],
                'rows.*.status' => ['required', Rule::enum(EducationStatus::class)],
                'rows.*.notes' => ['nullable', 'string', 'max:1000'],
            ],
            'experience' => [
                'rows.*.job_title' => ['required', 'string', 'max:255'],
                'rows.*.company' => ['required', 'string', 'max:255'],
                'rows.*.start_date' => ['required', 'date'],
                'rows.*.end_date' => ['nullable', 'date', 'after_or_equal:rows.*.start_date'],
                'rows.*.place' => ['required', Rule::enum(ContractPlace::class)],
                'rows.*.type' => ['required', Rule::enum(ContractType::class)],
            ],
            'course' => [
                'rows.*.category_id' => ['nullable', 'exists:course_categories,id'],
                'rows.*.title' => ['required', 'string', 'max:255'],
                'rows.*.organization' => ['required', Rule::in(self::COURSE_ORGANIZATIONS)],
                'rows.*.place' => ['nullable', 'integer', 'min:1', 'max:2'],
                'rows.*.granted_by' => ['nullable', 'string', 'max:255'],
                'rows.*.notes' => ['nullable', 'string'],
                'rows.*.end_date' => ['nullable', 'date'],
                'rows.*.has_certificate' => ['nullable', 'boolean'],
                'rows.*.duration' => ['nullable', 'string', 'max:255'],
                'rows.*.status' => ['required', 'integer', 'min:1', 'max:5'],
            ],
        };
    }

    /**
     * @return array<string, string>
     */
    protected function attributeNames(): array
    {
        $attributes = ['files.*' => __('hr_employees.records.file')];

        foreach (array_keys($this->defaults()[$this->kind]) as $field) {
            if ($field !== 'id') {
                $attributes['rows.*.'.$field] = __('hr_employees.records.fields.'.$field);
            }
        }

        return $attributes;
    }
};
?>

@use('Modules\Hr\Models\CourseCategory')
@use('Modules\Hr\Support\Employees\EnumLabel')

@php
    $canEdit = $this->canEdit;
    $suffix = app()->getLocale() === 'ar' ? 'ar' : 'en';
    $categories = $kind === 'course' ? CourseCategory::query()->orderBy('name_'.$suffix)->get(['id', 'name_en', 'name_ar']) : collect();
    $headingKey = ['education' => 'education', 'experience' => 'experience', 'course' => 'courses'][$kind];
@endphp

<form wire:submit.prevent="save" data-records-tab="{{ $kind }}">
    <x-hr::field.heading class="mb-4">{{ __('hr_employees.records.'.$headingKey) }}</x-hr::field.heading>

    @if (! $canEdit)
        <p class="hr-hint mb-4" data-test="own-add-note">{{ __('hr_employees.form_tabs.records.own_add_note') }}</p>
    @endif

    @forelse ($rows as $index => $row)
        @php
            $locked = ! $canEdit && ($row['id'] ?? null) !== null;
            $fileModel = 'files.'.$index;
        @endphp
        <div class="hr-section md:grid-cols-2 {{ $kind === 'course' ? 'lg:grid-cols-3' : '' }}" wire:key="{{ $kind }}-{{ $row['id'] ?? 'new' }}-{{ $index }}" data-record-row="{{ $index }}">
            @if (! $locked)
                <div class="flex justify-end md:col-span-2 {{ $kind === 'course' ? 'lg:col-span-3' : '' }}">
                    <x-hr::button variant="quiet" wire:click="removeRow({{ $index }})" :wire:confirm="($row['id'] ?? null) !== null ? __('hr_employees.form_tabs.records.remove_confirm') : null" data-test="remove-row" :aria-label="__('common.delete')" :title="__('common.delete')">
                        <flux:icon.trash class="size-4" />
                        {{ __('common.delete') }}
                    </x-hr::button>
                </div>
            @endif

            @if ($kind === 'education')
                <x-hr::field.input wire:model="rows.{{ $index }}.name" :label="__('hr_employees.records.fields.name')" maxlength="255" required :disabled="$locked" />
                <x-hr::field.input wire:model="rows.{{ $index }}.specialization" :label="__('hr_employees.records.fields.specialization')" maxlength="255" :disabled="$locked" />
                <x-hr::field.select wire:model="rows.{{ $index }}.degree" :label="__('hr_employees.records.fields.degree')" :placeholder="__('common.select')" required :disabled="$locked">
                    @foreach (EnumLabel::options(EducationType::class) as $value => $label)
                        <option value="{{ $value }}">{{ $label }}</option>
                    @endforeach
                </x-hr::field.select>
                <x-hr::field.select wire:model="rows.{{ $index }}.status" :label="__('hr_employees.records.fields.status')" required :disabled="$locked">
                    @foreach (EnumLabel::options(EducationStatus::class) as $value => $label)
                        <option value="{{ $value }}">{{ $label }}</option>
                    @endforeach
                </x-hr::field.select>
                <div class="md:col-span-2">
                    <x-hr::field.label :for="'record-notes-'.$index">{{ __('hr_employees.records.fields.notes') }}</x-hr::field.label>
                    <textarea id="record-notes-{{ $index }}" wire:model="rows.{{ $index }}.notes" rows="3" maxlength="1000" @disabled($locked) class="hr-field"></textarea>
                    <x-hr::field.error :name="'rows.'.$index.'.notes'" />
                </div>
            @elseif ($kind === 'experience')
                <x-hr::field.input wire:model="rows.{{ $index }}.job_title" :label="__('hr_employees.records.fields.job_title')" maxlength="255" required :disabled="$locked" />
                <x-hr::field.input wire:model="rows.{{ $index }}.company" :label="__('hr_employees.records.fields.company')" maxlength="255" required :disabled="$locked" />
                <x-hr::field.input wire:model="rows.{{ $index }}.start_date" :label="__('hr_employees.records.fields.start_date')" type="date" required :disabled="$locked" />
                <x-hr::field.input wire:model="rows.{{ $index }}.end_date" :label="__('hr_employees.records.fields.end_date')" type="date" :disabled="$locked" />
                <x-hr::field.select wire:model="rows.{{ $index }}.place" :label="__('hr_employees.records.fields.place')" required :disabled="$locked">
                    @foreach (EnumLabel::options(ContractPlace::class) as $value => $label)
                        <option value="{{ $value }}">{{ $label }}</option>
                    @endforeach
                </x-hr::field.select>
                <x-hr::field.select wire:model="rows.{{ $index }}.type" :label="__('hr_employees.records.fields.type')" required :disabled="$locked">
                    @foreach (EnumLabel::options(ContractType::class) as $value => $label)
                        <option value="{{ $value }}">{{ $label }}</option>
                    @endforeach
                </x-hr::field.select>
            @else
                <x-hr::field.input wire:model="rows.{{ $index }}.title" :label="__('hr_employees.records.fields.title')" maxlength="255" required :disabled="$locked" />
                <x-hr::field.select wire:model="rows.{{ $index }}.organization" :label="__('hr_employees.records.fields.organization')" :placeholder="__('common.select')" required :disabled="$locked">
                    @foreach ($this::COURSE_ORGANIZATIONS as $organization)
                        <option value="{{ $organization }}">{{ __('hr_employees.records.organizations.'.\Illuminate\Support\Str::snake($organization)) }}</option>
                    @endforeach
                </x-hr::field.select>
                <x-hr::field.select wire:model="rows.{{ $index }}.category_id" :label="__('hr_employees.records.fields.category_id')" :placeholder="__('common.select')" :disabled="$locked">
                    @foreach ($categories as $category)
                        <option value="{{ $category->id }}">{{ $category->{'name_'.$suffix} }}</option>
                    @endforeach
                </x-hr::field.select>
                <x-hr::field.select wire:model="rows.{{ $index }}.place" :label="__('hr_employees.records.fields.place')" :placeholder="__('common.select')" :disabled="$locked">
                    <option value="1">{{ __('hr_employees.records.course_place.1') }}</option>
                    <option value="2">{{ __('hr_employees.records.course_place.2') }}</option>
                </x-hr::field.select>
                <x-hr::field.input wire:model="rows.{{ $index }}.granted_by" :label="__('hr_employees.records.fields.granted_by')" maxlength="255" :disabled="$locked" />
                <x-hr::field.select wire:model="rows.{{ $index }}.status" :label="__('hr_employees.records.fields.status')" required :disabled="$locked">
                    @foreach ([1, 2, 3, 4, 5] as $courseStatus)
                        <option value="{{ $courseStatus }}">{{ __('hr_employees.records.course_status.'.$courseStatus) }}</option>
                    @endforeach
                </x-hr::field.select>
                <x-hr::field.input wire:model="rows.{{ $index }}.end_date" :label="__('hr_employees.records.fields.end_date')" type="date" :disabled="$locked" />
                <x-hr::field.input wire:model="rows.{{ $index }}.duration" :label="__('hr_employees.records.fields.duration')" maxlength="255" :disabled="$locked" />
                <div class="flex items-end">
                    <x-hr::field.check wire:model="rows.{{ $index }}.has_certificate" :label="__('hr_employees.records.fields.has_certificate')" :disabled="$locked" />
                </div>
                <div class="md:col-span-2 lg:col-span-3">
                    <x-hr::field.label :for="'record-notes-'.$index">{{ __('hr_employees.records.fields.notes') }}</x-hr::field.label>
                    <textarea id="record-notes-{{ $index }}" wire:model="rows.{{ $index }}.notes" rows="3" @disabled($locked) class="hr-field"></textarea>
                    <x-hr::field.error :name="'rows.'.$index.'.notes'" />
                </div>
            @endif

            @if (! $locked)
                <div class="md:col-span-2 {{ $kind === 'course' ? 'lg:col-span-3' : '' }}">
                    <x-hr::field.label :for="'record-file-'.$index">{{ __('hr_employees.records.file') }}</x-hr::field.label>
                    <input id="record-file-{{ $index }}" type="file" wire:model="{{ $fileModel }}" accept=".jpg,.jpeg,.png,.pdf" class="hr-field" />
                    @if (($row['id'] ?? null) !== null)
                        <p class="hr-hint">{{ __('hr_employees.records.file_replace_help') }}</p>
                    @endif
                    <x-hr::field.error :name="$fileModel" />
                </div>
            @endif
        </div>
    @empty
        <p class="hr-hint mb-6" data-test="records-empty">{{ __('hr_employees.records.none') }}</p>
    @endforelse

    <div class="flex flex-wrap items-center gap-3">
        <x-hr::button variant="secondary" wire:click="addRow" data-test="add-row">+ {{ __('hr_employees.form_tabs.records.add_row') }}</x-hr::button>
        <x-hr::button variant="primary" type="submit" data-test="save-records" wire:loading.attr="disabled" wire:target="save">{{ __('hr_employees.form_tabs.records.save_'.$kind) }}</x-hr::button>
    </div>
</form>
