<?php

use Flux\Flux;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithFileUploads;
use Modules\Core\Models\User;
use Modules\Hr\Actions\Employees\ManageArchive;
use Modules\Hr\Models\Folder;
use Modules\Hr\Models\PolicyDocument;
use Modules\Hr\Support\Employees\HrAccess;
use Modules\Hr\Support\Employees\HrMedia;
use Modules\Hr\Support\Journeys\PolicyAcknowledgements;
use Modules\Hr\Support\Policies\PolicyFolder;
use Modules\Hr\Support\Policies\PolicyLibrary;

/*
 * The organisation's policies: a box that searches what they say (grouped by
 * policy, the best passage first and up to two more), then the list. A policy
 * with a new version the viewer has to agree to again is marked.
 *
 * HR adds, replaces and removes policies here: the file goes into the Policies
 * folder through ManageArchive (so the archive shows it too) and PolicySync
 * turns it into a policy. HR also sees any policy still being read or failed.
 * The page is HR's and the general manager's; everyone else reads the
 * policies from the Policies folder, a search, or their onboarding.
 */
new #[Layout('layouts::desk'), Title('hr_policies.title')] class extends Component {
    use WithFileUploads;

    #[Url(as: 'q', except: '')]
    public string $q = '';

    public $newPolicy = null;

    public $replacement = null;

    #[Locked]
    public ?int $replacingId = null;

    public static function canOpen(?User $user): bool
    {
        return HrAccess::isHr($user) || HrAccess::isGeneralManagerOrSuperAdmin($user);
    }

    public function mount(): void
    {
        abort_unless(self::canOpen(Auth::user()), 403);
    }

    public function updatedNewPolicy(PolicyFolder $folder, ManageArchive $archive): void
    {
        $this->authorizeManage();

        $this->validate(['newPolicy' => $this->fileRules()], [], ['newPolicy' => __('hr_policies.title')]);

        $archive->upload(Auth::user(), $folder->library(), [$this->newPolicy]);

        $this->reset('newPolicy');
        Flux::toast(variant: 'success', text: __('hr_policies.added'));
    }

    public function startReplace(int $documentId): void
    {
        $this->authorizeManage();

        $this->replacingId = PolicyDocument::query()->whereNotNull('media_id')->findOrFail($documentId)->id;
        $this->reset('replacement');
        $this->resetValidation();
    }

    public function cancelReplace(): void
    {
        $this->reset('replacingId', 'replacement');
    }

    public function updatedReplacement(ManageArchive $archive): void
    {
        $this->authorizeManage();
        abort_if($this->replacingId === null, 403);

        $document = PolicyDocument::query()->whereNotNull('media_id')->findOrFail($this->replacingId);

        $this->validate(['replacement' => $this->fileRules()], [], ['replacement' => __('hr_policies.title')]);

        $archive->replacePolicyFile(Auth::user(), $this->folderOf((int) $document->media_id), (int) $document->media_id, $this->replacement);

        $this->cancelReplace();
        Flux::toast(variant: 'success', text: __('hr_policies.replaced'));
    }

    /** The file goes with its policy (PolicySync::deleted does the rest). */
    public function remove(int $documentId, ManageArchive $archive): void
    {
        $this->authorizeManage();

        $document = PolicyDocument::query()->findOrFail($documentId);

        if ($document->media_id !== null && HrMedia::find((int) $document->media_id) !== null) {
            $archive->deleteFile(Auth::user(), $this->folderOf((int) $document->media_id), (int) $document->media_id);
        } else {
            $document->delete();
        }

        Flux::toast(variant: 'success', text: __('hr_policies.removed'));
    }

    public function with(PolicyLibrary $library, PolicyAcknowledgements $acknowledgements): array
    {
        $term = trim(mb_substr($this->q, 0, 80));
        $employee = Auth::user()?->employee;
        $canManage = PolicyFolder::canManage(Auth::user());

        return [
            'term' => $term,
            'marks' => $library->highlightTerms($term),
            'hits' => mb_strlen($term) >= 2 ? $library->search($term, 12, perDocument: 3) : [],
            'documents' => PolicyDocument::query()->readable()->orderBy('title')
                ->get(['id', 'media_id', 'title', 'mime_type', 'source_modified_at', 'updated_at']),
            'outdated' => $employee ? $acknowledgements->outdatedFor($employee)->all() : [],
            'canManage' => $canManage,
            'replacingTitle' => $this->replacingId !== null ? PolicyDocument::query()->whereKey($this->replacingId)->value('title') : null,
            'unfinished' => $canManage
                ? PolicyDocument::query()->whereIn('read_status', [PolicyDocument::READING, PolicyDocument::FAILED])->orderBy('title')->get(['id', 'media_id', 'title', 'read_status', 'read_error'])
                : collect(),
        ];
    }

    /**
     * A PDF, Word or text file; a "text" file holding binary bytes is refused.
     *
     * @return list<mixed>
     */
    private function fileRules(): array
    {
        return ['required', 'file', 'max:10240', 'extensions:pdf,docx,txt', function (string $attribute, mixed $file, \Closure $fail): void {
            if ($file instanceof UploadedFile && strtolower($file->getClientOriginalExtension()) === 'txt' && str_contains((string) file_get_contents($file->getRealPath(), length: 65536), "\0")) {
                $fail(__('hr_policies.replace_types'));
            }
        }];
    }

    private function folderOf(int $mediaId): Folder
    {
        $media = HrMedia::find($mediaId);
        abort_if($media === null || $media->model_type !== HrMedia::FOLDER, 404);

        return Folder::query()->findOrFail((int) $media->model_id);
    }

    private function authorizeManage(): void
    {
        abort_unless(PolicyFolder::canManage(Auth::user()), 403);
    }
};
?>

@php
    $muted = 'text-secondary-medium dark:text-ink-muted';
@endphp

<section class="flex flex-col gap-5" data-policies-index>
    <x-ui.detail-header :breadcrumbs="[['label' => __('hr_policies.title')]]" :title="__('hr_policies.title')" :subtitle="__('hr_policies.lead')">
        @if ($canManage)
            <x-slot:actions>
                <div class="flex flex-wrap items-center gap-2">
                    <label class="inline-flex cursor-pointer items-center gap-2 rounded-lg border border-panel-border px-3 py-2 text-sm font-semibold" data-test="policies-upload">
                        <flux:icon.arrow-up-tray class="size-4" />
                        {{ __('hr_policies.manage') }}
                        <input type="file" wire:model="newPolicy" accept=".pdf,.docx,.txt" class="sr-only">
                    </label>
                    <x-ui.button tone="neutral" :href="route('hr.onboarding.required-policies')" wire:navigate>{{ __('hr_policies.settings') }}</x-ui.button>
                </div>
            </x-slot:actions>
        @endif
    </x-ui.detail-header>

    @if ($canManage)
        <p wire:loading wire:target="newPolicy,replacement" class="text-sm {{ $muted }}">{{ __('hr_employees.archives.uploading') }}</p>
        @error('newPolicy') <p class="text-sm text-status-critical" role="alert">{{ $message }}</p> @enderror
        @error('uploads') <p class="text-sm text-status-critical" role="alert">{{ $message }}</p> @enderror

        @if ($replacingId !== null)
            <x-ui.panel data-test="policy-replace" class="p-4">
                <p class="text-sm">{{ __('hr_policies.replace_hint', ['name' => $replacingTitle]) }}</p>
                <div class="mt-2 flex flex-wrap items-center gap-3">
                    <input type="file" wire:model="replacement" accept=".pdf,.docx,.txt" class="text-sm">
                    <x-ui.button tone="ghost" size="sm" wire:click="cancelReplace">{{ __('common.cancel') }}</x-ui.button>
                </div>
                @error('replacement') <p class="mt-2 text-sm text-status-critical" role="alert">{{ $message }}</p> @enderror
            </x-ui.panel>
        @endif

        @if ($unfinished->isNotEmpty())
            <x-ui.panel :title="__('hr_policies.unfinished')" data-test="policies-unfinished">
                <ul class="flex flex-col divide-y divide-panel-border text-sm">
                    @foreach ($unfinished as $pending)
                        <li class="flex flex-wrap items-center gap-x-3 gap-y-1 px-4 py-2" wire:key="pending-{{ $pending->id }}">
                            <bdi class="font-semibold">{{ $pending->title }}</bdi>
                            @if ($pending->read_status === \Modules\Hr\Models\PolicyDocument::READING)
                                <span class="text-status-warn">{{ __('hr_policies.status.reading') }}</span>
                            @else
                                <span class="text-status-critical">{{ __('hr_policies.status.failed') }}</span>
                                <span class="{{ $muted }}">{{ __('hr_policies.error.'.($pending->read_error === 'unavailable' ? 'unavailable' : 'unreadable')) }}</span>
                                <span class="ms-auto flex items-center gap-1">
                                    @if ($pending->media_id)
                                        <x-ui.button tone="ghost" size="sm" wire:click="startReplace({{ $pending->id }})" data-test="policy-replace-{{ $pending->id }}">{{ __('hr_policies.replace') }}</x-ui.button>
                                    @endif
                                    <x-ui.button tone="ghost" size="sm" wire:click="remove({{ $pending->id }})" wire:confirm="{{ __('hr_policies.remove_confirm') }}" data-test="policy-remove-{{ $pending->id }}">{{ __('hr_policies.remove') }}</x-ui.button>
                                </span>
                            @endif
                        </li>
                    @endforeach
                </ul>
            </x-ui.panel>
        @endif
    @endif

    <div>
        <label for="policies-search" class="sr-only">{{ __('hr_policies.search_label') }}</label>
        <input id="policies-search" type="search" autocomplete="off" wire:model.live.debounce.300ms="q" maxlength="80"
               placeholder="{{ __('hr_policies.search_placeholder') }}"
               class="h-11 w-full rounded-full border border-panel-border bg-transparent px-5" data-test="policies-search">
    </div>

    @if (mb_strlen($term) >= 2)
        <x-ui.panel :title="__('hr_policies.results')" data-test="policies-results" aria-live="polite">
            <ul class="flex flex-col divide-y divide-panel-border">
                @forelse ($hits as $hit)
                    <li class="px-4 py-3" wire:key="hit-{{ $hit['id'] }}">
                        <a href="{{ route('hr.policies.show', ['document' => $hit['id'], 'q' => $term, 'p' => $hit['position']]) }}" wire:navigate class="font-semibold hover:underline" data-test="policy-hit">
                            <bdi>{{ $hit['title'] }}</bdi>
                        </a>
                        <p class="mt-1 text-sm {{ $muted }}" dir="auto">{!! \Modules\Hr\Support\Policies\Highlight::html($hit['snippet'], $marks) !!}</p>
                        @if ($hit['more'] !== [])
                            <ul class="mt-2 flex flex-col gap-1 border-s-2 border-panel-border ps-3" data-test="policy-hit-more">
                                @foreach ($hit['more'] as $more)
                                    <li>
                                        <a href="{{ route('hr.policies.show', ['document' => $hit['id'], 'q' => $term, 'p' => $more['position']]) }}" wire:navigate class="text-sm {{ $muted }} hover:underline" dir="auto">
                                            {!! \Modules\Hr\Support\Policies\Highlight::html($more['snippet'], $marks) !!}
                                        </a>
                                    </li>
                                @endforeach
                            </ul>
                        @endif
                    </li>
                @empty
                    <li class="px-4 py-3 text-sm {{ $muted }}">{{ __('hr_policies.no_results', ['term' => $term]) }}</li>
                @endforelse
            </ul>
        </x-ui.panel>
    @endif

    <x-ui.panel :title="__('hr_policies.all')" :count="$documents->count()" data-test="policies-list">
        <ul class="flex flex-col divide-y divide-panel-border">
            @forelse ($documents as $document)
                <li class="flex flex-wrap items-center justify-between gap-2 px-4 py-3" wire:key="doc-{{ $document->id }}">
                    <span class="flex min-w-0 items-center gap-3">
                        <flux:icon.document-text class="size-5 shrink-0 {{ $muted }}" />
                        <span class="min-w-0">
                            <bdi class="font-semibold">{{ $document->title }}</bdi>
                            @if ($document->source_modified_at)
                                <span class="block text-xs {{ $muted }}">{{ __('hr_policies.updated', ['date' => $document->source_modified_at->translatedFormat(__('formats.date'))]) }}</span>
                            @endif
                        </span>
                    </span>
                    <span class="flex items-center gap-1">
                        @if (in_array($document->id, $outdated, true))
                            <span class="text-sm font-semibold text-status-warn" data-test="policy-new-version">{{ __('hr_policies.new_version') }}</span>
                        @endif
                        <x-ui.button tone="ghost" size="icon" icon="eye" :href="route('hr.policies.show', $document->id)" wire:navigate :aria-label="__('common.view_name', ['name' => $document->title])" />
                        @if ($canManage)
                            @if ($document->media_id)
                                <x-ui.button tone="ghost" size="sm" wire:click="startReplace({{ $document->id }})" data-test="policy-replace-{{ $document->id }}">{{ __('hr_policies.replace') }}</x-ui.button>
                            @endif
                            <x-ui.button tone="ghost" size="icon" icon="trash" wire:click="remove({{ $document->id }})" wire:confirm="{{ __('hr_policies.remove_confirm') }}" data-test="policy-remove-{{ $document->id }}" :aria-label="__('hr_policies.remove')" />
                        @endif
                    </span>
                </li>
            @empty
                <li class="px-4 py-3 text-sm {{ $muted }}">{{ __('hr_policies.none') }}</li>
            @endforelse
        </ul>
    </x-ui.panel>
</section>