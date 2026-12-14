@props(['locked' => false, 'asked' => false])

{{-- M4: the vacancy's keywords. Every CV of the campaign is scored against
     them, so the list is short on purpose (recruitment.cv.max_keywords).
     Enter or a comma adds one; the server trims, drops repeats and enforces
     the limits again. At least one is required: the automatic shortlist ranks
     by them (hc-hr decision 2026-12-01). Read the
     shared $errors bag, so this file stays plain Blade (AppServiceProvider::BladeOnlyComponents). --}}
@php
    $max = max(1, (int) \Modules\Hr\Support\Recruitment\RecruitmentConfig::get('recruitment.cv.max_keywords', 15));
    $maxLength = (int) \Modules\Hr\Support\Recruitment\RecruitmentConfig::get('recruitment.cv.keyword_max_length', 60);
    $error = $errors->first('data.skills') ?: collect($errors->getMessages())
        ->filter(fn ($messages, $key) => str_starts_with((string) $key, 'data.skills.'))
        ->flatten()
        ->first();
@endphp

<div
    x-data="{
        items: $wire.entangle('data.skills'),
        draft: '',
        max: {{ $max }},
        maxLength: {{ $maxLength }},
        get list() { return Array.isArray(this.items) ? this.items : []; },
        add() {
            const parts = this.draft.split(/[,،\n]/).map((part) => part.trim().replace(/\s+/g, ' ')).filter(Boolean);
            const next = [...this.list];
            for (const part of parts) {
                if (next.length >= this.max) break;
                if (! next.some((keyword) => keyword.toLowerCase() === part.toLowerCase())) next.push(part.slice(0, this.maxLength));
            }
            this.items = next;
            this.draft = '';
        },
        remove(index) { const next = [...this.list]; next.splice(index, 1); this.items = next.length ? next : null; },
    }"
    data-request-keywords
>
    <div class="mb-1 flex flex-wrap items-center gap-2">
        <label for="request-keywords" class="form-label">{{ __('hr_recruitment.skills') }} <span class="text-status-critical" aria-hidden="true">*</span></label>
        <span class="ms-auto text-xs text-secondary-medium tabular-nums dark:text-ink-muted" aria-live="polite"
            x-text="@js(__('hr_recruitment.form_ui.skills_count', ['count' => '__C__', 'max' => $max])).replace('__C__', list.length)"></span>
    </div>

    <ul class="mb-2 flex flex-wrap gap-2" x-show="list.length" aria-label="{{ __('hr_recruitment.skills') }}">
        <template x-for="(keyword, index) in list" :key="keyword">
            <li class="inline-flex items-center gap-1 rounded-full bg-secondary-soft px-3 py-1 text-sm dark:bg-surface-2">
                <span dir="auto" x-text="keyword"></span>
                @unless ($locked)
                    <flux:button variant="ghost"  type="button" x-on:click="remove(index)"
                        class="-me-1 inline-flex size-6 items-center justify-center rounded-full hover:bg-secondary-light/40"
                        x-bind:aria-label="{{ \Illuminate\Support\Js::from(__('hr_recruitment.form_ui.skills_remove', ['keyword' => '__K__'])) }}.replace('__K__', keyword)">
                        <span aria-hidden="true">×</span>
                    </flux:button>
                @endunless
            </li>
        </template>
    </ul>

    @unless ($locked)
        <div class="flex gap-2" x-show="list.length < max">
            <div class="form-box min-w-0 flex-1" @if ($error) data-invalid @endif>
                <input id="request-keywords" type="text" dir="auto" class="form-box-input"
                    x-model="draft"
                    maxlength="{{ $maxLength }}"
                    x-on:keydown.enter.prevent="add()"
                    x-on:keydown.comma.prevent="add()"
                    x-on:blur="add()"
                    placeholder="{{ __('hr_recruitment.form_ui.skills_placeholder') }}"
                    aria-describedby="request-keywords-help{{ $error ? ' request-keywords-error' : '' }}"
                    @if ($error) aria-invalid="true" @endif>
            </div>
            <x-button :loading="false" type="button" variant="quiet" x-on:click="add()">{{ __('hr_recruitment.form_ui.skills_add') }}</x-button>
        </div>
    @endunless

    <p id="request-keywords-help" class="form-help">{{ __('hr_recruitment.form_ui.skills_help', ['max' => $max, 'length' => $maxLength]) }}</p>
    @if ($locked)
        <p class="form-help">{{ __('hr_recruitment.hub.field_locked') }}</p>
    @endif
    @if ($error)
        <p id="request-keywords-error" class="form-error" role="alert">
            <flux:icon.exclamation-circle variant="micro" class="size-3.5 shrink-0" />
            {{ $error }}
        </p>
    @endif
</div>
