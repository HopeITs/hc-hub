@extends('hr::components.recruitment.careers-layout')

@section('title', $job_post['job_title'] ?: __('hr_recruitment.careers.title'))
@section('meta_description', $job_post['body'][$locale] ?: __('hr_recruitment.careers.meta_description'))
@section('robots', $link_mode === 'public_open' ? 'index, follow' : 'noindex, nofollow')

@section('content')
@php
    $direction = $locale === 'ar' ? 'rtl' : 'ltr';
    $title = $job_post['title'][$locale] ?: $job_post['title']['en'];
    $body = $job_post['body'][$locale] ?: $job_post['body']['en'];
    $sections = collect($form['sections'])->keyBy('key');
    $fieldsBySection = collect($form['fields'])->groupBy('section');
    $stepCount = $fieldsBySection->count();
    $internal ??= null;
    $invitation ??= null;
    $invitedEmail = ($invitation['state'] ?? null) === 'ready' ? $invitation['email'] : null;
    $showForm = ($internal === null || $internal['state'] === 'ready')
        && ($invitation === null || $invitation['state'] === 'ready');
    $prefill = $internal['prefill'] ?? ($invitedEmail !== null ? ['email' => $invitedEmail] : []);
    $careerUrl = fn (string $language): string => route('hr.careers.show', [
        'token' => request()->route('token'),
        'lang' => $language,
    ]);
    $canonicalUrl = $careerUrl($locale);
@endphp

<main dir="{{ $direction }}" class="mx-auto w-full max-w-4xl px-4 py-6 sm:px-6 sm:py-10">
    {{-- The language lives in the link (?lang=), not the session: a shared vacancy link opens in the language it was sent in. --}}
    <nav class="mb-4 flex items-center justify-end gap-2" aria-labelledby="career-language-label" data-career-language-switch>
        <span id="career-language-label" class="flex items-center gap-1.5 text-sm font-semibold text-secondary-medium">
            <flux:icon.language variant="micro" class="size-4" />
            {{ __('hr_recruitment.careers.language') }}
        </span>
        <span class="inline-flex items-center gap-1 rounded-full bg-secondary-soft/40 p-1">
            @foreach (\App\Enums\Locale::cases() as $language)
                @php
                    $isCurrentLanguage = $language->value === $locale;
                @endphp
                <a
                    href="{{ $careerUrl($language->value) }}"
                    hreflang="{{ $language->value }}"
                    lang="{{ $language->value }}"
                    @if ($isCurrentLanguage) aria-current="page" @endif
                    @class([
                        'inline-flex min-h-11 touch-manipulation items-center rounded-full px-4 text-sm transition-colors',
                        'bg-white font-bold text-secondary-dark shadow-sm' => $isCurrentLanguage,
                        'font-semibold text-secondary-medium hover:text-secondary-dark' => ! $isCurrentLanguage,
                    ])
                >{{ __('hr_recruitment.careers.language_'.$language->value) }}</a>
            @endforeach
        </span>
    </nav>

    <x-hr::recruitment.public-brand-banner />

    <section class="mt-4 overflow-hidden rounded-[16px] border border-neutral-200 bg-white shadow-card">
        <div class="border-t-[7px] border-primary px-6 py-6 sm:px-9 sm:py-8">
            <div class="flex flex-wrap items-start justify-between gap-4">
                <div>
                    <p class="text-sm font-semibold uppercase tracking-wide text-primary">{{ __('hr_recruitment.careers.vacancy_announcement') }}</p>
                    <h1 class="mt-2 text-title font-bold leading-tight text-neutral-900">{{ $title }}</h1>
                </div>
                @if ($link_mode === 'invitation_only')
                    <span class="rounded-full border border-primary bg-white px-3 py-1 text-sm font-semibold text-primary">{{ __('hr_recruitment.careers.invitation_only') }}</span>
                @elseif ($internal)
                    <span class="rounded-full border border-primary bg-white px-3 py-1 text-sm font-semibold text-primary">{{ __('hr_recruitment.careers.internal.badge') }}</span>
                @endif
            </div>

            <div class="mt-5 flex flex-wrap gap-x-6 gap-y-2 text-base text-neutral-600">
                @if ($job_post['city']) <p><strong>{{ __('hr_recruitment.careers.city') }}:</strong> {{ $job_post['city'] }}</p> @endif
                @if ($job_post['program']) <p><strong>{{ __('hr_recruitment.careers.program') }}:</strong> {{ $job_post['program'] }}</p> @endif
                @if ($context['weekly_hours']) <p><strong>{{ __('hr_recruitment.careers.working_hours') }}:</strong> {{ $context['weekly_hours'] }}</p> @endif
                @if ($context['deadline']) <p><strong>{{ __('hr_recruitment.careers.deadline') }}:</strong> {{ $context['deadline'] }}</p> @endif
                @if ($age_range['minimum'] !== null && $age_range['maximum'] !== null)
                    <p><strong>{{ __('hr_recruitment.careers.age_requirement') }}:</strong> {{ __('hr_recruitment.careers.age_requirement_value', ['minimum' => $age_range['minimum'], 'maximum' => $age_range['maximum']]) }}</p>
                @endif
            </div>

            @if ($body)
                <div class="mt-6 whitespace-pre-line border-t border-neutral-200 pt-5 text-base leading-7 text-neutral-700">{{ $body }}</div>
            @endif
        </div>
    </section>

    @if (($context['responsibilities'][$locale] ?? $context['responsibilities']['en'] ?? '') || ($context['qualifications'][$locale] ?? $context['qualifications']['en'] ?? ''))
        <section class="mt-4 rounded-[16px] border border-neutral-200 bg-white px-6 py-6 shadow-card sm:px-9">
            @if ($responsibilities = ($context['responsibilities'][$locale] ?? $context['responsibilities']['en'] ?? ''))
                <h2 class="font-bold text-neutral-900">{{ __('hr_recruitment.careers.responsibilities') }}</h2>
                <p class="mt-2 whitespace-pre-line text-base leading-7 text-neutral-700">{{ $responsibilities }}</p>
            @endif
            @if ($qualifications = ($context['qualifications'][$locale] ?? $context['qualifications']['en'] ?? ''))
                <h2 class="mt-5 font-bold text-neutral-900">{{ __('hr_recruitment.careers.qualifications') }}</h2>
                <p class="mt-2 whitespace-pre-line text-base leading-7 text-neutral-700">{{ $qualifications }}</p>
            @endif
        </section>
    @endif

    @if ($internal)
        <x-hr::recruitment.internal-applicant-card :internal="$internal" />
    @endif

    @if ($invitation)
        <x-hr::recruitment.invitation-card :invitation="$invitation" :token="request()->route('token')" :locale="$locale" />
    @endif

    @if ($submissionError)
        <div class="mt-4 rounded-md border border-primary bg-white p-4 text-base text-primary" role="alert">
            <p class="font-semibold">{{ $submissionError }}</p>
            @if ($submissionErrors ?? [])
                <ul class="mt-2 list-disc space-y-1 ps-5">
                    @foreach ($submissionErrors as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            @endif
        </div>
    @endif
    @if (! $accepting_applications)
        <div class="mt-4 rounded-[16px] border border-neutral-200 bg-white p-5 text-base text-neutral-700 shadow-card" role="status">
            <p class="font-semibold text-neutral-900">{{ __('hr_recruitment.careers.not_accepting') }}</p>
            <p class="mt-1">{{ __('hr_recruitment.careers.view_only_notice') }}</p>
        </div>
    @endif
    @if ($showForm && $accepting_applications)
    <form
        method="POST"
        action="{{ route('hr.careers.submit', ['token' => request()->route('token')]) }}"
        enctype="multipart/form-data"
        class="mt-4 space-y-4"
        data-recruitment-wizard
        novalidate
    >
        @csrf
        <input type="hidden" name="locale" value="{{ $locale }}">
        <input type="hidden" name="submission_key" value="{{ $submissionKey }}">
        <div class="absolute -start-[10000px] top-auto size-px overflow-hidden" aria-hidden="true">
            <label for="website">{{ __('common.website') }}</label>
            <input id="website" type="text" name="website" tabindex="-1" autocomplete="off">
        </div>

        @if ($stepCount > 1)
            <div class="rounded-[16px] border border-secondary-soft bg-white px-4 py-5 shadow-card sm:px-9">
                <div class="flex flex-wrap items-center justify-between gap-x-4 gap-y-1">
                    <p class="font-semibold text-secondary-dark" aria-live="polite">
                        {{ __('hr_recruitment.careers.step') }} <span data-current-step>1</span> {{ __('hr_recruitment.careers.of') }} {{ $stepCount }}
                    </p>
                    <span class="text-sm text-secondary-medium" data-current-section></span>
                </div>
                <div class="mt-4 grid gap-2" style="grid-template-columns: repeat({{ $stepCount }}, minmax(0, 1fr));" aria-hidden="true">
                    @for ($step = 0; $step < $stepCount; $step++)
                        <span class="h-1.5 rounded-full {{ $step === 0 ? 'bg-primary' : 'bg-secondary-soft' }}" data-progress-segment></span>
                    @endfor
                </div>
            </div>
        @endif

        @foreach ($fieldsBySection as $sectionKey => $sectionFields)
            @php
                $section = $sections->get($sectionKey);
                $sectionLabel = $section['label'][$locale] ?? $section['label']['en'] ?? '';
                $sectionDescription = $section['description'][$locale] ?? $section['description']['en'] ?? '';
            @endphp
            <section
                class="overflow-hidden rounded-[16px] border border-secondary-soft bg-white shadow-card"
                data-wizard-step
                data-section-label="{{ $sectionLabel }}"
                @if (! $loop->first) hidden @endif
            >
                <header class="border-b border-secondary-soft px-4 py-5 sm:px-9" data-career-section-header>
                    <h2 class="flex items-center gap-3 text-lg font-bold text-secondary-dark">
                        <span class="h-5 w-1 shrink-0 rounded-full bg-primary" aria-hidden="true"></span>
                        {{ $sectionLabel }}
                    </h2>
                    @if ($sectionDescription)
                        <p class="mt-1 ps-4 text-sm text-secondary-medium">{{ $sectionDescription }}</p>
                    @endif
                </header>

                <div class="space-y-6 px-4 py-6 sm:px-9">
                    @foreach ($sectionFields as $field)
                        @php
                            $key = $field['key'];
                            $fieldId = 'field-'.$key;
                            $fieldName = 'answers['.$key.']';
                            $label = $field['label'][$locale] ?: $field['label']['en'];
                            $help = $field['help'][$locale] ?: $field['help']['en'];
                        @endphp
                        <div data-career-field="{{ $key }}">
                            @switch($field['type'])
                                @case('textarea')
                                    <x-ui.form-textarea
                                        :id="$fieldId"
                                        :label="$label"
                                        :help="$help ?: null"
                                        :required="$field['required']"
                                        :name="$fieldName"
                                        :placeholder="__('hr_recruitment.careers.your_answer')"
                                    />
                                    @break
                                @case('select')
                                    <x-ui.form-field :label="$label" :for="$fieldId" :required="$field['required']" :help="$help ?: null">
                                        <div class="form-box">
                                            <select
                                                id="{{ $fieldId }}"
                                                name="{{ $fieldName }}"
                                                class="form-box-input cursor-pointer"
                                                @if ($field['required']) required aria-required="true" @endif
                                                @if ($help) aria-describedby="{{ $fieldId }}-help" @endif
                                            >
                                                <option value="">{{ __('hr_recruitment.careers.choose') }}</option>
                                                @foreach ($field['options'] as $option)
                                                    <option value="{{ $option['value'] }}">{{ $option['label'][$locale] ?: $option['label']['en'] }}</option>
                                                @endforeach
                                            </select>
                                        </div>
                                    </x-ui.form-field>
                                    @break
                                @case('radio')
                                @case('checkbox')
                                    <fieldset @if ($help) aria-describedby="{{ $fieldId }}-help" @endif>
                                        <legend id="{{ $fieldId }}-label" class="form-label">
                                            {{ $label }}
                                            @if ($field['required'])
                                                <span class="form-required" aria-hidden="true">*</span>
                                            @endif
                                        </legend>
                                        @if ($help)
                                            <p id="{{ $fieldId }}-help" class="form-help mb-2">{{ $help }}</p>
                                        @endif
                                        <div class="grid gap-2">
                                            @foreach ($field['type'] === 'radio' ? $field['options'] : [['value' => '1', 'label' => ['en' => __('hr_recruitment.careers.agree'), $locale => __('hr_recruitment.careers.agree')]]] as $option)
                                                <label class="flex min-h-11 cursor-pointer items-center gap-3 rounded-lg border border-secondary-soft bg-white px-3.5 py-2 text-base text-secondary-dark hover:border-secondary-light has-checked:border-primary">
                                                    <input
                                                        type="{{ $field['type'] }}"
                                                        name="{{ $fieldName }}"
                                                        value="{{ $option['value'] }}"
                                                        class="size-5 shrink-0 cursor-pointer accent-primary"
                                                        @if ($field['required']) required @endif
                                                    >
                                                    <span>{{ $option['label'][$locale] ?: $option['label']['en'] }}</span>
                                                </label>
                                            @endforeach
                                        </div>
                                    </fieldset>
                                    @break
                                @case('file')
                                    <x-ui.form-field :label="$label" :for="$fieldId" :required="$field['required']" :help="$help ?: null">
                                        {{-- The input sits inside the button-look label: Tab reaches it, Space or Enter opens the picker. --}}
                                        <label class="inline-flex min-h-11 cursor-pointer items-center gap-2 rounded-lg border border-secondary-light bg-white px-4 text-base font-semibold text-secondary-dark hover:bg-secondary-soft/40 has-focus-visible:outline-2 has-focus-visible:outline-offset-2 has-focus-visible:outline-primary">
                                            <input
                                                id="{{ $fieldId }}"
                                                type="file"
                                                name="{{ $fieldName }}{{ $field['multiple'] ? '[]' : '' }}"
                                                accept="{{ collect($field['accept'])->map(fn ($extension) => '.'.$extension)->implode(',') }}"
                                                class="sr-only"
                                                data-file-input
                                                @if ($field['multiple']) multiple @endif
                                                @if ($field['required']) required aria-required="true" @endif
                                                @if ($help) aria-describedby="{{ $fieldId }}-help" @endif
                                            >
                                            <flux:icon.arrow-up-tray variant="micro" class="size-4" />
                                            {{ __('hr_recruitment.careers.add_file') }}
                                        </label>
                                        <p class="mt-2 text-sm text-secondary-medium" data-file-name aria-live="polite">{{ __('hr_recruitment.careers.no_file_selected') }}</p>
                                    </x-ui.form-field>
                                    @break
                                @default
                                    @php
                                        $workEmail = $internal && $key === 'email';
                                        $invitedEmailField = $invitedEmail !== null && $field['type'] === 'email';
                                        $isPhone = $key === 'phone';
                                        $isBirthDate = $key === 'date_of_birth';
                                        $hasAgeRange = $age_range['minimum'] !== null && $age_range['maximum'] !== null;
                                        $isNameField = in_array($key, \Modules\Hr\Actions\Recruitment\RecruitmentApplicationFormService::NAME_FIELDS, true);
                                        $note = match (true) {
                                            $isPhone => __('hr_recruitment.careers.phone_help'),
                                            $isBirthDate && $hasAgeRange => __('hr_recruitment.careers.age_help', ['minimum' => $age_range['minimum'], 'maximum' => $age_range['maximum']]),
                                            $isBirthDate => null,
                                            $workEmail => __('hr_recruitment.careers.internal.work_email_note'),
                                            $invitedEmailField => __('hr_recruitment.careers.invitation.email_note'),
                                            isset($prefill[$key]) => __('hr_recruitment.careers.internal.from_record'),
                                            default => null,
                                        };
                                        $fieldHelp = collect([$help, $note])->filter()->implode(' ');
                                        /* A name is typed in its own script, whatever the page language; email and phone are always left to right. */
                                        $inputAttributes = array_filter([
                                            'name' => $fieldName,
                                            'value' => $prefill[$key] ?? '',
                                            'placeholder' => $field['type'] === 'date' ? null : __('hr_recruitment.careers.your_answer'),
                                            'dir' => match (true) {
                                                $isNameField => str_ends_with($key, '_ar') ? 'rtl' : 'ltr',
                                                in_array($field['type'], ['email', 'tel'], true) => 'ltr',
                                                default => null,
                                            },
                                            'lang' => $isNameField ? (str_ends_with($key, '_ar') ? 'ar' : 'en') : null,
                                            'inputmode' => $isPhone ? 'numeric' : null,
                                            'pattern' => $isPhone ? '09[0-9]{8}' : null,
                                            'minlength' => $isPhone ? '10' : null,
                                            'maxlength' => $isPhone ? '10' : null,
                                            'autocomplete' => $isPhone ? 'tel' : null,
                                            'data-phone-input' => $isPhone,
                                            'max' => $isBirthDate ? today()->toDateString() : null,
                                            'data-birthdate-input' => $isBirthDate,
                                            'data-birthdate-error-message' => $isBirthDate ? __('hr_recruitment.careers.errors.invalid_birth_date') : null,
                                            'data-minimum-age' => $isBirthDate && $hasAgeRange ? (string) $age_range['minimum'] : null,
                                            'data-maximum-age' => $isBirthDate && $hasAgeRange ? (string) $age_range['maximum'] : null,
                                            'data-age-error-message' => $isBirthDate && $hasAgeRange ? __('hr_recruitment.careers.age_ineligible', ['minimum' => $age_range['minimum'], 'maximum' => $age_range['maximum']]) : null,
                                            'readonly' => $workEmail || $invitedEmailField,
                                        ], fn (mixed $value): bool => $value !== null && $value !== false);
                                    @endphp
                                    <x-ui.form-input
                                        :id="$fieldId"
                                        :type="in_array($field['type'], ['email', 'tel', 'number', 'date', 'url'], true) ? $field['type'] : 'text'"
                                        :label="$label"
                                        :help="$fieldHelp !== '' ? $fieldHelp : null"
                                        :required="$field['required']"
                                        :attributes="new \Illuminate\View\ComponentAttributeBag($inputAttributes)"
                                    />
                                    @if ($isPhone)
                                        <p id="{{ $fieldId }}-format-error" data-phone-format-error class="form-error" role="alert" hidden>
                                            <flux:icon.exclamation-circle variant="micro" class="size-3.5 shrink-0" />
                                            {{ __('hr_recruitment.careers.errors.invalid_phone') }}
                                        </p>
                                    @elseif ($isBirthDate)
                                        <p id="{{ $fieldId }}-birthdate-error" data-birthdate-error class="form-error" role="alert" hidden>
                                            <flux:icon.exclamation-circle variant="micro" class="size-3.5 shrink-0" />
                                            {{ __('hr_recruitment.careers.errors.invalid_birth_date') }}
                                        </p>
                                        @if ($hasAgeRange)
                                            <p id="{{ $fieldId }}-age-error" data-age-error class="form-error" role="alert" hidden>
                                                <flux:icon.exclamation-circle variant="micro" class="size-3.5 shrink-0" />
                                                {{ __('hr_recruitment.careers.age_ineligible', ['minimum' => $age_range['minimum'], 'maximum' => $age_range['maximum']]) }}
                                            </p>
                                        @endif
                                    @endif
                            @endswitch
                        </div>
                    @endforeach
                </div>

                <footer class="flex flex-wrap items-center justify-between gap-3 border-t border-secondary-soft px-4 py-4 sm:px-9">
                    <div>
                        @if (! $loop->first)
                            <x-ui.button type="button" tone="neutral" size="lg" data-wizard-previous>
                                {{ __('hr_recruitment.careers.previous') }}
                            </x-ui.button>
                        @endif
                    </div>

                    @if (! $loop->last)
                        <x-ui.button type="button" tone="primary" size="lg" data-wizard-next>
                            {{ __('hr_recruitment.careers.next') }}
                        </x-ui.button>
                    @else
                        <x-ui.button type="submit" tone="primary" size="lg" data-career-submit data-busy-label="{{ __('hr_recruitment.careers.submitting') }}">
                            <span data-submit-label>{{ __('hr_recruitment.careers.submit_application') }}</span>
                        </x-ui.button>
                    @endif
                </footer>
            </section>
        @endforeach
    </form>
    @endif

    <footer class="py-8 text-center text-sm text-neutral-500">© {{ now()->year }} {{ __('common.organisation_name') }}</footer>
</main>
@endsection

@if ($showForm && $accepting_applications)
@push('scripts')
<script nonce="{{ Vite::cspNonce() }}">
    document.addEventListener('DOMContentLoaded', () => {
        const form = document.querySelector('[data-recruitment-wizard]');
        if (!form) return;

        const canonicalUrl = @json($canonicalUrl);
        if (window.location.pathname.endsWith('/applications') && window.history?.replaceState) {
            window.history.replaceState({}, document.title, canonicalUrl);
        }

        const steps = Array.from(form.querySelectorAll('[data-wizard-step]'));
        const segments = Array.from(form.querySelectorAll('[data-progress-segment]'));
        const currentStep = form.querySelector('[data-current-step]');
        const currentSection = form.querySelector('[data-current-section]');
        const submitButton = form.querySelector('[data-career-submit]');
        const submitLabel = submitButton?.querySelector('[data-submit-label]');
        const submitText = submitLabel?.textContent ?? '';
        let activeStep = 0;
        let sending = false;

        const fieldOf = (input) => input.closest('[data-career-field]');

        const validatePhone = (input) => {
            if (!input) return true;

            const valid = input.value === '' || /^09[0-9]{8}$/.test(input.value);
            const error = fieldOf(input)?.querySelector('[data-phone-format-error]');
            input.setCustomValidity(valid ? '' : @json(__('hr_recruitment.careers.errors.invalid_phone')));
            if (error) error.hidden = valid;

            return valid;
        };

        const ageOnDate = (dateValue) => {
            const parts = dateValue.split('-').map(Number);
            if (parts.length !== 3 || parts.some(Number.isNaN)) return null;

            const birthDate = new Date(parts[0], parts[1] - 1, parts[2]);
            if (birthDate.getFullYear() !== parts[0] || birthDate.getMonth() !== parts[1] - 1 || birthDate.getDate() !== parts[2]) return null;

            const today = new Date();
            let age = today.getFullYear() - birthDate.getFullYear();
            const birthdayHasPassed = today.getMonth() > birthDate.getMonth()
                || (today.getMonth() === birthDate.getMonth() && today.getDate() >= birthDate.getDate());

            if (!birthdayHasPassed) age -= 1;

            return age;
        };

        const validateBirthDate = (input) => {
            if (!input || input.value === '') return true;

            const ageError = fieldOf(input)?.querySelector('[data-age-error]');
            const dateError = fieldOf(input)?.querySelector('[data-birthdate-error]');
            const clear = () => { if (ageError) ageError.hidden = true; if (dateError) dateError.hidden = true; };

            const age = ageOnDate(input.value);
            const parts = input.value.split('-').map(Number);
            const today = new Date();
            today.setHours(0, 0, 0, 0);
            const picked = parts.length === 3 && !parts.some(Number.isNaN)
                ? new Date(parts[0], parts[1] - 1, parts[2])
                : null;

            // A real calendar date, strictly before today.
            if (age === null || picked === null || picked >= today) {
                clear();
                input.setCustomValidity(input.dataset.birthdateErrorMessage);
                if (dateError) dateError.hidden = false;
                return false;
            }

            // Age range, only when the campaign fixed one.
            if ((input.dataset.minimumAge ?? '') !== '') {
                const minimum = Number(input.dataset.minimumAge);
                const maximum = Number(input.dataset.maximumAge);
                if (age < minimum || age > maximum) {
                    clear();
                    input.setCustomValidity(input.dataset.ageErrorMessage);
                    if (ageError) ageError.hidden = false;
                    return false;
                }
            }

            clear();
            input.setCustomValidity('');
            return true;
        };

        form.querySelectorAll('[data-phone-input]').forEach((input) => {
            input.addEventListener('input', () => {
                input.value = input.value
                    .replace(/[٠-٩]/g, (digit) => String('٠١٢٣٤٥٦٧٨٩'.indexOf(digit)))
                    .replace(/[^0-9]/g, '')
                    .slice(0, 10);
                validatePhone(input);
            });
            input.addEventListener('blur', () => validatePhone(input));
        });

        form.querySelectorAll('[data-birthdate-input]').forEach((input) => {
            input.addEventListener('change', () => validateBirthDate(input));
            input.addEventListener('blur', () => validateBirthDate(input));
        });

        const showStep = (index, focus = true) => {
            activeStep = Math.max(0, Math.min(index, steps.length - 1));
            steps.forEach((step, stepIndex) => { step.hidden = stepIndex !== activeStep; });
            segments.forEach((segment, segmentIndex) => {
                segment.classList.toggle('bg-primary', segmentIndex <= activeStep);
                segment.classList.toggle('bg-secondary-soft', segmentIndex > activeStep);
            });
            if (currentStep) currentStep.textContent = String(activeStep + 1);
            if (currentSection) currentSection.textContent = steps[activeStep]?.dataset.sectionLabel ?? '';

            if (focus) {
                steps[activeStep]?.scrollIntoView({ behavior: 'smooth', block: 'start' });
                steps[activeStep]?.querySelector('input:not([disabled]), select:not([disabled]), textarea:not([disabled])')?.focus({ preventScroll: true });
            }
        };

        const validateStep = (index) => {
            const controls = Array.from(steps[index]?.querySelectorAll('input:not([disabled]), select:not([disabled]), textarea:not([disabled])') ?? []);
            controls.filter((control) => control.matches('[data-phone-input]')).forEach(validatePhone);
            controls.filter((control) => control.matches('[data-birthdate-input]')).forEach(validateBirthDate);
            const invalid = controls.find((control) => !control.checkValidity());
            if (!invalid) return true;

            showStep(index, false);
            invalid.reportValidity();
            invalid.focus({ preventScroll: true });
            invalid.scrollIntoView({ behavior: 'smooth', block: 'center' });
            return false;
        };

        form.querySelectorAll('[data-wizard-next]').forEach((button) => {
            button.addEventListener('click', () => {
                if (validateStep(activeStep)) showStep(activeStep + 1);
            });
        });

        form.querySelectorAll('[data-wizard-previous]').forEach((button) => {
            button.addEventListener('click', () => showStep(activeStep - 1));
        });

        form.querySelectorAll('[data-file-input]').forEach((input) => {
            input.addEventListener('change', () => {
                const output = fieldOf(input)?.querySelector('[data-file-name]');
                if (!output) return;
                const names = Array.from(input.files ?? []).map((file) => file.name);
                output.textContent = names.length ? names.join(', ') : @json(__('hr_recruitment.careers.no_file_selected'));
            });
        });

        // Sending: the button is locked and says so, so a slow upload is never sent twice.
        const setSending = (state) => {
            sending = state;
            if (!submitButton) return;
            submitButton.disabled = state;
            submitButton.setAttribute('aria-busy', String(state));
            if (submitLabel) submitLabel.textContent = state ? submitButton.dataset.busyLabel : submitText;
        };

        form.addEventListener('submit', (event) => {
            if (sending) {
                event.preventDefault();
                return;
            }

            for (let index = 0; index < steps.length; index += 1) {
                if (!validateStep(index)) {
                    event.preventDefault();
                    return;
                }
            }

            setSending(true);
        });

        // Back from the next page restores this one from the cache: unlock the button again.
        window.addEventListener('pageshow', () => setSending(false));

        showStep(0, false);
    });
</script>
@endpush
@endif
