<?php

use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Modules\Hr\Actions\Recruitment\RecruitmentIndicatorRules;
use Modules\Hr\Actions\Recruitment\RecruitmentMatchingIndicators;
use Modules\Hr\Livewire\Concerns\Recruitment\AuthorizesRecruitment;

/*
 * HR's editor for the matching-indicator rules: which criteria are on, the
 * minimum each one falls back to, and how answers and words are read.
 *
 * The values shown are the effective rules (config plus saved changes), and
 * what is saved is validated and audited by RecruitmentIndicatorRules.
 */
new #[Layout('layouts::desk'), Title('hr_recruitment.hub.titles.indicator_rules')] class extends Component
{
    use AuthorizesRecruitment;

    /** @var array<string, bool> indicator key => switched on */
    public array $enabled = [];

    public string $defaultYears = '';

    public string $defaultLevel = '';

    /** @var array<string, array{min: string, max: string}> */
    public array $ranges = [];

    /** @var array<string, string> level => comma-separated words */
    public array $keywords = [];

    /** @var array<string, mixed> the values as last loaded, so the page can list unsaved changes without a round trip */
    #[Locked]
    public array $saved = [];

    public function mount(RecruitmentIndicatorRules $rules): void
    {
        $this->requirePermission('recruitment-indicators.manage');
        $this->load($rules);
    }

    public function save(RecruitmentIndicatorRules $rules): void
    {
        abort_unless($this->may('recruitment-indicators.manage'), 403);
        $this->resetErrorBag();

        try {
            $rules->save($this->viewer(), [
                'disabled' => array_keys(array_filter($this->enabled, fn ($on): bool => ! $on)),
                'default_required_experience_years' => $this->defaultYears,
                'default_required_qualification' => $this->defaultLevel,
                'experience_ranges' => $this->ranges,
                'qualification_keywords' => array_map(
                    fn (string $words): array => preg_split('/[,،\n]+/u', $words) ?: [],
                    $this->keywords,
                ),
            ]);
        } catch (ValidationException $exception) {
            foreach ($exception->errors() as $field => $messages) {
                $this->addError($this->componentField($field), $messages[0]);
            }

            return;
        }

        $this->load($rules);
        unset($this->meta);
        $this->toast(__('hr_recruitment.indicator_rules.saved', ['version' => app(RecruitmentMatchingIndicators::class)->criteriaVersion()]));
    }

    public function resetToDefaults(RecruitmentIndicatorRules $rules): void
    {
        $this->requirePermission('recruitment-indicators.manage');
        $this->resetErrorBag();

        $rules->reset($this->viewer());
        $this->load($rules);
        unset($this->meta);
        $this->toast(__('hr_recruitment.indicator_rules.reset_done'));
    }

    /**
     * What the page shows beside the form: the criteria, the education levels in rank order, and the live rule set.
     *
     * @return array{indicatorKeys: list<string>, levels: list<string>, ranks: array<string, int>, customised: bool, version: string}
     */
    #[Computed]
    public function meta(): array
    {
        $rules = app(RecruitmentIndicatorRules::class);
        $ranks = $rules->get('education_ranks', []);
        asort($ranks);

        return [
            'indicatorKeys' => RecruitmentMatchingIndicators::KEYS,
            'levels' => array_keys($ranks),
            'ranks' => $ranks,
            'customised' => $rules->hasOverrides(),
            'version' => app(RecruitmentMatchingIndicators::class)->criteriaVersion(),
        ];
    }

    private function load(RecruitmentIndicatorRules $rules): void
    {
        $this->enabled = collect(RecruitmentMatchingIndicators::KEYS)
            ->mapWithKeys(fn (string $key): array => [$key => $rules->isEnabled($key)])
            ->all();

        $this->defaultYears = (string) ($rules->get('default_required_experience_years') ?? '');
        $this->defaultLevel = (string) ($rules->get('default_required_qualification') ?? '');

        $this->ranges = collect($rules->get('experience_ranges', []))
            ->map(fn (array $range): array => ['min' => (string) $range[0], 'max' => (string) ($range[1] ?? '')])
            ->all();

        $this->keywords = collect($rules->get('qualification_keywords', []))
            ->only(array_keys($rules->get('education_ranks', [])))
            ->map(fn ($words): string => implode(', ', (array) $words))
            ->all();

        $this->saved = [
            'enabled' => $this->enabled,
            'defaultYears' => $this->defaultYears,
            'defaultLevel' => $this->defaultLevel,
            'ranges' => $this->ranges,
            'keywords' => $this->keywords,
        ];
    }

    /** Service errors are keyed by rule; the form is keyed by property. */
    private function componentField(string $field): string
    {
        return match (true) {
            $field === 'default_required_experience_years' => 'defaultYears',
            $field === 'default_required_qualification' => 'defaultLevel',
            str_starts_with($field, 'experience_ranges.') => 'ranges.'.substr($field, 18),
            str_starts_with($field, 'qualification_keywords.') => 'keywords.'.substr($field, 23),
            default => $field,
        };
    }
};
?>

@php
    use Modules\Hr\Enums\RecruitmentIndicatorOutcome as Outcome;
    use Illuminate\Support\Facades\Lang;
    [$indicatorKeys, $levels, $ranks, $customised, $version] = array_values($this->meta);

    $t = fn (string $key, array $replace = []) => __('hr_recruitment.indicator_rules.'.$key, $replace);

    $rangeLabel = fn (string $option): string => Lang::has('hr_recruitment.indicator_rules.range_options.'.$option)
        ? __('hr_recruitment.indicator_rules.range_options.'.$option)
        : $option;
    $levelLabel = fn (string $level): string => __('hr_recruitment.applicant_ui.indicators.levels.'.$level);
    $criterionName = fn (string $key): string => __('hr_recruitment.applicant_ui.indicators.names.'.$key);

    // Which sources each criterion reads. "indicator" feeds the n-of-m count;
    // "reading" is the separate CV reading shown beside the indicators.
    $sources = [
        'city_match' => ['form' => 'indicator', 'record' => 'indicator'],
        'experience' => ['form' => 'indicator', 'cv' => 'reading'],
        'qualification' => ['form' => 'indicator', 'cv' => 'reading'],
        'industry_experience' => ['form' => 'indicator'],
        'previous_applicant' => ['record' => 'info'],
        'cv_availability' => ['cv' => 'indicator'],
    ];
    // Every case the four criteria without a table of their own can produce
    // (RecruitmentMatchingIndicators::cityMatch(), industryExperience(),
    // cvAvailability(), previousApplicant()).
    $cases = [
        'city_match' => [['met', 'same'], ['not_met', 'different'], ['unknown', 'not_given'], ['not_applicable', 'national']],
        'industry_experience' => [['met', 'declared'], ['partial', 'described'], ['not_met', 'none'], ['unknown', 'not_answered']],
        'previous_applicant' => [['info', 'yes'], ['info', 'no']],
        'cv_availability' => [['met', 'cleared'], ['unknown', 'pending'], ['not_met', 'missing'], ['not_applicable', 'not_asked']],
    ];
    $sourceIcons = ['form' => 'clipboard-document-list', 'cv' => 'document-text', 'record' => 'identification'];

    // Greys only, told apart by fill strength and icon: ink = met, outline = partly, light = not met,
    // faint = does not apply, soft = unknown. Local to this page; other pages keep Outcome::classes().
    $tones = [
        'met' => 'bg-neutral-900 text-white',
        'partial' => 'bg-white dark:bg-surface-1 text-secondary-dark dark:text-ink ring-1 ring-inset ring-neutral-900',
        'not_met' => 'bg-neutral-200 text-neutral-800',
        'not_applicable' => 'bg-neutral-50 text-secondary-medium dark:text-ink-muted ring-1 ring-inset ring-neutral-200',
        'unknown' => 'bg-neutral-100 dark:bg-surface-3 text-secondary-medium dark:text-ink-muted',
        'info' => 'bg-neutral-100 dark:bg-surface-3 text-secondary-dark',
    ];
    $focus = 'focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary';
    $card = 'rounded-surface border border-panel-border bg-white dark:bg-surface-1 shadow-e1';
    $countedNow = count(array_filter($enabled)) - (($enabled['previous_applicant'] ?? false) ? 1 : 0);

    $years = range(0, 10);
    $outcomes = ['met', 'partial', 'not_met', 'not_applicable'];

    $ui = [
        'rangeOptions' => collect(array_keys($ranges))->mapWithKeys(fn ($o) => [$o => $rangeLabel($o)])->all(),
        'levels' => collect($levels)->mapWithKeys(fn ($l) => [$l => ['label' => $levelLabel($l), 'rank' => $ranks[$l]]])->all(),
        'criteria' => collect($indicatorKeys)->mapWithKeys(fn ($k) => [$k => $criterionName($k)])->all(),
        'scored' => array_values(array_diff($indicatorKeys, ['previous_applicant'])),
        'tones' => collect([...$outcomes, 'unknown'])->mapWithKeys(fn ($o) => [$o => $tones[$o]])->all(),
        'outcomes' => collect([...$outcomes, 'unknown'])->mapWithKeys(fn ($o) => [$o => __('hr_recruitment.applicant_ui.indicators.outcomes.'.$o)])->all(),
        'counted' => collect(range(0, count($indicatorKeys)))->map(fn ($n) => trans_choice('hr_recruitment.indicator_rules.counted', $n, ['count' => $n]))->all(),
        'changes' => collect(range(0, 40))->map(fn ($n) => $n === 0 ? $t('no_changes') : trans_choice('hr_recruitment.indicator_rules.changes', $n, ['count' => $n]))->all(),
        'text' => [
            'reading' => trans('hr_recruitment.indicator_rules.reading'),
            'qualReading' => trans('hr_recruitment.indicator_rules.qualification_reading'),
            'change' => trans('hr_recruitment.indicator_rules.change'),
            'on' => $t('on'),
            'off' => $t('off'),
            'noLimit' => $t('no_limit'),
            'noDefault' => $t('no_default'),
            'matchedWord' => $t('matched_word'),
            'noText' => $t('no_text'),
            'noLevel' => $t('no_level'),
            'tester' => trans('hr_recruitment.indicator_rules.tester_reads'),
            'yearsShort' => $t('years_short'),
        ],
    ];
@endphp

<div class="mx-auto max-w-7xl space-y-6 p-4 pb-0 sm:p-6 sm:pb-0"
     x-data="matchingRules(@js($ui))">

    {{-- Heading: what this page controls, which rule set is live, and a jump list for a long page. --}}
    <header class="space-y-4">
        <div class="flex flex-wrap items-end justify-between gap-x-8 gap-y-3">
            <div class="max-w-3xl">
                <flux:heading size="xl" level="1">{{ $t('title') }}</flux:heading>
                <a href="{{ route('hr.recruitment.evaluation-indicators') }}" wire:navigate class="mt-1 inline-block text-small font-semibold underline-offset-4 hover:underline">{{ __('hr_recruitment.evaluation_indicators.catalogue') }}</a>
            </div>
            <dl class="flex flex-wrap items-center gap-2 text-small">
                <dt class="sr-only">{{ $t('version_short') }}</dt>
                <dd class="inline-flex items-center gap-1.5 rounded-control px-2.5 py-1 font-semibold {{ $customised ? 'bg-neutral-900 text-white' : 'bg-neutral-100 dark:bg-surface-3 text-secondary-dark' }}"
                    title="{{ $customised ? $t('customised') : $t('defaults') }}">
                    <span aria-hidden="true" class="size-1.5 rounded-full {{ $customised ? 'bg-white' : 'bg-neutral-400' }}"></span>
                    {{ $customised ? $t('customised_short') : $t('defaults_short') }}
                </dd>
                <dd class="inline-flex items-center gap-2 rounded-control border border-panel-border bg-white dark:bg-surface-1 px-2.5 py-1 text-secondary-dark shadow-e1">
                    <span>{{ $t('version_short') }}</span>
                    <code dir="ltr" class="font-mono text-caption font-semibold text-secondary-dark dark:text-ink">{{ $version }}</code>
                </dd>
            </dl>
        </div>

        <nav aria-label="{{ $t('title') }}" class="flex flex-wrap gap-1 rounded-control border border-panel-border bg-white dark:bg-surface-1 p-1 shadow-e1 w-fit">
            @foreach (['criteria-title' => $t('criteria_title'), 'experience-title' => $t('experience_title'), 'qualification-title' => $t('qualification_title'), 'tester-title' => $t('tester_title')] as $anchor => $label)
                <a href="#{{ $anchor }}" class="inline-flex min-h-11 items-center rounded-inset px-3 text-small font-medium text-secondary-dark hover:bg-selection hover:text-secondary-dark dark:text-ink sm:min-h-8 {{ $focus }}">{{ $label }}</a>
            @endforeach
        </nav>
    </header>

    <form wire:submit="save" class="space-y-6">

        @include('hr::pages.recruitment.indicators._rules-criteria')

        <p id="grid-keys-hint" class="sr-only">{{ $t('grid_keys') }}</p>

        {{-- Outcome legend, shared by both matrices --}}
        <div class="sticky top-16 z-[5] flex flex-wrap items-center gap-2 rounded-control border border-panel-border bg-white/95 dark:border-line dark:bg-surface-2/95 px-3 py-2 text-small shadow-e1 backdrop-blur" aria-hidden="true">
            <span class="me-1 font-semibold text-secondary-dark dark:text-ink">{{ $t('legend_title') }}</span>
            @foreach ($outcomes as $outcome)
                <span @class(['inline-flex items-center gap-1.5 rounded-control px-2 py-0.5 font-semibold', $tones[$outcome]])>
                    @include('hr::pages.recruitment.indicators._outcome-icon', ['outcome' => $outcome])
                    {{ __('hr_recruitment.applicant_ui.indicators.outcomes.'.$outcome) }}
                </span>
            @endforeach
        </div>

        @include('hr::pages.recruitment.indicators._rules-experience')

        @include('hr::pages.recruitment.indicators._rules-qualification')

        @include('hr::pages.recruitment.indicators._rules-save-bar')
    </form>
</div>

@script
<script>
    const TASHKEEL = /[ً-ٰٟـ]/;
    const FOLD = { 'أ': 'ا', 'إ': 'ا', 'آ': 'ا', 'ٱ': 'ا', 'ة': 'ه', 'ى': 'ي', 'ؤ': 'و', 'ئ': 'ي', '–': '-', '—': '-' };
    const DIGITS = { '٠': '0', '١': '1', '٢': '2', '٣': '3', '٤': '4', '٥': '5', '٦': '6', '٧': '7', '٨': '8', '٩': '9' };

    // Mirrors CvAnalyzer::normalize(), keeping where each character came from
    // so a match in the folded text can be highlighted in the original.
    const fold = (text, full) => {
        let out = '';
        const map = [];
        [...text].forEach((ch, index) => {
            if (full && TASHKEEL.test(ch)) return;
            let c = full ? (DIGITS[ch] ?? FOLD[ch] ?? ch) : ch;
            c = c.toLowerCase();
            for (const unit of c) { out += unit; map.push(index); }
        });
        return { out, map, chars: [...text] };
    };

    const format = (template, params) => template.replace(/:(\w+)/g, (all, key) => key in params ? params[key] : all);
    const splitWords = (value) => String(value ?? '').split(/[,،\n]+/u).map((w) => w.trim()).filter(Boolean);

    Alpine.data('matchingRules', (ui) => ({
        ui,
        selected: { kind: 'exp', option: Object.keys(ui.rangeOptions)[1] ?? null, req: 3 },
        hoverCol: null,
        cvYears: 3,
        testMode: 'request',
        testText: '',
        drafts: {},
        showChanges: false,
        confirmingReset: false,

        // ---- numbers ----------------------------------------------------
        int(value) {
            if (value === '' || value === null || value === undefined) return null;
            const n = Number(value);
            return Number.isInteger(n) && n >= 0 && n <= 50 ? n : NaN;
        },
        range(option) {
            const r = this.$wire.ranges?.[option] ?? {};
            const min = this.int(r.min);
            const max = this.int(r.max);
            if (min === null || Number.isNaN(min) || Number.isNaN(max) || (max !== null && max < min)) return null;
            return { min, max };
        },
        rangeText(option) {
            const r = this.range(option);
            if (! r) return '—';
            if (r.max === null) return `${r.min}+`;
            return r.min === r.max ? `${r.min}` : `${r.min}–${r.max}`;
        },
        get defaultYearsInt() {
            const n = this.int(this.$wire.defaultYears);
            return Number.isNaN(n) ? null : n;
        },

        // ---- outcomes (RecruitmentMatchingIndicators / CvAnalyzer) --------
        expOutcome(option, req) {
            if (req <= 0) return 'met';
            const r = this.range(option);
            if (! r) return 'invalid';
            if (r.min >= req) return 'met';
            if (r.max !== null && r.max < req) return 'not_met';
            return 'partial';
        },
        cvOutcome(req) {
            if (req <= 0) return 'met';
            return Number(this.cvYears) >= req ? 'met' : 'not_met';
        },
        // Form: RecruitmentMatchingIndicators::qualification(); CV: CvAnalyzer::compareEducation().
        // The saved minimum only ever reaches the form indicator.
        qualCell(found, col) {
            const rank = (level) => this.ui.levels[level].rank;
            if (this.ui.levels[col]) {
                const outcome = rank(found) >= rank(col) ? 'met' : 'not_met';
                return { form: outcome, cv: outcome };
            }
            const fallback = this.ui.levels[this.$wire.defaultLevel] ? this.$wire.defaultLevel : null;
            const cv = col === 'no_text' ? 'not_applicable' : 'unknown';
            const form = fallback ? (rank(found) >= rank(fallback) ? 'met' : 'not_met') : cv;
            return { form, cv };
        },
        toneFor(outcome) {
            return outcome === 'invalid'
                ? 'bg-white dark:bg-surface-1 text-secondary-medium dark:text-ink-faint border border-dashed border-neutral-300'
                : this.ui.tones[outcome];
        },
        outcomeLabel(outcome) {
            return outcome === 'invalid' ? '—' : this.ui.outcomes[outcome];
        },
        cellLabel(row, req, outcome) {
            return `${row}, ${this.ui.text.yearsShort.replace(':count', req)}: ${this.outcomeLabel(outcome)}`;
        },
        qualLabel(found, col) {
            const cell = this.qualCell(found, col);
            const head = `${this.ui.levels[found].label} / ${this.ui.levels[col]?.label ?? (col === 'no_text' ? this.ui.text.noText : this.ui.text.noLevel)}`;
            return this.ui.levels[col]
                ? `${head}: ${this.outcomeLabel(cell.form)}`
                : `${head}: ${this.ui.text.tester.form} ${this.outcomeLabel(cell.form)}, ${this.ui.text.tester.cv} ${this.outcomeLabel(cell.cv)}`;
        },

        // ---- selection & readings ---------------------------------------
        grids: { exp: { r: 1, c: 3 }, qual: { r: 0, c: 0 } },
        select(cell, grid, r, c) {
            this.selected = cell;
            if (grid) this.grids[grid] = { r, c };
        },
        tabStop(grid, r, c) {
            return this.grids[grid].r === r && this.grids[grid].c === c ? 0 : -1;
        },
        // Arrow keys move through a matrix as one widget (one tab stop each).
        gridKey(event, grid) {
            const cell = event.target.closest('[data-grid="' + grid + '"]');
            if (! cell) return;
            const rtl = getComputedStyle(cell).direction === 'rtl';
            const cells = [...this.$root.querySelectorAll('[data-grid="' + grid + '"]')];
            const rows = [...new Set(cells.map((el) => +el.dataset.r))].sort((a, b) => a - b);
            const cols = [...new Set(cells.map((el) => +el.dataset.c))].sort((a, b) => a - b);
            let ri = rows.indexOf(+cell.dataset.r);
            let ci = cols.indexOf(+cell.dataset.c);
            const far = 1000;
            const step = {
                ArrowUp: [-1, 0], ArrowDown: [1, 0],
                ArrowLeft: [0, rtl ? 1 : -1], ArrowRight: [0, rtl ? -1 : 1],
                Home: event.ctrlKey ? [-far, -far] : [0, -far],
                End: event.ctrlKey ? [far, far] : [0, far],
            }[event.key];
            if (! step) return;
            ri = Math.min(rows.length - 1, Math.max(0, ri + step[0]));
            ci = Math.min(cols.length - 1, Math.max(0, ci + step[1]));
            const r = rows[ri];
            const c = cols[ci];
            const next = cells.find((el) => +el.dataset.r === r && +el.dataset.c === c);
            if (! next) return;
            event.preventDefault();
            next.focus();
            next.click();
        },
        isSelected(kind, option, req) {
            return this.selected?.kind === kind && this.selected.option === option && this.selected.req === req;
        },
        colActive(year) {
            return this.hoverCol === year || (['exp', 'cv'].includes(this.selected?.kind) && this.selected.req === year);
        },
        get expReading() {
            const s = this.selected;
            if (! s || ! ['exp', 'cv'].includes(s.kind)) return @js($t('select_cell'));
            if (s.req <= 0) return this.ui.text.reading.none_required;
            if (s.kind === 'cv') {
                const outcome = this.cvOutcome(s.req);
                return format(this.ui.text.reading['cv_' + outcome], { required: s.req, found: this.cvYears });
            }
            const outcome = this.expOutcome(s.option, s.req);
            if (outcome === 'invalid') return @js($t('invalid_range'));
            return format(this.ui.text.reading[outcome], {
                required: s.req,
                answer: this.ui.rangeOptions[s.option],
                range: this.rangeText(s.option),
            });
        },
        get qualReading() {
            const s = this.selected;
            if (s?.kind !== 'qual') return @js($t('select_cell'));
            const found = this.ui.levels[s.option].label;
            const cell = this.qualCell(s.option, s.req);
            if (this.ui.levels[s.req]) {
                return format(this.ui.text.qualReading[cell.form], { found, required: this.ui.levels[s.req].label });
            }
            const fallback = this.ui.levels[this.$wire.defaultLevel];
            return fallback
                ? format(this.ui.text.qualReading[s.req + '_default'], { required: fallback.label, form: this.outcomeLabel(cell.form) })
                : this.ui.text.qualReading[s.req + '_none'];
        },

        // ---- criteria ---------------------------------------------------
        get countedCount() {
            return this.ui.scored.filter((key) => this.$wire.enabled?.[key]).length;
        },

        // ---- keyword chips ----------------------------------------------
        norm(word) { return fold(String(word).trim(), true).out; },
        chips(level) { return splitWords(this.$wire.keywords?.[level]); },
        setChips(level, words) { this.$wire.$set('keywords.' + level, words.join(', '), false); },
        addChip(level) {
            const incoming = splitWords(this.drafts[level]);
            this.drafts[level] = '';
            if (! incoming.length) return;
            const words = this.chips(level);
            incoming.forEach((word) => {
                if (! words.some((w) => w.toLowerCase() === word.toLowerCase())) words.push(word);
            });
            this.setChips(level, words);
        },
        removeChip(level, index) {
            const words = this.chips(level);
            words.splice(index, 1);
            this.setChips(level, words);
        },
        levelActive(level) {
            return this.testResult?.level === level
                || (this.selected?.kind === 'qual' && (this.selected.option === level || this.selected.req === level));
        },

        // ---- word tester ------------------------------------------------
        // full = false: RecruitmentMatchingIndicators::requiredLevel(), plain
        // lower-cased containment. full = true: CvAnalyzer::levels(), folded
        // Arabic and word-bounded Latin.
        matchesFor(text, full) {
            if (! text.trim()) return [];
            const hay = fold(text, full);
            const found = [];
            Object.keys(this.ui.levels).forEach((level) => {
                this.chips(level).forEach((keyword) => {
                    const needle = fold(keyword, full).out.trim();
                    if (! needle) return;
                    const quoted = needle.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
                    const pattern = full && ! /\p{Script=Arabic}/u.test(needle)
                        ? new RegExp('(?<![\\p{L}\\p{N}])' + quoted + '(?![\\p{L}\\p{N}])', 'gu')
                        : new RegExp(quoted, 'gu');
                    for (const m of hay.out.matchAll(pattern)) {
                        found.push({ level, keyword, start: hay.map[m.index], end: hay.map[m.index + m[0].length - 1] + 1 });
                    }
                });
            });
            return found;
        },
        pick(matches, highest) {
            if (! matches.length) return null;
            const rank = (m) => this.ui.levels[m.level].rank;
            return matches.reduce((best, m) => (highest ? rank(m) > rank(best) : rank(m) < rank(best)) ? m : best);
        },
        get testMatches() {
            return this.matchesFor(this.testText, this.testMode === 'cv');
        },
        get testResult() {
            return this.pick(this.testMatches, this.testMode === 'cv');
        },
        get testLines() {
            const t = this.ui.text.tester;
            if (this.testMode === 'cv') {
                const r = this.testResult;
                return [{ who: t.cv_reads, level: r?.level, keyword: r?.keyword, note: t.cv_nothing }];
            }
            const form = this.testResult;
            const cv = this.pick(this.matchesFor(this.testText, true), false);
            const fallback = this.ui.levels[this.$wire.defaultLevel];
            const lines = [{
                who: t.form_reads,
                level: form?.level,
                keyword: form?.keyword,
                note: fallback ? format(t.form_default, { level: fallback.label }) : t.form_nothing,
            }];
            if ((form?.level ?? null) !== (cv?.level ?? null)) {
                lines.push({ who: t.cv_reads, level: cv?.level, keyword: cv?.keyword, note: t.cv_nothing_request });
            }
            return lines;
        },
        get testSegments() {
            const chars = [...this.testText];
            const matches = this.testMatches;
            const chosen = this.testResult;
            const marks = new Array(chars.length).fill(0);
            matches.forEach((m) => {
                const isChosen = chosen && m.level === chosen.level && m.keyword === chosen.keyword;
                for (let i = m.start; i < m.end; i++) marks[i] = Math.max(marks[i], isChosen ? 2 : 1);
            });
            const parts = [];
            chars.forEach((ch, i) => {
                const last = parts[parts.length - 1];
                if (last && last.mark === marks[i]) last.text += ch;
                else parts.push({ text: ch, mark: marks[i] });
            });
            return parts.map((p) => ({ text: p.text, hit: p.mark === 1, chosen: p.mark === 2 }));
        },

        // ---- unsaved changes --------------------------------------------
        get changes() {
            const saved = this.$wire.saved ?? {};
            const t = this.ui.text.change;
            const show = (v) => (v === '' || v === null || v === undefined) ? t.empty : String(v);
            const lines = [];

            Object.entries(this.ui.criteria).forEach(([key, name]) => {
                if (!! this.$wire.enabled?.[key] !== !! saved.enabled?.[key]) {
                    lines.push(format(t.enabled, { name, state: this.$wire.enabled[key] ? this.ui.text.on : this.ui.text.off }));
                }
            });
            if (String(this.$wire.defaultYears ?? '') !== String(saved.defaultYears ?? '')) {
                lines.push(format(t.default_years, { before: show(saved.defaultYears), after: show(this.$wire.defaultYears) }));
            }
            if (String(this.$wire.defaultLevel ?? '') !== String(saved.defaultLevel ?? '')) {
                const label = (v) => v ? (this.ui.levels[v]?.label ?? v) : this.ui.text.noDefault;
                lines.push(format(t.default_level, { before: label(saved.defaultLevel), after: label(this.$wire.defaultLevel) }));
            }
            Object.entries(this.ui.rangeOptions).forEach(([option, answer]) => {
                const now = this.$wire.ranges?.[option] ?? {};
                const was = saved.ranges?.[option] ?? {};
                if (String(now.min ?? '') !== String(was.min ?? '') || String(now.max ?? '') !== String(was.max ?? '')) {
                    const text = (r) => `${show(r.min)}–${r.max === '' || r.max === null || r.max === undefined ? this.ui.text.noLimit : r.max}`;
                    lines.push(format(t.range, { answer, before: text(was), after: text(now) }));
                }
            });
            Object.entries(this.ui.levels).forEach(([level, meta]) => {
                const now = splitWords(this.$wire.keywords?.[level]);
                const was = splitWords(saved.keywords?.[level]);
                if (now.join('|') !== was.join('|')) {
                    lines.push(format(t.keywords, {
                        level: meta.label,
                        before: was.length ? was.join(', ') : t.empty,
                        after: now.length ? now.join(', ') : t.empty,
                    }));
                }
            });
            return lines;
        },
        discard() {
            const saved = JSON.parse(JSON.stringify(this.$wire.saved ?? {}));
            ['enabled', 'defaultYears', 'defaultLevel', 'ranges', 'keywords'].forEach((prop) => {
                this.$wire.$set(prop, saved[prop], false);
            });
            this.showChanges = false;
        },
    }));
</script>
@endscript
