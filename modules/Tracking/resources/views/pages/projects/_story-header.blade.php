{{--
    The project page's head: back to Projects, the path, the name, one meta
    line (owner, dates, status, proposal, donor), the health with
    the project's actions, four headline figures, and the next step as one
    banner across the page.
--}}
@php
    $story = $this->story;
    $next = $story['next'];
    $lead = $story['lead'];
    $health = $story['health'];
    $project = $this->location;
    $beneficiaries = $project->targetDemographicTotal() ?? $project->target_beneficiaries;
    $money = $this->canViewMoney() ? $this->fundingByCurrency->first() : null;
    $isArchived = $project->status === \Modules\Tracking\Enums\ProjectStatus::Archived;
    $isClosed = $project->status === \Modules\Tracking\Enums\ProjectStatus::Closed;
    $canEditProject = ! $isArchived && (auth()->user()?->can('update', $project) ?? false);
    $canCloseProject = $project->status === \Modules\Tracking\Enums\ProjectStatus::Active && (auth()->user()?->can('update', $project) ?? false);
    $canArchiveProject = auth()->user()?->can('delete', $project) ?? false;
@endphp

<x-ui.detail-header
    :back="\App\Support\BackUrl::for(route('projects.index'))"
    :breadcrumbs="array_values(array_filter([
        ['label' => $project->program->strategy?->name ?? __('common.strategy_not_assigned')],
        ['label' => $project->program->name, 'url' => route('programs.show', $project->program)],
        $this->centerSummary === null ? null : ['label' => $this->centerSummary['unavailable'] ? '#'.$this->centerSummary['id'].' · '.__('common.hr_unavailable') : $this->centerSummary['name']],
        ['label' => $project->city?->name ?? __('common.unknown_city')],
    ]))"
    :title="$project->headline()"
    :unread="app(\App\Notifications\UnreadSubjects::class)->has(auth()->user(), 'proposal_location', $project->id)"
    data-test="project-crumb"
>
    <x-slot:meta>
        <x-ui.enum-badge :case="$project->status" />
        <x-ui.project-funding-badge :project="$project" />
        @if ($this->centerSummary !== null)
            <span data-test="project-center"><x-tracking::projects.center-inactive-badge :inactive="$this->centerSummary['inactive']" /></span>
        @endif
        {{-- Y-16: a row has no host centre. Its answer to "no centre here"
             is field work (D-88), which label() already says. --}}
        @if ($project->city_wide)
            <span class="type-meta" data-test="row-field-work">{{ __('proposals.location_field_work') }}</span>
        @endif
        <x-tracking::projects.sector-chips :sectors="$project->sectors" class="inline-flex!" data-test="project-sectors" />
        <span><span class="dk-pjh-k">{{ __('story.facts.owner') }}</span> {{ $project->responsible?->name ?? '—' }}</span>
        <span>
            <span class="dk-pjh-k">{{ __('story.facts.dates') }}</span>
            @if ($project->start_date !== null)
                <span class="dk-num">{{ $project->start_date->translatedFormat(__('formats.date')) }} – {{ $project->end_date?->translatedFormat(__('formats.date')) ?? '…' }}</span>
            @else
                <span class="dk-muted">{{ __('story.facts.dates_pending') }}</span>
            @endif
        </span>
        @if ($story['donor'] !== '')
            <span><span class="dk-pjh-k">{{ __('story.facts.donor') }}</span> {{ $story['donor'] }}</span>
        @endif
        @if ($lead !== null)
            <span>
                <span class="dk-pjh-k">{{ __('story.facts.proposal') }}</span>
                <x-ui.enum-badge :case="$lead->status" />
                @if (1 > 1)
                    <span class="dk-muted dk-small">+{{ 1 - 1 }}</span>
                @endif
            </span>
        @endif
    </x-slot:meta>

    <x-slot:actions>
        @if ($project->status === \Modules\Tracking\Enums\ProjectStatus::Draft && ! $project->hasActiveProposal())
            <span class="dk-pill dk-warn" data-test="no-active-proposal">{{ __('projects.no_active_proposal') }}</span>
        @endif
        @if ($this->canStartConceptNote && $next['href'] !== route('proposals.index', ['for_project' => $project->id]))
            <x-button variant="quiet" icon="plus" :href="route('proposals.index', ['for_project' => $project->id])" wire:navigate data-test="new-concept-note">{{ $isClosed ? __('story.acts.new_proposal_reopens') : __('proposals.new_concept_note') }}</x-button>
        @endif
        @if ($isArchived && $canArchiveProject)
            <x-button variant="primary" icon="arrow-uturn-left" wire:click="restoreProject({{ $project->id }})" data-test="restore-project">{{ __('story.acts.restore') }}</x-button>
        @endif
        @if ($canEditProject)
            <x-button variant="quiet" icon="pencil-square" wire:click="openEditModal({{ $project->id }})" data-test="edit-project">{{ __('story.acts.edit') }}</x-button>
        @endif
    </x-slot:actions>

    @if ($canCloseProject)
        <x-slot:menu>
            <flux:menu.item icon="check-circle" wire:click="confirmClose" data-test="close-project">{{ __('projects.close_project') }}</flux:menu.item>
        </x-slot:menu>
    @endif

    @if ($canArchiveProject && ! $isArchived)
        <x-slot:menuDanger>
            <flux:menu.item variant="danger" icon="archive-box" wire:click="confirmArchive({{ $project->id }})" data-test="archive-project">{{ __('story.acts.archive') }}</flux:menu.item>
        </x-slot:menuDanger>
    @endif
</x-ui.detail-header>

{{-- Four figures that answer "how is it going": health, people, money, reports. --}}
<dl class="dk-pjh-figs" data-test="story-facts">
    <div>
        <dt>{{ __('story.facts.health') }}</dt>
        <dd>
            <span class="dk-health dk-{{ $health }}" data-test="story-health">{{ __('desk.health.'.$health) }}</span>
        </dd>
    </div>
    <div>
        <dt>{{ __('story.facts.beneficiaries') }}</dt>
        <dd><strong class="dk-num">{{ $beneficiaries === null ? '—' : number_format($beneficiaries) }}</strong></dd>
    </div>
    @if ($money !== null)
        <div data-test="story-received">
            <dt>{{ __('story.facts.received') }}</dt>
            <dd><strong class="dk-num">{{ \App\Support\Desk\Money::format($money['received'], $money['currency']) }}</strong> <span class="dk-muted">{{ __('story.facts.of') }} {{ \App\Support\Desk\Money::format($money['committed'], $money['currency']) }}</span></dd>
        </div>
    @endif
    <div>
        <dt>{{ __('story.facts.reports') }}</dt>
        <dd>
            @if ($story['reports']['total'] > 0)
                <strong class="dk-num">{{ $story['reports']['validated'] }}/{{ $story['reports']['total'] }}</strong>
            @else
                <span class="dk-muted">{{ __('story.facts.not_reporting') }}</span>
            @endif
        </dd>
    </div>
</dl>

{{-- The one thing to do next, across the page so it cannot be missed. --}}
<div @class(['dk-pjnext', 'dk-mine' => $next['mine']]) data-test="story-next-step">
    <div class="dk-pjnext-t">
        <p class="dk-eyebrow">{{ __('story.next_step') }}</p>
        <p class="dk-big">{{ $next['text'] }}</p>
        @if ($next['mine'])
            <p class="dk-who">{{ __('story.yours') }}</p>
        @elseif ($next['owner'] !== null && $next['ownerName'] !== null)
            <p class="dk-who">{{ __('story.waiting_on', ['name' => $next['ownerName']]) }}</p>
        @elseif ($next['meal'])
            <p class="dk-who">{{ __('story.waiting_on_meal') }}</p>
        @endif
    </div>
    @if ($next['href'] !== null || ($next['nudge'] && $next['ownerName'] !== null))
        <div class="dk-acts">
            @if ($next['nudge'] && $next['ownerName'] !== null)
                <x-desk.poke call="nudgeNextStep" :name="$next['ownerName']" class="dk-btn" data-test="story-nudge" />
            @endif
            @if ($next['href'] !== null)
                <a class="dk-btn {{ $next['mine'] || $next['owner'] === null ? 'dk-primary' : '' }}" href="{{ $next['href'] }}" wire:navigate data-test="{{ $story['stage'] === 0 ? 'new-concept-note' : 'story-next-go' }}">{{ $next['label'] }}</a>
            @endif
        </div>
    @endif
</div>
