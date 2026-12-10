<?php

use App\Rules\SecureUpload;
use Flux\Flux;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithFileUploads;
use Modules\Core\Models\Program;
use Modules\MediaRequests\Models\MediaRequest;
use Modules\MediaRequests\Support\HcPack;
use Modules\MediaRequests\Support\HcPackManager;
use Modules\MediaRequests\Support\MediaRequestWorkflow;
use Modules\MediaRequests\Support\MediaTeam;

/*
 * HC_PACK: logos and ready templates. Pick the files you need and ask for
 * them; the request records who asked and when, and any team member sends the
 * files. The pack index and the search come from HcPack; the request is
 * MediaRequestWorkflow::requestPack(). The media manager also keeps the pack
 * here: adds a file, replaces one with a newer version, or takes one out
 * (HcPackManager); the team downloads the files kept in the app.
 */
new #[Layout('layouts::desk'), Title('media_requests_reports.pack.title')] class extends Component {
    use WithFileUploads;

    #[Url(as: 'q', except: '')]
    public string $search = '';

    #[Url(except: '')]
    public string $group = '';

    /** @var list<string> */
    public array $selected = [];

    public string $note = '';

    public bool $adding = false;

    public $newFile = null;

    public string $newGroup = '';

    public string $newFolder = '';

    public string $replacing = '';

    public $replacement = null;

    /**
     * Whether this person keeps the pack (the media manager).
     */
    #[Computed]
    public function manages(): bool
    {
        return app(MediaTeam::class)->canManage(auth()->user());
    }

    /**
     * Whether this person may take the files kept in the app.
     */
    #[Computed]
    public function downloads(): bool
    {
        $team = app(MediaTeam::class);

        return $team->isMember(auth()->user()) || $team->canManage(auth()->user());
    }

    #[Computed]
    public function searching(): bool
    {
        return trim($this->search) !== '' || $this->group !== '';
    }

    /**
     * The files matching the search and group; nothing until one is chosen.
     *
     * @return Collection<int, array<string, mixed>>
     */
    #[Computed]
    public function files(): Collection
    {
        if (! $this->searching) {
            return collect();
        }

        return app(HcPack::class)->search($this->search, $this->group !== '' ? $this->group : null, Program::query()->get(['id', 'code', 'slug']));
    }

    /**
     * The ticked files that are still in the pack.
     *
     * @return Collection<int, array<string, mixed>>
     */
    #[Computed]
    public function chosen(): Collection
    {
        return app(HcPack::class)->find($this->selected)->reject(fn (array $file): bool => $file['removed'])->values();
    }

    public function pick(string $group): void
    {
        $this->group = $this->group === $group ? '' : $group;
    }

    public function clearSelection(): void
    {
        $this->selected = [];
    }

    public function addFile(HcPackManager $manager): void
    {
        $this->authorizeManager();

        $this->validate([
            'newFile' => $this->uploadRules(),
            'newGroup' => ['required', 'string'],
            'newFolder' => ['nullable', 'string', 'max:120'],
        ], [], [
            'newFile' => __('media_requests_reports.pack.manage.file'),
            'newGroup' => __('media_requests_reports.pack.group'),
            'newFolder' => __('media_requests_reports.pack.manage.folder'),
        ]);

        $row = $manager->add(auth()->user(), $this->newFile, $this->newGroup, $this->newFolder);

        $this->reset('adding', 'newFile', 'newFolder');
        $this->search = pathinfo($row->path, PATHINFO_FILENAME);
        Flux::toast(variant: 'success', text: __('media_requests_reports.pack.manage.added'));
    }

    public function startReplace(string $path): void
    {
        $this->authorizeManager();

        $this->replacing = $path;
        $this->replacement = null;
        $this->resetValidation();
    }

    public function cancelReplace(): void
    {
        $this->reset('replacing', 'replacement');
    }

    public function replaceFile(HcPackManager $manager): void
    {
        $this->authorizeManager();

        $this->validate(['replacement' => $this->uploadRules()], [], ['replacement' => __('media_requests_reports.pack.manage.file')]);

        $manager->replace(auth()->user(), $this->replacing, $this->replacement);

        $this->selected = array_values(array_diff($this->selected, [$this->replacing]));
        $this->reset('replacing', 'replacement');
        Flux::toast(variant: 'success', text: __('media_requests_reports.pack.manage.replaced'));
    }

    public function removeFile(HcPackManager $manager, string $path): void
    {
        $this->authorizeManager();

        $manager->remove(auth()->user(), $path);

        $this->selected = array_values(array_diff($this->selected, [$path]));
        Flux::toast(variant: 'success', text: __('media_requests_reports.pack.manage.removed'));
    }

    public function requestFiles(MediaRequestWorkflow $workflow): void
    {
        Gate::authorize('create', MediaRequest::class);

        $files = $this->chosen;

        if ($files->isEmpty()) {
            throw ValidationException::withMessages(['selected' => __('media_requests_reports.pack.pick_first')]);
        }

        $first = $files->first();
        $note = trim($this->note);

        $request = $workflow->requestPack(auth()->user(), [
            'title' => mb_substr($files->count() === 1 ? $first['name'] : $first['name'].' +'.($files->count() - 1), 0, 120),
            'description' => $note !== '' ? mb_substr($note, 0, 500) : null,
            'pack_files' => $files->pluck('path')->all(),
        ]);

        $this->redirectRoute('media-requests.show', $request, navigate: true);
    }

    /**
     * @return list<mixed>
     */
    private function uploadRules(): array
    {
        return ['required', 'file', 'max:'.(int) config('media-requests.files.max_kb', 51200), 'extensions:'.implode(',', config('media-requests.pack_extensions')), new SecureUpload];
    }

    private function authorizeManager(): void
    {
        abort_unless(app(MediaTeam::class)->canManage(auth()->user()), 403);
    }
}; ?>

@php
    $groups = array_column(HcPack::GROUPS, 0);
    $counts = app(HcPack::class)->groupCounts();
    $files = $this->files;
    $size = fn (int $bytes): string => $bytes < 1048576 ? max(1, (int) round($bytes / 1024)).' KB' : number_format($bytes / 1048576, 1).' MB';
    // Phase 7 (UI_SWITCH_MEDIA): buttons, the file type and the group cards on hc-hr's own components and card frame.
    // Icon-only buttons stay on x-ui.button: hc-hr has no icon-only <x-button>.
    $hcLook = (bool) config('ui-switch.media');
@endphp

<x-desk.register class="@container" heading-id="media-pack-heading" :title="__('media_requests_reports.pack.title')" :count="$this->searching ? $files->count() : array_sum($counts)">
    <x-slot:figures>{{ __('media_requests_reports.pack.lead') }}</x-slot:figures>

    @if ($this->manages)
        <x-slot:actions>
            @if ($hcLook)
                <x-button icon="plus" :loading="false" wire:click="$toggle('adding')" aria-expanded="{{ $adding ? 'true' : 'false' }}" data-test="pack-add">{{ __('media_requests_reports.pack.manage.add') }}</x-button>
            @else
                <x-ui.button tone="action" icon="plus" wire:click="$toggle('adding')" aria-expanded="{{ $adding ? 'true' : 'false' }}" data-test="pack-add">{{ __('media_requests_reports.pack.manage.add') }}</x-ui.button>
            @endif
        </x-slot:actions>
    @endif

    <x-slot:search>
        <x-desk.register-search :label="__('media_requests_reports.pack.search')" :placeholder="__('media_requests_reports.pack.search_hint')" wire:model.live.debounce.300ms="search" />
    </x-slot:search>

    <x-slot:filters>
        <x-ui.header-filter-select id="media-pack-group" :label="__('media_requests_reports.pack.group')" wire:model.live="group" :value="$group">
            <option value="">{{ __('media_requests_reports.pack.all_groups') }}</option>
            @foreach ($groups as $key)
                <option value="{{ $key }}">{{ __('media_requests_reports.pack.groups.'.$key) }} ({{ $counts[$key] ?? 0 }})</option>
            @endforeach
        </x-ui.header-filter-select>
    </x-slot:filters>

    @if ($this->manages && $adding)
        <x-ui.panel :title="__('media_requests_reports.pack.manage.add')" data-test="pack-add-form">
            <form wire:submit="addFile" class="grid gap-4 p-4 @3xl:grid-cols-2">
                <x-ui.form-select :label="__('media_requests_reports.pack.group')" wire:model="newGroup" :value="$newGroup" required>
                    <option value="">{{ __('media_requests_reports.pack.manage.pick_group') }}</option>
                    @foreach ($groups as $key)
                        <option value="{{ $key }}">{{ __('media_requests_reports.pack.groups.'.$key) }}</option>
                    @endforeach
                </x-ui.form-select>
                <x-ui.form-input :label="__('media_requests_reports.pack.manage.folder')" :help="__('media_requests_reports.pack.manage.folder_help')" wire:model="newFolder" maxlength="120" dir="ltr" />
                <div class="@3xl:col-span-2">
                    <x-ui.form-file :label="__('media_requests_reports.pack.manage.file')" wire:model="newFile" required :types="strtoupper(implode(', ', config('media-requests.pack_extensions')))" />
                </div>
                <div class="flex justify-end gap-2 @3xl:col-span-2">
                    @if ($hcLook)
                        <x-button variant="outline" :loading="false" wire:click="$set('adding', false)">{{ __('common.cancel') }}</x-button>
                        <x-button type="submit" target="addFile" data-test="pack-add-submit">{{ __('media_requests_reports.pack.manage.add') }}</x-button>
                    @else
                    <x-ui.button type="button" tone="ghost" wire:click="$set('adding', false)">{{ __('common.cancel') }}</x-ui.button>
                    <x-ui.button type="submit" tone="primary" data-test="pack-add-submit">{{ __('media_requests_reports.pack.manage.add') }}</x-ui.button>
                    @endif
                </div>
            </form>
        </x-ui.panel>
    @endif

    @if (! $this->searching)
        <div class="grid grid-cols-2 gap-3 @3xl:grid-cols-4 @5xl:grid-cols-6" data-test="pack-groups">
            @foreach ($groups as $key)
                <button type="button" wire:click="pick('{{ $key }}')" wire:key="group-{{ $key }}" @class([
                    'p-3.5 text-start focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-secondary-medium',
                    'rounded-xl border border-secondary-soft bg-white shadow-card hover:bg-board-head dark:border-transparent dark:bg-surface-1 dark:shadow-raised' => ! $hcLook,
                    'rounded-surface border border-line-soft bg-card shadow-e1 hover:bg-hover' => $hcLook,
                ])>
                    <span @class(['block text-sm font-semibold', 'text-secondary-dark dark:text-ink' => ! $hcLook, 'text-ink' => $hcLook])>{{ __('media_requests_reports.pack.groups.'.$key) }}</span>
                    <span class="type-meta text-secondary-medium dark:text-ink-muted">{{ trans_choice('media_requests_reports.pack.files_count', $counts[$key] ?? 0, ['n' => $counts[$key] ?? 0]) }}</span>
                </button>
            @endforeach
        </div>
        <p class="type-meta text-secondary-medium dark:text-ink-muted">{{ __('media_requests_reports.pack.start') }}</p>
    @elseif ($files->isEmpty())
        <x-ui.empty-state icon="magnifying-glass" :heading="__('media_requests_reports.pack.none')" />
    @else
        <x-ui.panel :title="__('media_requests_reports.pack.pick')" :count="$files->count()">
            <ul class="divide-y divide-panel-border" data-test="pack-files">
                @foreach ($files as $file)
                    <li wire:key="pack-{{ md5($file['path']) }}">
                        <div class="flex items-center">
                        <label class="flex min-w-0 flex-1 cursor-pointer items-center gap-3 px-4 py-2.5 hover:bg-board-head">
                            <input type="checkbox" wire:model.live="selected" value="{{ $file['path'] }}" class="size-4 shrink-0 rounded border-secondary-light text-primary dark:border-field-line dark:bg-surface-2">
                            <span class="min-w-0 flex-1">
                                <span class="block truncate text-sm font-semibold text-secondary-dark dark:text-ink">{{ $file['name'] }}</span>
                                <span class="block truncate type-meta text-secondary-medium dark:text-ink-muted" dir="ltr">{{ $file['dir'] }}@if ($file['older'] > 0) · {{ trans_choice('media_requests_reports.pack.older', $file['older'], ['n' => $file['older']]) }}@endif</span>
                            </span>
                            @if ($hcLook)
                                <x-tag :label="strtoupper($file['ext'])" />
                            @else
                                <x-ui.tag>{{ strtoupper($file['ext']) }}</x-ui.tag>
                            @endif
                            <span class="shrink-0 type-meta tabular-nums text-secondary-medium dark:text-ink-muted">{{ $size($file['size']) }}</span>
                        </label>
                        @if ($this->manages || ($this->downloads && $file['id']))
                            <div class="flex shrink-0 items-center gap-1 pe-3">
                                @if ($this->downloads && $file['id'])
                                    <x-ui.button tone="ghost" size="sm" icon="arrow-down-tray" :href="route('media-requests.pack.file', $file['id'])" :aria-label="__('media_requests_reports.pack.manage.download').': '.$file['name']" data-test="pack-download" />
                                @endif
                                @if ($this->manages)
                                    <x-ui.button tone="ghost" size="sm" icon="arrow-path" wire:click="startReplace(@js($file['path']))" :aria-label="__('media_requests_reports.pack.manage.replace').': '.$file['name']" data-test="pack-replace" />
                                    <x-ui.confirm-action :title="__('media_requests_reports.pack.manage.remove')" :message="__('media_requests_reports.pack.manage.remove_confirm', ['name' => $file['name']])" confirm="removeFile(@js($file['path']))" :confirm-label="__('media_requests_reports.pack.manage.remove')" tone="danger">
                                        <x-ui.button tone="ghost" size="sm" icon="trash" :aria-label="__('media_requests_reports.pack.manage.remove').': '.$file['name']" data-test="pack-remove" />
                                    </x-ui.confirm-action>
                                @endif
                            </div>
                        @endif
                        </div>
                        @if ($this->manages && $replacing === $file['path'])
                            <form wire:submit="replaceFile" class="grid gap-3 border-t border-panel-border bg-board-head p-4" data-test="pack-replace-form">
                                <x-ui.form-file :label="__('media_requests_reports.pack.manage.replace_with')" wire:model="replacement" required :types="strtoupper(implode(', ', config('media-requests.pack_extensions')))" />
                                <div class="flex justify-end gap-2">
                                    @if ($hcLook)
                                        <x-button variant="outline" wire:click="cancelReplace">{{ __('common.cancel') }}</x-button>
                                        <x-button type="submit" target="replaceFile" data-test="pack-replace-submit">{{ __('media_requests_reports.pack.manage.replace') }}</x-button>
                                    @else
                                    <x-ui.button type="button" tone="ghost" wire:click="cancelReplace">{{ __('common.cancel') }}</x-ui.button>
                                    <x-ui.button type="submit" tone="primary" data-test="pack-replace-submit">{{ __('media_requests_reports.pack.manage.replace') }}</x-ui.button>
                                    @endif
                                </div>
                            </form>
                        @endif
                    </li>
                @endforeach
            </ul>
        </x-ui.panel>
    @endif

    @error('selected')
        <p class="type-meta text-status-critical" role="alert">{{ $message }}</p>
    @enderror

    @if ($this->chosen->isNotEmpty())
        <x-ui.panel class="sticky bottom-3" :clip="false" data-test="pack-request-bar">
            <form wire:submit="requestFiles" class="flex flex-wrap items-end gap-3 p-3">
                <p class="text-sm font-semibold text-secondary-dark dark:text-ink">{{ trans_choice('media_requests_reports.pack.selected', $this->chosen->count(), ['n' => $this->chosen->count()]) }}</p>
                <div class="min-w-48 flex-1">
                    <x-ui.input :label="__('media_requests_reports.pack.note')" wire:model="note" maxlength="500" />
                </div>
                @if ($hcLook)
                    <x-button variant="outline" wire:click="clearSelection">{{ __('media_requests_reports.pack.clear') }}</x-button>
                    <x-button type="submit" icon="send" target="requestFiles" data-test="pack-request-submit">{{ __('media_requests_reports.pack.request') }}</x-button>
                @else
                <x-ui.button type="button" tone="ghost" wire:click="clearSelection">{{ __('media_requests_reports.pack.clear') }}</x-ui.button>
                <x-ui.button type="submit" tone="primary" icon="arrow-down-tray" data-test="pack-request-submit">{{ __('media_requests_reports.pack.request') }}</x-ui.button>
                @endif
            </form>
        </x-ui.panel>
    @endif
</x-desk.register>
