<?php

use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;
use Modules\Hr\Actions\Employees\SaveEmployeeAttachment;
use Modules\Hr\Actions\Employees\SaveEmployeeRecord;
use Modules\Hr\Enums\KinshipType;
use Modules\Hr\Livewire\Concerns\Employees\ReadsEmployeeProfile;
use Modules\Hr\Support\Employees\EnumLabel;
use Modules\Hr\Support\Employees\HrMedia;
use Modules\Hr\Support\Employees\ProfileEditNotifier;

/*
 * The Relatives and Attachments tabs of the employee form, laid out as HR's
 * relatives-fields / attachments-fields: every row is edited in place, rows
 * are added and removed, and one Save button writes the tab.
 *
 *     <livewire:hr::employees.form-family :employee-id="$id" kind="relative" />
 *     <livewire:hr::employees.form-family :employee-id="$id" kind="attachment" />
 *
 * Same access as the profile's Family tab: relatives and documents are private
 * (the employee and HR in their city). HR in scope may add, change and remove
 * rows; the employee on their own active record may only add relatives. Every
 * write goes through SaveEmployeeRecord / SaveEmployeeAttachment, which check
 * the employee gate again.
 */
new class extends Component {
    use ReadsEmployeeProfile;
    use WithFileUploads;

    #[Locked]
    public string $kind = 'relative';

    /** @var list<array<string, mixed>> */
    public array $rows = [];

    public function mount(int $employeeId, string $kind = 'relative'): void
    {
        abort_unless(in_array($kind, ['relative', 'attachment'], true), 404);

        $this->employeeId = $employeeId;
        $this->kind = $kind;

        $this->resolveAccess();
        abort_unless($this->canViewPrivate && $this->mayWrite(), 403);

        $this->loadRows();
    }

    public function addRow(): void
    {
        abort_unless($this->mayWrite(), 403);

        $this->rows[] = $this->blankRow();
    }

    public function removeRow(int $index): void
    {
        abort_unless(isset($this->rows[$index]), 404);

        $id = $this->rows[$index]['id'] ?? null;

        if ($id !== null) {
            abort_unless($this->canEdit, 403);

            $this->kind === 'attachment'
                ? app(SaveEmployeeAttachment::class)->delete($this->employee, (int) $id)
                : app(SaveEmployeeRecord::class)->delete($this->employee, 'relative', (int) $id);

            Flux::toast(variant: 'success', text: __('hr_employees.toasts.record_deleted'));
        }

        unset($this->rows[$index]);
        $this->rows = array_values($this->rows);
        $this->resetValidation();
    }

    public function save(): void
    {
        abort_unless($this->mayWrite(), 403);

        $this->validate($this->rules(), [], $this->attributes());

        $ownAdd = ! $this->canEdit;

        foreach ($this->rows as $row) {
            if ($ownAdd && ($row['id'] ?? null) !== null) {
                continue;
            }

            $id = $row['id'] !== null ? (int) $row['id'] : null;

            if ($this->kind === 'attachment') {
                $file = $row['file'] instanceof TemporaryUploadedFile ? $row['file'] : null;
                app(SaveEmployeeAttachment::class)->handle($this->employee, $id, trim((string) $row['name']), (string) ($row['category'] ?? ''), $file);

                continue;
            }

            $data = ['name' => trim((string) $row['name']), 'phone' => filled($row['phone']) ? trim((string) $row['phone']) : null, 'relation' => (string) $row['relation']];
            app(SaveEmployeeRecord::class)->handle($this->employee, 'relative', $id, $data);

            if ($ownAdd) {
                app(ProfileEditNotifier::class)->entryAdded(Auth::user(), $this->employee, 'relative', $data);
            }
        }

        $this->loadRows();
        Flux::toast(variant: 'success', text: __($ownAdd ? 'hr_employees.toasts.record_added_own' : 'hr_employees.toasts.record_saved'));
    }

    /**
     * HR in scope may write both kinds; the employee only adds relatives.
     */
    protected function mayWrite(): bool
    {
        return $this->canEdit || ($this->kind === 'relative' && $this->isSelf && SaveEmployeeRecord::mayAddOwn(Auth::user(), $this->employee, 'relative'));
    }

    protected function loadRows(): void
    {
        unset($this->employee);

        $this->rows = $this->kind === 'attachment'
            ? HrMedia::for(HrMedia::EMPLOYEE, $this->employeeId, 'attachments')->map(fn ($media): array => [
                'id' => (int) $media->id,
                'name' => HrMedia::property($media, 'name', (string) $media->name),
                'category' => HrMedia::property($media, 'category'),
                'file' => null,
                'file_name' => (string) $media->file_name,
            ])->values()->all()
            : $this->employee->relatives()->orderBy('id')->get()->map(fn ($relative): array => [
                'id' => (int) $relative->id,
                'name' => (string) $relative->name,
                'phone' => (string) ($relative->phone ?? ''),
                'relation' => (string) $relative->relation,
            ])->all();

        $this->resetValidation();
    }

    /**
     * @return array<string, mixed>
     */
    protected function blankRow(): array
    {
        return $this->kind === 'attachment'
            ? ['id' => null, 'name' => '', 'category' => '', 'file' => null, 'file_name' => '']
            : ['id' => null, 'name' => '', 'phone' => '', 'relation' => ''];
    }

    /**
     * The same rules as the profile's record dialog, one set per row.
     *
     * @return array<string, mixed>
     */
    protected function rules(): array
    {
        $rules = [];

        foreach ($this->rows as $index => $row) {
            $rules["rows.$index.name"] = ['required', 'string', 'max:255'];

            if ($this->kind === 'attachment') {
                $rules["rows.$index.category"] = ['nullable', Rule::in(SaveEmployeeAttachment::CATEGORIES)];
                $rules["rows.$index.file"] = [($row['id'] ?? null) === null ? 'required' : 'nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:10240'];

                continue;
            }

            $rules["rows.$index.phone"] = ['nullable', 'string', 'max:255'];
            $rules["rows.$index.relation"] = ['required', Rule::enum(KinshipType::class)];
        }

        return $rules;
    }

    /**
     * @return array<string, string>
     */
    protected function attributes(): array
    {
        return [
            'rows.*.name' => __('hr_employees.records.fields.name'),
            'rows.*.phone' => __('hr_employees.records.fields.phone'),
            'rows.*.relation' => __('hr_employees.records.fields.relation'),
            'rows.*.category' => __('hr_employees.records.fields.category'),
            'rows.*.file' => __('hr_employees.records.file'),
        ];
    }
};
?>

<div data-test="form-family-{{ $kind }}">
    <form wire:submit="save" class="space-y-6">
        @php
            $isAttachment = $kind === 'attachment';
        @endphp

        @foreach ($rows as $index => $row)
            @php
                $locked = ! $canEdit && $row['id'] !== null;
            @endphp
            <div wire:key="family-{{ $kind }}-{{ $index }}-{{ $row['id'] ?? 'new' }}" @class(['hr-section', 'md:grid-cols-2' => $isAttachment, 'md:grid-cols-2 lg:grid-cols-3' => ! $isAttachment]) data-test="family-row">
                @if (! $locked)
                    <div class="flex justify-end md:col-span-full">
                        @if ($row['id'] !== null)
                            <x-hr::button variant="quiet" wire:click="removeRow({{ $index }})" wire:confirm="{{ __('hr_employees.form_tabs.family.remove_confirm') }}" data-test="remove-row">{{ __('hr_employees.form_tabs.family.remove') }}</x-hr::button>
                        @else
                            <x-hr::button variant="quiet" wire:click="removeRow({{ $index }})" data-test="remove-row">{{ __('hr_employees.form_tabs.family.remove') }}</x-hr::button>
                        @endif
                    </div>
                @endif

                <x-hr::field.input wire:model="rows.{{ $index }}.name" :label="__('hr_employees.records.fields.name')" maxlength="255" required :disabled="$locked" dir="auto" />

                @if ($isAttachment)
                    <x-hr::field.select wire:model="rows.{{ $index }}.category" :label="__('hr_employees.records.fields.category')" :placeholder="__('hr_employees.form_tabs.family.category_placeholder')">
                        @foreach (SaveEmployeeAttachment::CATEGORIES as $category)
                            <option value="{{ $category }}">{{ __('hr_employees.records.categories.'.$category) }}</option>
                        @endforeach
                    </x-hr::field.select>
                    <div class="md:col-span-2">
                        <x-hr::field.input wire:model="rows.{{ $index }}.file" type="file" :label="__('hr_employees.records.file')" :hint="$row['id'] !== null ? __('hr_employees.records.file_replace_help') : __('hr_employees.form_tabs.family.file_help')" accept=".pdf,.jpg,.jpeg,.png" :required="$row['id'] === null" />
                        @if ($row['id'] !== null)
                            <a href="{{ route('hr.employees.files.download', ['media' => $row['id']]) }}" class="mt-1 inline-block text-body font-semibold text-brand-text underline" dir="ltr">{{ __('hr_employees.form_tabs.family.current_file') }}: {{ $row['file_name'] }}</a>
                        @endif
                    </div>
                @else
                    <x-hr::field.select wire:model="rows.{{ $index }}.relation" :label="__('hr_employees.records.fields.relation')" :placeholder="__('common.select')" required :disabled="$locked">
                        @foreach (EnumLabel::options(KinshipType::class, true) as $value => $label)
                            <option value="{{ $value }}">{{ $label }}</option>
                        @endforeach
                    </x-hr::field.select>
                    <x-hr::field.input wire:model="rows.{{ $index }}.phone" :label="__('hr_employees.records.fields.phone')" type="tel" maxlength="255" dir="ltr" :disabled="$locked" />
                @endif
            </div>
        @endforeach

        @if ($rows === [])
            <p class="text-body text-ink-muted" data-test="family-empty">{{ __('hr_employees.records.none') }}</p>
        @endif

        <div class="flex justify-center">
            <x-hr::button variant="quiet" wire:click="addRow" data-test="add-row">+ {{ __($isAttachment ? 'hr_employees.records.add_attachment' : 'hr_employees.records.add_relative') }}</x-hr::button>
        </div>

        <div class="flex justify-end border-t border-line pt-4">
            <x-hr::button variant="primary" type="submit" data-test="save-family">{{ __($isAttachment ? 'hr_employees.form_tabs.family.save_attachments' : 'hr_employees.form_tabs.family.save_relatives') }}</x-hr::button>
        </div>
    </form>
</div>
