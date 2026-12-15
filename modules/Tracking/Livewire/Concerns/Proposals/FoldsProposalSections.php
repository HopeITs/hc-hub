<?php

declare(strict_types=1);

namespace Modules\Tracking\Livewire\Concerns\Proposals;

use App\Models\Media;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Attributes\Computed;
use Modules\Tracking\Enums\ProposalStatus;
use Modules\Tracking\Enums\TaskStatus;
use Modules\Tracking\Models\Proposal;
use Modules\Tracking\Models\ProposalLocation;

/**
 * "More about this proposal" on proposals/show: the folded sections that
 * replaced the tab strip on the proposal's own page (stage 3 of the
 * redesign). Every section starts folded; which ones are open is kept per
 * person in users.page_prefs. A section's body renders only while it is
 * open, so a folded section reads nothing heavy.
 *
 * An old `?ptab=` link (or setting `tab`) opens the matching section, so
 * deep links from notifications, the Desk and other pages keep working.
 * Indicators & targets was dropped (PR feedback 2026-11-23): the logical
 * framework shows them, so its old links scroll there instead.
 *
 * Centers came back on 2026-12-09 (spec §6.3): this is where a proposal's
 * centers are seen and managed. `?ptab=centers` opens it, and so do the
 * old `?tab=projects` / `?ptab=projects` links (LEGACY_TABS); a
 * `#center-{id}` link opens it with that card in view (openCenter()).
 *
 * @property-read Proposal $proposal  #[Computed] proposal()
 * @property-read Collection<int, ProposalLocation> $places  #[Computed] places()
 * @property-read Collection<int, Media> $centerFiles  #[Computed] centerFiles()
 * @property-read list<array{key: string, tab: string, icon: string, title: string, summary: string, flag: string|null}> $sections  #[Computed] sections()
 */
trait FoldsProposalSections
{
    /** Section key => the old tab it replaces. */
    public const SECTION_TABS = [
        'money' => 'funding',
        'coming' => 'deadlines',
        'centers' => 'centers',
        'plan' => 'plan',
        'reports' => 'reports',
        'docs' => 'documents',
        'history' => 'status',
    ];

    /**
     * Tab names old links and bookmarks still carry => the tab that answers
     * for them now (`projects` is the retired Projects tab).
     */
    public const LEGACY_TABS = [
        'projects' => 'centers',
        'tasks' => 'plan',
    ];

    /** The users.page_prefs key of the open sections. */
    private const SECTIONS_PREF = 'proposal_sections';

    /** @var list<string> */
    public array $openSections = [];

    /**
     * Load the person's open sections, or the one an old tab link asked for.
     */
    public function mountFoldsProposalSections(): void
    {
        $asked = request()->query('ptab', request()->query('tab'));

        // The page's own mount() may already have opened one (a deep link).
        if (is_string($asked) && $asked !== '' && ($key = array_search(self::LEGACY_TABS[$asked] ?? $asked, self::SECTION_TABS, true)) !== false) {
            $this->openSections = array_values(array_unique([...$this->openSections, $key]));

            return;
        }

        $saved = auth()->user()?->page_prefs[self::SECTIONS_PREF] ?? [];
        $this->openSections = array_values(array_unique([
            ...$this->openSections,
            ...array_intersect(is_array($saved) ? $saved : [], array_keys(self::SECTION_TABS)),
        ]));
    }

    public function toggleSection(string $key): void
    {
        if (! array_key_exists($key, self::SECTION_TABS)) {
            return;
        }

        $this->openSections = in_array($key, $this->openSections, true)
            ? array_values(array_diff($this->openSections, [$key]))
            : [...$this->openSections, $key];
        $this->saveSections();
    }

    public function openAllSections(): void
    {
        $this->openSections = array_column($this->sections, 'key');
        $this->saveSections();
    }

    public function closeAllSections(): void
    {
        $this->openSections = [];
        $this->saveSections();
    }

    /**
     * Open one section (Show me, or an old tab being set) and scroll to it.
     */
    public function openSection(string $key): void
    {
        if (! array_key_exists($key, self::SECTION_TABS)) {
            return;
        }

        if (! in_array($key, $this->openSections, true)) {
            $this->openSections[] = $key;
        }

        $this->dispatch('pp-flash', target: 'sec-'.$key);
    }

    /**
     * Open the Centers section with one center's card in view: what a
     * `#center-{id}` link asks for once the page has loaded. A row of another
     * proposal opens nothing.
     */
    public function openCenter(int $rowId): void
    {
        if ($this->proposal->isPayroll() || ! $this->places->contains('id', $rowId)) {
            return;
        }

        if (! in_array('centers', $this->openSections, true)) {
            $this->openSections[] = 'centers';
        }

        $this->dispatch('pp-flash', target: 'center-'.$rowId);
    }

    /**
     * Open Documents with one center's files unfolded and in view: the Files
     * count on a center's card. A center with no file shows the section
     * itself; a row of another proposal opens nothing.
     */
    public function openCenterFiles(int $rowId): void
    {
        if (! $this->places->contains('id', $rowId)) {
            return;
        }

        if (! in_array('docs', $this->openSections, true)) {
            $this->openSections[] = 'docs';
        }

        $this->dispatch('pp-flash', target: $this->centerFiles->contains('mediable_id', $rowId) ? 'center-files-'.$rowId : 'sec-docs');
    }

    /**
     * The sections this proposal shows, with their one-line summaries.
     *
     * @return list<array{key: string, tab: string, icon: string, title: string, summary: string, flag: string|null}>
     */
    #[Computed]
    public function sections(): array
    {
        $proposal = $this->proposal;
        $payroll = $proposal->isPayroll();
        $today = CarbonImmutable::today();
        $list = [];

        $section = fn (string $key, string $icon, string $title, string $summary, ?string $flag): array => [
            'key' => $key,
            'tab' => self::SECTION_TABS[$key],
            'icon' => $icon,
            'title' => $title,
            'summary' => $summary,
            'flag' => $flag,
        ];

        if ($this->canViewAgreements()) {
            $money = $this->moneyByCurrency;
            $list[] = $section(
                'money',
                'banknotes',
                (string) __('proposals.sections.money'),
                $money === []
                    ? (string) __('proposals.sections.money_none')
                    : collect($money)->map(fn (array $line, string $currency): string => (string) __('proposals.sections.money_line', ['received' => number_format($line['received'], 0), 'committed' => number_format($line['committed'], 0), 'currency' => $currency]))->implode(' · '),
                collect($money)->contains(fn (array $line): bool => $line['overdueCount'] > 0 || $line['failedCount'] > 0) ? (string) __('proposals.sections.flag_money_late') : null,
            );
        }

        $upcoming = array_values(array_filter($this->deadlines, fn (array $item): bool => $item['days'] >= 0));
        $list[] = $section(
            'coming',
            'calendar-days',
            (string) __('proposals.sections.coming'),
            $upcoming === []
                ? (string) __('proposals.sections.coming_none')
                : (string) __('proposals.sections.coming_next', ['item' => str($upcoming[0]['title'])->limit(40)->toString(), 'date' => $upcoming[0]['date']->translatedFormat(__('formats.date_short'))])
                    .(count($upcoming) > 1 ? ' · '.trans_choice('proposals.sections.n_more', count($upcoming) - 1, ['count' => count($upcoming) - 1]) : ''),
            null,
        );

        if (! $payroll) {
            $places = $this->places;
            $stopped = $places->filter(fn (ProposalLocation $row): bool => $row->hasStopped($today))->count();
            $list[] = [
                'key' => 'centers', 'tab' => self::SECTION_TABS['centers'], 'icon' => 'map-pin', 'title' => (string) __('centers.section.title'),
                'summary' => trans_choice('centers.section.n_centers', $places->count(), ['count' => $places->count()])
                    .($stopped > 0 ? ' · '.trans_choice('centers.section.n_stopped', $stopped, ['count' => $stopped]) : ''),
                'flag' => null,
            ];

            $plan = $this->planTaskRows;
            $list[] = $section(
                'plan',
                'user-group',
                (string) __('proposals.sections.plan'),
                $plan->isEmpty()
                    ? (string) __('proposals.sections.plan_none')
                    : (string) __('proposals.sections.plan_line', ['tasks' => trans_choice('proposals.sections.n_tasks', $plan->count(), ['count' => $plan->count()]), 'done' => $plan->filter(fn ($task): bool => $task->status === TaskStatus::Done)->count()]),
                $plan->contains(fn ($task): bool => $task->status !== TaskStatus::Done && $task->due_date !== null && $task->due_date->lt($today)) ? (string) __('proposals.sections.flag_late_tasks') : null,
            );

            $owed = collect($this->deadlines)->whereIn('kind', ['report', 'donor-report']);
            $late = $owed->where('state', 'overdue')->count();
            $total = $this->reports->count() + $this->donorReports->count();
            $list[] = $section(
                'reports',
                'document-text',
                (string) __('proposals.sections.reports'),
                $total === 0 ? (string) __('proposals.sections.reports_none') : (string) __('proposals.sections.reports_line', ['filed' => max(0, $total - $owed->count()), 'owed' => $owed->count()]),
                $late > 0 ? trans_choice('proposals.sections.flag_late', $late, ['count' => $late]) : null,
            );
        }

        $files = $this->proposalFiles->count();
        $list[] = $section(
            'docs',
            'folder',
            (string) __('proposals.sections.docs'),
            $files === 0 ? (string) __('proposals.sections.docs_none') : trans_choice('proposals.sections.n_files', $files, ['count' => $files]),
            null,
        );

        $latest = $this->statusNotes->first();
        $myReview = collect($this->reviewStages)->contains(fn (array $stage): bool => collect($stage['rows'])->contains(fn (array $row): bool => $row['isMine'] && $row['seenAt'] === null));
        $noReviewers = ! $payroll && collect($this->reviewStages)->every(fn (array $stage): bool => $stage['rows'] === []);
        $list[] = $section(
            'history',
            'clock',
            (string) __('proposals.sections.history'),
            ($latest === null ? $proposal->statusLabel() : (string) __('proposals.sections.history_line', ['status' => $proposal->statusLabel(), 'date' => $latest->date->translatedFormat(__('formats.date'))]))
                .($payroll ? '' : ' · '.trans_choice('proposals.sections.n_review_stages', count($this->reviewStages), ['count' => count($this->reviewStages)])),
            $myReview ? (string) __('proposals.sections.flag_your_review') : ($noReviewers && in_array($proposal->status, [ProposalStatus::ConceptNoteReview, ProposalStatus::ProposalReview, ProposalStatus::ProposalDraft, ProposalStatus::ConceptNote], true) ? (string) __('proposals.sections.flag_no_reviewers') : null),
        );

        return $list;
    }

    private function saveSections(): void
    {
        $user = auth()->user();

        if ($user === null) {
            return;
        }

        $prefs = $user->page_prefs ?? [];
        $prefs[self::SECTIONS_PREF] = $this->openSections;
        $user->forceFill(['page_prefs' => $prefs])->saveQuietly();
    }
}
