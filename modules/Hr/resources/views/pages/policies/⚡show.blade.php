<?php

use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Modules\Hr\Models\PolicyDocument;
use Modules\Hr\Support\Employees\HrMedia;
use Modules\Hr\Support\Journeys\PolicyAcknowledgements;
use Modules\Hr\Support\Policies\PolicyFolder;
use Modules\Hr\Support\Policies\PolicyLibrary;
use Modules\Hr\Support\Policies\PolicyRenderer;

/*
 * One policy for every signed-in employee: its text as a formatted page, laid
 * out by the policy's own language, with its original file to download.
 * Opened from a search with the typed words (`q`) and the passage that
 * matched (`p`): the words are marked and the page scrolls there.
 *
 * A required policy asks for agreement when it is due: an employee who has
 * not agreed yet, or anyone who agreed to an earlier version.
 */
new #[Layout('layouts::desk')] class extends Component {
    #[Locked]
    public int $documentId;

    #[Url(as: 'q', except: '')]
    public string $q = '';

    #[Url(as: 'p')]
    public ?int $p = null;

    public function mount(int $document): void
    {
        $this->documentId = PolicyDocument::query()->readable()->findOrFail($document)->id;
    }

    public function agree(PolicyAcknowledgements $acknowledgements): void
    {
        $document = PolicyDocument::query()->readable()->findOrFail($this->documentId);
        $employee = Auth::user()?->employee;

        abort_unless($employee !== null && $this->agreementDue($document, $acknowledgements), 403);

        $acknowledgements->acknowledge($employee, $document);
        Flux::toast(variant: 'success', text: __('hr_policies.agreed'));
    }

    public function with(PolicyLibrary $library, PolicyRenderer $renderer, PolicyAcknowledgements $acknowledgements): array
    {
        $document = PolicyDocument::query()->readable()->findOrFail($this->documentId);
        $terms = $library->highlightTerms(mb_substr($this->q, 0, 80));
        $employee = Auth::user()?->employee;
        $media = $document->media_id !== null ? HrMedia::find((int) $document->media_id) : null;

        $passages = array_map(
            fn (string $markdown): string => $renderer->html($markdown, $terms),
            $library->passagesOf((string) $document->content),
        );

        return [
            'document' => $document,
            'passages' => $passages,
            'target' => $this->p !== null && isset($passages[$this->p]) ? $this->p : null,
            'direction' => $document->direction(),
            'standing' => $employee ? $acknowledgements->standing($employee, $document) : null,
            'agreementDue' => $this->agreementDue($document, $acknowledgements),
            'media' => $media,
            'canManage' => PolicyFolder::canManage(Auth::user()),
        ];
    }

    public function rendering($view): void
    {
        $view->title(PolicyDocument::query()->whereKey($this->documentId)->value('title') ?? __('hr_policies.title'));
    }

    private function agreementDue(PolicyDocument $document, PolicyAcknowledgements $acknowledgements): bool
    {
        $employee = Auth::user()?->employee;

        if ($employee === null || ! $document->required_for_onboarding || $document->onboarding_kind !== PolicyDocument::KIND_POLICY) {
            return false;
        }

        return $acknowledgements->standing($employee, $document) !== 'agreed';
    }
};
?>

@php
    $muted = 'text-secondary-medium dark:text-ink-muted';
    $breadcrumbs = \Modules\Hr\Support\Employees\HrAccess::isHr(auth()->user()) || \Modules\Hr\Support\Employees\HrAccess::isGeneralManagerOrSuperAdmin(auth()->user())
        ? [['label' => __('hr_policies.title'), 'href' => route('hr.policies.index')], ['label' => $document->title]]
        : [['label' => __('hr_policies.title')], ['label' => $document->title]];
@endphp

<section class="flex flex-col gap-5" data-policy-show>
    <x-ui.detail-header :breadcrumbs="$breadcrumbs" :title="$document->title">
        <x-slot:meta>
            @if ($document->source_modified_at)
                <span>{{ __('hr_policies.updated', ['date' => $document->source_modified_at->translatedFormat(__('formats.date'))]) }}</span>
            @endif
            @if ($standing === 'agreed')
                <span class="text-status-ok" data-test="policy-you-agreed">{{ __('hr_policies.you_agreed') }}</span>
            @endif
        </x-slot:meta>
        <x-slot:actions>
            <div class="flex flex-wrap items-center gap-2">
                @if ($media)
                    <x-button :wire:navigate="false" variant="quiet" icon="arrow-down-tray" :href="route('hr.archives.files.download', $media->id)" data-test="policy-download">
                        {{ __('hr_policies.download', ['type' => strtoupper(\Modules\Hr\Support\Employees\HrMedia::extension($media))]) }}
                    </x-button>
                    @if ($canManage)
                        <x-button variant="ghost" icon="folder" :href="route('hr.archives.shared', ['folder' => $media->model_id])" wire:navigate data-test="policy-manage">{{ __('hr_policies.manage_in_folder') }}</x-button>
                    @endif
                @endif
            </div>
        </x-slot:actions>
    </x-ui.detail-header>

    @if ($agreementDue)
        <x-ui.panel class="p-4" data-test="policy-agreement">
            <p class="text-sm">{{ $standing === 'outdated' ? __('hr_policies.agree_again_lead') : __('hr_policies.agree_lead') }}</p>
            <div class="mt-3">
                <x-button variant="primary" wire:click="agree" data-test="policy-agree">{{ __('hr_policies.agree') }}</x-button>
            </div>
        </x-ui.panel>
    @endif

    <x-ui.panel>
        <article dir="{{ $direction }}" class="policy-text flex flex-col gap-4 px-5 py-4 leading-7" data-test="policy-text">
            @foreach ($passages as $index => $html)
                <div id="policy-passage-{{ $index }}" @class(['scroll-mt-24', 'rounded-lg bg-primary/5 p-2' => $target === $index]) wire:key="passage-{{ $index }}">
                    @if ($target === $index)
                        <p class="mb-1 text-xs font-semibold {{ $muted }}">{{ __('hr_policies.match') }}</p>
                    @endif
                    {!! $html !!}
                </div>
            @endforeach
        </article>
    </x-ui.panel>
</section>

@if ($target !== null)
    @script
        <script>
            requestAnimationFrame(() => document.getElementById('policy-passage-{{ $target }}')?.scrollIntoView({ block: 'start' }));
        </script>
    @endscript
@endif