{{--
    The tabs of a proposal embedded in a project's Story, the open tab's panel (dimmed while
    another tab loads), the notes and the activity log. Standalone proposals/show folds the
    same content into _show-more instead.
--}}
<x-ui.relation-tabs :tabs="$this->tabs" :active="$tab" wire-target="tab" class="mt-2 flex-nowrap! overflow-x-auto [scrollbar-width:none] *:shrink-0 @3xl/detail:flex-wrap!" />

<div id="tab-panel" class="mt-6 min-w-0 transition-opacity" wire:key="tab-{{ $tab }}" data-tab-panel="{{ $tab }}" wire:loading.class="opacity-60" wire:target="tab" wire:loading.attr="aria-busy">
    @if ($tab === 'funding')
        @include('tracking::pages.proposals._show-funding-tab')
    @elseif ($tab === 'projects')
        @include('tracking::pages.proposals._show-projects-tab')
    @elseif ($tab === 'logframe')
        @include('tracking::pages.proposals._tab-logframe')
    @elseif ($tab === 'targets')
        @include('tracking::pages.proposals._tab-targets')
    @elseif ($tab === 'plan')
        @include('tracking::pages.proposals._tab-plan')
    @elseif ($tab === 'deadlines')
        @include('tracking::pages.proposals._show-deadlines-tab')
    @elseif ($tab === 'reports')
        @include('tracking::pages.proposals._show-reports-tab')
    @elseif ($tab === 'documents')
        @include('tracking::pages.proposals._show-documents-tab')
    @else
        @include('tracking::pages.proposals._show-status-tab')
    @endif
</div>

<x-notes.record :subject="$this->proposal" class="mt-10" />

<section aria-labelledby="record-activity-heading" class="mt-10 grid gap-3" data-record-activity>
    <div class="flex flex-wrap items-center justify-between gap-2">
        <h2 id="record-activity-heading" class="text-base font-bold">{{ __('activity.title') }}</h2>
        <x-ui.button tone="ghost" size="sm" type="button" class="dk-btn dk-sm" wire:click="$toggle('showActivity')" aria-expanded="{{ $showActivity ? 'true' : 'false' }}" data-test="toggle-activity-log">{{ $showActivity ? __('activity.hide_log') : __('activity.show_log') }}</x-ui.button>
    </div>
    @if ($showActivity)
        <livewire:activity.timeline :subjects="['proposal' => [$this->proposal->id]]" :key="'proposal-activity-'.$this->proposal->id" />
    @endif
</section>
